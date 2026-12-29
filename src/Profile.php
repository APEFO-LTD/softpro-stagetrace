<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use InvalidArgumentException;
use SoftPro\Stagetrace\RedirectMap\Url;
use SoftPro\Stagetrace\Traces\DatabaseScanner;
use SoftPro\Stagetrace\Traces\HostMatcher;

final class Profile {
	/**
	 * @return array<string,mixed>
	 */
	public static function current(): array {
		$p = Store::get( 'settings' );
		if ( ( $p['home'] ?? '' ) !== home_url( '/' ) ) {
			$p = array();
		}
		if ( ! defined( 'SOFTPRO_STAGETRACE_PRO_READY' ) && ! empty( $p['advanced'] ) ) {
			unset( $p['rules'], $p['checks'] );
			$p['advanced'] = false;
			$p['sitemap']  = '';
			$p['schema']   = '';
			$p['profile']  = 'Default';
		}
		return $p + array(
			'home'        => home_url( '/' ),
			'environment' => 'unknown',
			'profile'     => 'Default',
			'hosts'       => '',
			'urls'        => '',
			'http'        => false,
			'origins'     => array( Url::origin( home_url( '/' ) ) ),
			'pages'       => array(),
			'skip_tables' => array(),
			'custom'      => array(),
			'retention'   => 30,
			'batch'       => 8,
			'age'         => 14,
			'sitemap'     => '',
			'schema'      => '',
			'advanced'    => false,
			'robots'      => false,
		);
	}
	/**
	 * @return list<string>
	 */
	public static function lines( string $text ): array {
		return array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/\R/', $text ) ) ) ) );
	}
	/**
	 * @param array<string,string> $in
	 * @return array<string,mixed>
	 */
	public static function parse( array $in ): array {
		$p                = self::current();
		$p['environment'] = $in['environment'] ?? 'unknown';
		if ( ! in_array( $p['environment'], array( 'production', 'staging', 'unknown' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid environment.' );
		}
		$hosts = trim( $in['hosts'] ?? '' );
		if ( strlen( $hosts ) > 500 || substr_count( $hosts, ',' ) > 9 ) {
			throw new InvalidArgumentException( 'Use up to ten staging hosts.' );
		}
		$p['hosts']       = $hosts ? implode( ',', ( new HostMatcher( explode( ',', $hosts ) ) )->hosts() ) : '';
		$p['retention']   = min( 365, max( 1, (int) ( $in['retention'] ?? 30 ) ) );
		$p['age']         = min( 90, max( 1, (int) ( $in['age'] ?? 14 ) ) );
		$p['batch']       = min( 30, max( 1, (int) ( $in['batch'] ?? 8 ) ) );
		$p['skip_tables'] = array_values( array_intersect( DatabaseScanner::scope(), array_map( 'trim', explode( ',', $in['exclude'] ?? '' ) ) ) );
		$p['custom']      = array();
		foreach ( self::lines( $in['custom'] ?? '' ) as $field ) {
			if ( ! preg_match( '/^([a-z][a-z0-9_]{1,48})\.([a-z][a-z0-9_]{1,48})$/D', $field, $m ) || preg_match( '/user|secret|auth|payment|session|token|key|billing|customer|order|backup|cookie|pass|log|comment|form|action|mail|address|phone|card|entry|meta|option|transact|wc_|woo|_ip|cache/', $field ) || in_array( $m[1], DatabaseScanner::scope(), true ) ) {
				throw new InvalidArgumentException( 'Use a non-sensitive custom table.column, without the WordPress prefix.' );
			}
			$p['custom'][ $m[1] ][] = $m[2];
		}
		if ( count( self::lines( $in['custom'] ?? '' ) ) > 10 ) {
			throw new InvalidArgumentException( 'Select up to ten custom fields.' );
		}
		$p['http']    = ! empty( $in['http'] );
		$p['robots']  = ! empty( $in['robots'] ) && $p['http'];
		$p['origins'] = array( Url::origin( home_url( '/' ) ) );
		foreach ( self::lines( $in['origins'] ?? '' ) as $origin ) {
			$origin = rtrim( strtolower( $origin ), '/' );
			if ( Url::origin( $origin ) !== $origin || ! Network::permitted( $origin, array( $origin ) ) ) {
				throw new InvalidArgumentException( 'Enter exact public HTTP(S) origins without a port or path.' );
			}
			$p['origins'][] = $origin;
		}
		$p['origins'] = array_values( array_unique( $p['origins'] ) );
		if ( count( $p['origins'] ) > 10 ) {
			throw new InvalidArgumentException( 'Use up to ten origins.' );
		}
		$p['urls']  = trim( $in['urls'] ?? '' );
		$p['pages'] = array();
		foreach ( self::lines( $p['urls'] ) as $line ) {
			[$path, $expect, $canonical] = array_pad( array_map( 'trim', explode( '|', $line, 3 ) ), 3, '' );
			$url                         = Url::resolve( $p['home'], $path );
			if ( '200' === $expect ) {
				$expect = 'any';
			}
			if ( isset( $p['pages'][ $url ] ) ) {
				throw new InvalidArgumentException( 'Each key page needs a single policy. Remove duplicate URLs.' );
			}
			if ( ! Network::permitted( $url, $p['origins'] ) || ! in_array( $expect, array( '', 'index', 'noindex', 'any', '404', '410' ), true ) || ( $canonical && ! Network::permitted( Url::resolve( $url, $canonical ), $p['origins'] ) ) ) {
				throw new InvalidArgumentException( 'Check page URL, policy and confirmed origins. Use public URLs without sensitive queries.' );
			}
			$p['pages'][ $url ] = array(
				'expect'    => $expect ? $expect : ( 'staging' === $p['environment'] ? 'noindex' : 'index' ),
				'canonical' => $canonical ? Url::resolve( $url, $canonical ) : '',
			);
		}
		if ( count( $p['pages'] ) > 100 || strlen( $p['urls'] ) > 30000 ) {
			throw new InvalidArgumentException( 'Split the profile into batches of up to 100 pages.' );
		}
		unset( $p['rules'], $p['checks'] );
		$p['advanced'] = false;
		$p['profile']  = 'Default';
		$p['sitemap']  = '';
		$p['schema']   = '';
		return apply_filters( 'softpro_stagetrace_profile', $p, $in );
	}
	/**
	 * @param array<string,mixed> $p
	 */
	public static function fingerprint( array $p ): string {
		unset( $p['retention'], $p['batch'], $p['age'] );
		return hash( 'sha256', wp_json_encode( $p ) );
	}
}
