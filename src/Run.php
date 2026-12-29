<?php
/**
 * What the last check found.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

/**
 * Kept in one option, so that a finding can be accepted without checking the site again.
 *
 * The findings are stored as the checks reported them: acceptances are applied each time the report is made.
 */
final class Run {

	private const OPTION  = 'softpro_stagetrace_run';
	private const VERSION = 1;

	/**
	 * @param int           $time     Unix time.
	 * @param string        $home     Address of the site.
	 * @param string        $hosts    Staging hosts as a person typed them.
	 * @param int|null      $baseline Time of the baseline that the site was compared with.
	 * @param int|null      $release  Time of the release.
	 * @param list<Finding> $findings
	 */
	public function __construct( public readonly int $time, public readonly string $home, public readonly string $hosts, public readonly ?int $baseline, public readonly ?int $release, public readonly array $findings ) {}

	/** A run at another address says nothing about this one. */
	public static function load( string $home ): ?self {
		$stored = get_option( self::OPTION );
		return is_array( $stored ) && self::VERSION === ( $stored['version'] ?? null ) && $home === $stored['home'] ? self::from_array( $stored ) : null;
	}

	public function save(): void {
		$record = array( 'version' => self::VERSION ) + $this->to_array();
		if ( ! update_option( self::OPTION, $record, false ) && get_option( self::OPTION ) !== $record ) {
			throw new \RuntimeException( 'Run persistence failed.' );
		}
	}

	public function report( Acceptances $acceptances ): Report {
		$report = new Report(
			array(
				'site' => $this->home,
				'time' => gmdate( 'c', $this->time ),
			)
		);
		if ( null !== $this->baseline ) {
			$report->describe( 'baseline', gmdate( 'c', $this->baseline ) );
		}
		$report->add( ...$acceptances->judge( $this->release, ...$this->findings ) );
		return $report;
	}

	/** @return array<string,mixed> */
	public function to_array(): array {
		$findings = array_map( static fn( Finding $finding ): array => array( 'severity' => $finding->severity->value ) + get_object_vars( $finding ), $this->findings );
		return array( 'findings' => $findings ) + get_object_vars( $this );
	}

	/** @param array<string,mixed> $stored */
	public static function from_array( array $stored ): self {
		$findings = array_map( static fn( array $finding ): Finding => new Finding( ...array( 'severity' => Severity::from( $finding['severity'] ) ) + $finding ), $stored['findings'] );
		return new self( $stored['time'], $stored['home'], $stored['hosts'], $stored['baseline'], $stored['release'], $findings );
	}
}
