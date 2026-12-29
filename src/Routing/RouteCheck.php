<?php
/**
 * Judges the sampled addresses.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Routing;

use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;

/**
 * One cause breaks many types at once, so each fault is one finding.
 * Without a baseline only stale rules are certain: another answer may be a plugin's intention.
 */
final class RouteCheck {

	private const MISSING = '404';

	private const SHOWN_TYPES = 5;

	private const FAULTS = array(
		'gone'    => array( Severity::Blocker, 'No longer registered: %1$s. The addresses worked in the baseline and are lost now (%2$s)' ),
		'stale'   => array( Severity::Blocker, 'The saved permalink rules are out of date for %1$s: save Settings > Permalinks or run "wp rewrite flush" (%2$s)' ),
		'broken'  => array( Severity::Blocker, 'Addresses of %1$s worked in the baseline and do not open now (%2$s)' ),
		'moved'   => array( Severity::Warning, 'Addresses of %1$s changed since the baseline and the old ones do not open: check that they redirect (%2$s)' ),
		'missing' => array( Severity::Warning, 'Addresses of %1$s do not open (%2$s)' ),
		'doomed'  => array( Severity::Warning, 'Addresses of %1$s open now but will stop the next time permalinks are saved: nothing registers their rule (%2$s)' ),
	);

	/**
	 * @param list<RouteState> $states
	 * @return list<Finding>
	 */
	public static function findings( array $states ): array {
		$groups = array();
		foreach ( $states as $state ) {
			$fault = self::fault( $state );
			if ( null !== $fault ) {
				$groups[ $fault ][ $state->label ][] = $state->url;
			}
		}
		$findings = array();
		foreach ( self::FAULTS as $fault => [ $severity, $message ] ) {
			$types = $groups[ $fault ] ?? array();
			if ( array() !== $types ) {
				$urls       = array_merge( ...array_values( $types ) );
				$example    = 1 === count( $urls ) ? $urls[0] : sprintf( '%d in the sample, such as %s', count( $urls ), $urls[0] );
				$findings[] = new Finding( $severity, 'routing', sprintf( $message, self::names( array_keys( $types ) ), $example ), array( 'urls' => $types ) );
			}
		}
		return $findings;
	}

	/** @param list<string> $labels */
	private static function names( array $labels ): string {
		$more = count( $labels ) - self::SHOWN_TYPES;
		return 'the ' . implode( ', the ', array_slice( $labels, 0, self::SHOWN_TYPES ) ) . ( $more > 0 ? " and $more more" : '' );
	}

	private static function fault( RouteState $state ): ?string {
		$worked = $state->before === $state->expected;
		if ( ! $state->registered ) {
			return $worked ? 'gone' : null;
		}
		if ( null === $state->url_now ) {
			return null;
		}
		if ( $state->stored === $state->expected ) {
			return self::MISSING === $state->generated ? 'doomed' : null;
		}
		if ( $state->url !== $state->url_now ) {
			return 'moved';
		}
		return match ( true ) {
			$state->generated === $state->expected => 'stale',
			$worked                                => 'broken',
			self::MISSING === $state->stored       => 'missing',
			default                                => null,
		};
	}
}
