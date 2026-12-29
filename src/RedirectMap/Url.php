<?php
/**
 * Address comparison and resolution.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

/** Only http and https addresses without credentials are accepted. */
final class Url {

	/** @return bool Whether both addresses are the same page. A trailing slash alone makes no difference. */
	public static function same( string $a, string $b ): bool {
		$a = self::normalize( $a );
		return null !== $a && self::normalize( $b ) === $a;
	}

	/** @return string|null One spelling per page, for comparing and as an array key; null when it is not a web address. */
	public static function normalize( string $url ): ?string {
		$origin = self::origin( $url );
		if ( null === $origin ) {
			return null;
		}
		$path  = (string) preg_replace_callback(
			'~%([0-9a-f]{2})|([^\x21-\x7e])~i',
			static function ( array $found ): string {
				$char = $found[2] ?? (string) hex2bin( $found[1] );
				return preg_match( '/[a-z0-9._\~-]/i', $char ) ? $char : '%' . strtoupper( bin2hex( $char ) );
			},
			self::path( $url )
		);
		$parts = explode( '?', $path, 2 );
		return $origin . rtrim( $parts[0], '/' ) . '/' . ( isset( $parts[1] ) ? '?' . $parts[1] : '' );
	}

	/** @return string|null Scheme, host and port in lower case. Null for anything that must not be requested. */
	public static function origin( string $url ): ?string {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- unit tests run without WordPress.
		if ( ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}
		$port = $parts['port'] ?? null;
		$port = null === $port || ( 'http' === $scheme ? 80 : 443 ) === $port ? '' : ":$port";
		return "$scheme://" . strtolower( $parts['host'] ) . $port;
	}

	/** Turns a Location header or a canonical into a full address. */
	public static function resolve( string $base, string $location ): string {
		$location = trim( $location );
		if ( preg_match( '~^[a-z][a-z0-9+.-]*:~i', $location ) ) {
			return $location;
		}
		$origin = (string) self::origin( $base );
		if ( str_starts_with( $location, '//' ) ) {
			return strstr( $origin, '//', true ) . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}
		$path = explode( '?', self::path( $base ), 2 )[0];
		if ( '' === $location || '?' === $location[0] ) {
			return $origin . $path . $location;
		}
		[ $relative, $query ] = explode( '?', $location, 2 ) + array( '', null );
		$segments             = array();
		foreach ( explode( '/', substr( $path, 0, (int) strrpos( $path, '/' ) + 1 ) . $relative ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $segments );
			} elseif ( '.' !== $segment ) {
				$segments[] = $segment;
			}
		}
		return $origin . '/' . ltrim( implode( '/', $segments ), '/' ) . ( null === $query ? '' : "?$query" );
	}

	/** @param array<string,string> $moves Origin => origin that answers for it, such as staging before a launch. */
	public static function move( string $url, array $moves ): string {
		$origin = self::origin( $url );
		return null !== $origin && isset( $moves[ $origin ] ) ? $moves[ $origin ] . self::path( $url ) : $url;
	}

	/** Path and query, as written, without the fragment. */
	public static function path( string $url ): string {
		$rest = (string) preg_replace( '~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', $url );
		$rest = explode( '#', $rest, 2 )[0];
		return str_starts_with( $rest, '/' ) ? $rest : "/$rest";
	}
}
