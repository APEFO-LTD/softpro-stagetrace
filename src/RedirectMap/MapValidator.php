<?php
/**
 * Finds faults inside a redirect map without any request.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use Closure;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;

/** Groups the rows that share a fault, so a bad pattern in a large map is one finding. */
final class MapValidator {

	private const HOME_NAMES = '~^/(?:|home|index\.(?:php|html?))/?$~i';

	private string $home;

	/** @param Closure(string):Target $lookup Asks WordPress about an address of this site. */
	public function __construct( string $home, private Closure $lookup ) {
		$this->home = $home;
	}

	/**
	 * @param list<MapRow> $rows
	 * @return list<Finding>
	 */
	public function check( array $rows ): array {
		$by_old   = array();
		$findings = array();
		foreach ( $rows as $row ) {
			$by_old[ (string) Url::normalize( $row->old ) ][] = $row;
		}
		foreach ( $by_old as $same ) {
			if ( count( $same ) > 1 ) {
				$targets    = array_unique( array_map( static fn( MapRow $row ): string => $row->is_removed() ? 'removed' : (string) Url::normalize( (string) $row->expected ), $same ) );
				$findings[] = count( $targets ) > 1
					? self::finding( Severity::Blocker, 'The same old address has different targets', $same )
					: self::finding( Severity::Warning, 'The same old address is listed more than once', $same );
			}
		}

		$first = array_map( static fn( array $same ): MapRow => $same[0], $by_old );
		$loops = $this->loops( $first );
		foreach ( $loops as $loop ) {
			$findings[] = self::finding( Severity::Blocker, 'Redirect loop', $loop );
		}
		$looping = array_merge( ...$loops );

		$groups = array_fill_keys( array( 'removed', 'draft', 'chain', 'home', 'unknown' ), array() );
		foreach ( $first as $row ) {
			if ( $row->is_redirect() && ! in_array( $row, $looping, true ) ) {
				$kind = $this->fault( $row, $first );
				if ( null !== $kind ) {
					$groups[ $kind ][] = $row;
				}
			}
		}
		$meanings = array(
			'removed' => array( Severity::Blocker, 'The target is itself listed as removed' ),
			'draft'   => array( Severity::Blocker, 'The target is not published' ),
			'chain'   => array( Severity::Warning, 'The target is the old address of another redirect: point to the last address' ),
			'home'    => array( Severity::Warning, 'Sent to the home page: search engines treat this as a missing page' ),
			'unknown' => array( Severity::Warning, 'WordPress does not know the target: a plugin or a file may answer, the request will tell' ),
		);
		foreach ( $meanings as $kind => [ $severity, $message ] ) {
			if ( array() !== $groups[ $kind ] ) {
				$findings[] = self::finding( $severity, $message, $groups[ $kind ] );
			}
		}
		return $findings;
	}

	/** @param array<string,MapRow> $rows */
	private function fault( MapRow $row, array $rows ): ?string {
		$expected = (string) $row->expected;
		$next     = $rows[ (string) Url::normalize( $expected ) ] ?? null;
		if ( null !== $next && ! Url::same( $row->old, $expected ) ) {
			if ( $next->is_removed() ) {
				return 'removed';
			}
			if ( $next->is_redirect() ) {
				return 'chain';
			}
		}
		if ( Url::same( $expected, $this->home ) ) {
			return preg_match( self::HOME_NAMES, Url::path( $row->old ) ) ? null : 'home';
		}
		if ( Url::origin( $expected ) !== Url::origin( $this->home ) ) {
			return null;
		}
		return match ( ( $this->lookup )( $expected ) ) {
			Target::Found       => null,
			Target::Unpublished => 'draft',
			Target::Unknown     => 'unknown',
		};
	}

	/**
	 * @param array<string,MapRow> $rows Rows by normalized old address.
	 * @return list<list<MapRow>>
	 */
	private function loops( array $rows ): array {
		$loops = array();
		$done  = array();
		foreach ( array_keys( $rows ) as $start ) {
			$trail = array();
			$key   = $start;
			while ( isset( $rows[ $key ] ) && $rows[ $key ]->is_redirect() && ! isset( $done[ $key ] ) ) {
				$done[ $key ]  = true;
				$trail[ $key ] = $rows[ $key ];
				$key           = (string) Url::normalize( (string) $rows[ $key ]->expected );
			}
			if ( isset( $trail[ $key ] ) ) {
				$loops[] = array_values( array_slice( $trail, (int) array_search( $key, array_keys( $trail ), true ) ) );
			}
		}
		return $loops;
	}

	/** @param list<MapRow> $rows */
	private static function finding( Severity $severity, string $message, array $rows ): Finding {
		$lines = array_map( static fn( MapRow $row ): int => $row->line, $rows );
		return new Finding( $severity, 'map', $message . ' (' . MapReport::lines( $lines ) . ')', array( 'lines' => $lines ) );
	}
}
