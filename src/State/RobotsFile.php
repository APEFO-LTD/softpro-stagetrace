<?php
/**
 * Reads robots.txt.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\State;

final class RobotsFile {

	/** Whether Google may not read any page. A group for Googlebot replaces the group for everyone. */
	public static function closes_site( string $text ): bool {
		$groups  = array();
		$agents  = array();
		$heading = false;
		foreach ( (array) preg_split( '/\R/', (string) preg_replace( '/^\x{FEFF}/u', '', $text ) ) as $line ) {
			if ( ! preg_match( '/^\s*(user-agent|allow|disallow)\s*:\s*([^#]*)/i', (string) $line, $match ) ) {
				continue;
			}
			$field = strtolower( $match[1] );
			$value = trim( $match[2] );
			if ( 'user-agent' === $field ) {
				$agents  = $heading ? $agents : array();
				$heading = true;
				$agent   = strtolower( $value );

				$agents[]         = $agent;
				$groups[ $agent ] = $groups[ $agent ] ?? array();
				continue;
			}
			$heading = false;
			if ( '/' === rtrim( $value, '*' ) ) {
				foreach ( $agents as $agent ) {
					$groups[ $agent ][ $field ] = true;
				}
			}
		}
		$rules = $groups['googlebot'] ?? $groups['*'] ?? array();
		return isset( $rules['disallow'] ) && ! isset( $rules['allow'] );
	}
}
