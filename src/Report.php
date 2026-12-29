<?php
/**
 * Collects findings and turns them into a verdict.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use InvalidArgumentException;

/** The result of one run, as text for people and JSON for scripts. */
final class Report {

	/** @var list<Finding> */
	private array $findings = array();

	/** @param array<string,mixed> $about Facts about the run: site, time, what was checked. */
	public function __construct( private array $about = array() ) {}

	public function add( Finding ...$findings ): void {
		array_push( $this->findings, ...array_values( $findings ) );
	}

	public function describe( string $key, mixed $value ): void {
		$this->about[ $key ] = $value;
	}

	/** @return list<Finding> Worst first. */
	public function findings(): array {
		$sorted = array();
		foreach ( Severity::cases() as $severity ) {
			array_push( $sorted, ...$this->at( $severity ) );
		}
		return $sorted;
	}

	/** @return string The worst level found, or "pass". */
	public function verdict(): string {
		if ( ! $this->at( Severity::Blocker ) && $this->at( Severity::NotVerified ) ) {
			return 'not-verified';
		}
		$worst = $this->findings()[0]->severity ?? Severity::Note;
		return $worst->counts() ? $worst->value : 'pass';
	}

	/** @return string The verdict in capitals. A check of the map file alone says so: no redirect was requested. */
	public function label(): string {
		return strtoupper( $this->verdict() ) . ( 'offline' === ( $this->about['mode'] ?? '' ) ? ' · FILE ONLY' : '' );
	}

	/**
	 * @param array<string> $fail_on Levels that make the run fail.
	 * @throws InvalidArgumentException When a level does not exist: a typo must not turn the gate off.
	 */
	public function exit_code( array $fail_on ): int {
		$levels = array();
		foreach ( $fail_on as $name ) {
			$level = Severity::tryFrom( $name );
			if ( null === $level || ! $level->counts() ) {
				throw new InvalidArgumentException( sprintf( 'Unknown level "%s". Use blocker, warning or not-verified.', $name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
			}
			$levels[] = $level;
		}
		foreach ( array( Severity::Blocker, Severity::NotVerified, Severity::Warning ) as $severity ) {
			if ( in_array( $severity, $levels, true ) && $this->at( $severity ) ) {
				return $severity->exit_code();
			}
		}
		return 0;
	}

	/** @return array<string,int> Count by level. */
	public function counts(): array {
		$counts = array();
		foreach ( Severity::cases() as $severity ) {
			$counts[ $severity->value ] = count( $this->at( $severity ) );
		}
		return $counts;
	}

	public function text(): string {
		$lines  = array();
		$counts = array();
		foreach ( $this->counts() as $level => $count ) {
			$counts[] = $count . ' ' . Severity::from( $level )->label();
		}
		foreach ( $this->findings() as $finding ) {
			$lines[] = sprintf( '%-12s %-10s %-9s %s', strtoupper( $finding->severity->label() ), $finding->check, $finding->id, $finding->message );
		}
		$lines[] = sprintf( 'Verdict: %s (%s)', str_replace( '-', ' ', $this->label() ), implode( ', ', $counts ) );
		return implode( "\n", $lines );
	}

	public function json(): string {
		return (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- unit tests run without WordPress.
			$this->about + array(
				'verdict'  => $this->verdict(),
				'findings' => array_map( static fn( Finding $finding ): array => $finding->to_array(), $this->findings() ),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);
	}

	/** @return list<Finding> */
	private function at( Severity $severity ): array {
		return array_values( array_filter( $this->findings, static fn( Finding $finding ): bool => $finding->severity === $severity ) );
	}
}
