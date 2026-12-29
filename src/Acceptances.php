<?php
/**
 * Findings that a person has looked at and accepted.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use InvalidArgumentException;

/**
 * An accepted finding stays in the report with the name and the reason, and no longer counts.
 *
 * It counts again when anything about it changes, and at another address: a copy of the staging database
 * must not bring "search engines are discouraged" to the public site as accepted.
 *
 * @phpstan-type Found    array{severity:string,check:string,subject:string,message:string}
 * @phpstan-type Accepted array{home:string,severity:string,check:string,subject:string,by:string,reason:string,time:int}
 */
final class Acceptances {

	private const OPTION = 'softpro_stagetrace_accepted';

	/** These describe the site. The other checks describe what one release did, and the next one starts afresh. */
	private const LASTING = array( 'traces', 'indexing' );

	/** @var array<string,Found> What can be accepted, by id. */
	private array $found = array();

	/**
	 * @param string                 $home     Address of the site.
	 * @param array<string,Accepted> $accepted By id.
	 */
	public function __construct( private string $home, private array $accepted = array(), private string $scope = '' ) {}

	public static function load( string $home ): self {
		$accepted = get_option( self::OPTION );
		return new self( $home, is_array( $accepted ) ? array_filter( $accepted, static fn( $a )=>is_array( $a ) && ( $a['expires'] ?? 0 ) > time() && ( $a['home'] ?? '' ) === $home ) : array(), (string) get_option( 'softpro_stagetrace_scope', '' ) );
	}

	public function save(): bool {
		return update_option( self::OPTION, $this->accepted, false ) || get_option( self::OPTION ) === $this->accepted;
	}

	/** @return array<string,Accepted> */
	public function accepted(): array {
		return $this->accepted;
	}

	/**
	 * Gives every fault an id and marks the accepted ones. Only what was judged last can be accepted.
	 *
	 * @param int|null $release Time of the release that is checked.
	 * @return list<Finding>
	 */
	public function judge( ?int $release, Finding ...$findings ): array {
		$this->found = array();
		$judged      = array();
		foreach ( $findings as $finding ) {
			$judged[] = $finding->acceptable && in_array( $finding->severity, array( Severity::Blocker, Severity::Warning ), true ) ? $this->judge_fault( $finding, $release ) : $finding;
		}
		return $judged;
	}

	/**
	 * @param list<string> $ids
	 * @return list<string> What was accepted.
	 * @throws InvalidArgumentException When one id is unknown or nobody says why. Then nothing is accepted.
	 */
	public function accept( array $ids, string $by, string $reason, int $time ): array {
		$by     = self::line( $by );
		$reason = self::line( $reason );
		if ( '' === $by || '' === $reason || strlen( $by ) > 100 || strlen( $reason ) > 300 || count( $ids ) > 50 ) {
			throw new InvalidArgumentException( 'Say who accepts it and why.' );
		}
		$found    = self::pick( $ids, $this->found, 'The last check found nothing with the id %s.' );
		$messages = array();
		foreach ( $found as $id => $fault ) {
			$messages[]            = $fault['message'];
			$this->accepted        = array_filter( $this->accepted, fn( array $accepted ): bool => ! $this->is_about( $accepted, $fault ) );
			$this->accepted[ $id ] = array(
				'home'     => $this->home,
				'severity' => $fault['severity'],
				'check'    => $fault['check'],
				'subject'  => $fault['subject'],
				'by'       => $by,
				'reason'   => $reason,
				'time'     => $time,
				'expires'  => $time + 30 * 86400,
			);
		}
		return $messages;
	}

	/**
	 * @param list<string> $ids
	 * @throws InvalidArgumentException When one id was not accepted. Then nothing changes.
	 */
	public function revoke( array $ids ): void {
		$this->accepted = array_diff_key( $this->accepted, self::pick( $ids, $this->accepted, 'Nothing with the id %s was accepted.' ) );
	}

	private function judge_fault( Finding $finding, ?int $release ): Finding {
		$fault = array(
			'severity' => $finding->severity->value,
			'check'    => $finding->check,
			'subject'  => '' === $finding->subject ? $finding->message : $finding->subject,
			'message'  => $finding->message,
		);
		$lasts = in_array( $finding->check, self::LASTING, true );
		$known = array( $lasts ? explode( '|', $this->scope, 2 )[0] : $this->scope, $this->home, $lasts ? null : $release, $fault['severity'], $fault['check'], $fault['subject'], $finding->details, $finding->state );
		$id    = hash( 'sha256', (string) json_encode( $known, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit tests run without WordPress.

		$this->found[ $id ] = $fault;

		$accepted = $this->accepted[ $id ] ?? null;
		if ( null !== $accepted ) {
			$details = array(
				'severity' => $fault['severity'],
				'by'       => $accepted['by'],
				'reason'   => $accepted['reason'],
				'time'     => gmdate( 'c', $accepted['time'] ),
			);
			return new Finding( Severity::Accepted, $finding->check, sprintf( '%s. Accepted by %s on %s: %s', $finding->message, $accepted['by'], gmdate( 'Y-m-d', $accepted['time'] ), $accepted['reason'] ), $finding->details + array( 'accepted' => $details ), id: $id );
		}
		$message = $finding->message;
		foreach ( $this->accepted as $earlier ) {
			if ( $this->is_about( $earlier, $fault ) ) {
				$message .= sprintf( '. An earlier acceptance no longer covers it (%s, %s: %s)', $earlier['by'], gmdate( 'Y-m-d', $earlier['time'] ), $earlier['reason'] );
			}
		}
		return new Finding( $finding->severity, $finding->check, $message, $finding->details, id: $id );
	}

	/**
	 * @param Accepted $accepted
	 * @param Found    $fault
	 */
	private function is_about( array $accepted, array $fault ): bool {
		return array( $this->home, $fault['severity'], $fault['check'], $fault['subject'] ) === array( $accepted['home'], $accepted['severity'], $accepted['check'], $accepted['subject'] );
	}

	/**
	 * @template T
	 * @param list<string>    $ids
	 * @param array<string,T> $from
	 * @return array<string,T>
	 */
	private static function pick( array $ids, array $from, string $refusal ): array {
		if ( array() === $ids ) {
			throw new InvalidArgumentException( 'Choose at least one finding.' );
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $from[ $id ] ) ) {
				throw new InvalidArgumentException( sprintf( $refusal, $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
			}
		}
		return array_intersect_key( $from, array_flip( $ids ) );
	}

	private static function line( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
