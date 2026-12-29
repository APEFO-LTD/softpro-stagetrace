<?php
/**
 * Turns the results of a map into findings.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;

/** Rows that were not verified are never counted as right. */
final class MapReport {

	private const SHOWN_LINES = 10;

	/**
	 * @param list<MapRow>         $rows
	 * @param array<int,RowResult> $results By line.
	 * @return list<Finding>
	 */
	public static function findings( array $rows, array $results, MissingPages $missing ): array {
		$findings = match ( $missing ) {
			MissingPages::Honest     => array(),
			MissingPages::SentToHome => array( new Finding( Severity::Warning, 'map', 'Missing addresses are sent to the home page, so a lost redirect does not show as a 404' ) ),
			MissingPages::AnswerOk   => array( new Finding( Severity::Warning, 'map', 'Missing addresses open a page instead of a 404, so a lost redirect is hard to see' ) ),
			MissingPages::Unknown    => array( new Finding( Severity::NotVerified, 'map', 'The site refused the first request, so it is not known how it answers for a missing address' ) ),
		};
		$unverified = array();
		$unreached  = array();
		foreach ( $rows as $row ) {
			$result = $results[ $row->line ] ?? null;
			if ( null === $result ) {
				$unreached[] = $row->line;
			} elseif ( Severity::NotVerified === $result->severity ) {
				$unverified[ $result->reason ][] = $row->line;
			} elseif ( null !== $result->severity ) {
				$findings[] = new Finding(
					$result->severity,
					'map',
					sprintf( 'Line %d, %s: %s', $row->line, Url::path( $row->old ), $result->reason ),
					array(
						'line'         => $row->line,
						'old_url'      => $row->old,
						'expected_url' => $row->expected,
					)
				);
			}
		}
		foreach ( $unverified as $reason => $lines ) {
			$findings[] = new Finding( Severity::NotVerified, 'map', sprintf( '%s: %s (%s)', $reason, self::rows( $lines ), self::lines( $lines ) ), array( 'lines' => $lines ) );
		}
		if ( array() !== $unreached ) {
			$findings[] = new Finding( Severity::NotVerified, 'map', sprintf( '%s not checked (%s). Run the same command again to continue', self::rows( $unreached ) . ( 1 === count( $unreached ) ? ' was' : ' were' ), self::lines( $unreached ) ), array( 'lines' => $unreached ) );
		}
		return $findings;
	}

	/** @param list<int> $lines */
	private static function rows( array $lines ): string {
		return 1 === count( $lines ) ? '1 row' : count( $lines ) . ' rows';
	}

	/** @param list<int> $lines */
	public static function lines( array $lines ): string {
		$more = count( $lines ) - self::SHOWN_LINES;
		return 'line ' . implode( ', ', array_slice( $lines, 0, self::SHOWN_LINES ) ) . ( $more > 0 ? " and $more more" : '' );
	}
}
