<?php
/**
 * Checks a whole map, in parts if need be.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use Closure;

final class MapRun {

	private const SAVE_EVERY = 10;

	public function __construct( private RowChecker $checker, private Pace $pace ) {}

	/**
	 * @param list<MapRow>                             $rows
	 * @param array<int,RowResult>                     $done Results of an interrupted run, by line. Rows that were not right are asked again.
	 * @param Closure(array<int,RowResult>):mixed      $save Keeps the results so far.
	 * @param (Closure(MapRow,RowResult):mixed)|null   $tell Shows progress.
	 * @return array<int,RowResult> Results by line. Rows without one were not reached.
	 */
	public function check( array $rows, array $done, Closure $save, ?Closure $tell = null ): array {
		$results = array_filter( $done, static fn( RowResult $result ): bool => null === $result->severity );
		$unsaved = 0;
		foreach ( $rows as $row ) {
			if ( isset( $results[ $row->line ] ) ) {
				continue;
			}
			if ( $this->pace->must_stop() ) {
				break;
			}
			$results[ $row->line ] = $this->checker->check( $row );
			if ( null !== $tell ) {
				$tell( $row, $results[ $row->line ] );
			}
			if ( self::SAVE_EVERY === ++$unsaved ) {
				$save( $results );
				$unsaved = 0;
			}
		}
		if ( $unsaved > 0 ) {
			$save( $results );
		}
		return $results;
	}
}
