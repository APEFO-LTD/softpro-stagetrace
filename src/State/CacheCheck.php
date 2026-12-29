<?php
/**
 * Judges the age of cached pages.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\State;

use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;

/** Desktop and mobile visitors get separate files, so one set can be purged and the other forgotten. */
final class CacheCheck {

	/**
	 * @param array{old:int,fresh:int} $desktop Pages saved before and after the release.
	 * @param array{old:int,fresh:int} $mobile
	 * @return list<Finding>
	 */
	public static function judge( array $desktop, array $mobile ): array {
		$details = array(
			'desktop' => $desktop,
			'mobile'  => $mobile,
		);
		foreach ( array( array( 'mobile', $mobile, 'desktop', $desktop ), array( 'desktop', $desktop, 'mobile', $mobile ) ) as [ $name, $set, $other_name, $other ] ) {
			if ( $set['old'] > 0 && 0 === $other['old'] && $other['fresh'] > 0 ) {
				return array( new Finding( Severity::Blocker, 'cache', sprintf( 'The %s cache looks fresh but the %s directory contains %d older files. Verify the served page', $other_name, $name, $set['old'] ), $details ) );
			}
		}
		$old = $desktop['old'] + $mobile['old'];
		return 0 === $old ? array() : array( new Finding( Severity::Warning, 'cache', sprintf( '%d cached pages are older than the release: purge the cache (desktop %d, mobile %d)', $old, $desktop['old'], $mobile['old'] ), $details ) );
	}
}
