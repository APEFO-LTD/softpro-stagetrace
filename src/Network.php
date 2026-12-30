<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use SoftPro\Stagetrace\RedirectMap\Url;

/** One origin decision and one response per call. No automatic discovery or redirects. */
final class Network {
	/** The answer to a request that led to an address nobody has approved: another site, a login page or a private query. */
	public const OUTSIDE = 'It redirects outside the confirmed scope';
	/** The only query that is requested: a page of a site with plain permalinks. */
	private const NUMBERED = '/^(?:p|page_id|cat|product_id)=\d+$/D';
	/** Bytes of an answer that are read: 2 MiB. Pages with styles inside have more than one. */
	private const LIMIT = 2097152;
	/**
	 * @param list<string> $origins
	 */
	public static function permitted( string $url, array $origins ): bool {
		if ( strlen( $url ) > 1024 || preg_match( '~[\x00-\x20\x7f\\\\#]~', $url ) || ! preg_match( '~^https?://[a-z0-9.-]+(?:/|$)~i', $url ) ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = strtolower( rawurldecode( rawurldecode( Url::path( $url ) ) ) );
		if ( ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) || ! preg_match( '/\.[a-z][a-z0-9-]+$/D', $host ) || preg_match( '/\.(localhost|local|internal|onion|lan|home|invalid)$/', $host ) ) {
			return false;
		}
		if ( ! in_array( Url::origin( $url ), $origins, true ) ) {
			return false;
		}
		if ( preg_match( '~[\x00-\x1f\\\\%]|\.\.|/(?:wp-admin|wp-login\.php|wp-json|wp-cron\.php|xmlrpc\.php|cart|checkout|my-account|logout|add-to-cart|wc-api|order-pay|customer-logout)(?:[/?;]|$)~', $path ) ) {
			return false;
		}
		$parts = explode( '?', $path, 2 );
		return ! isset( $parts[1] ) || preg_match( self::NUMBERED, $parts[1] ) === 1;
	}
	public static function public_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( str_contains( $ip, ':' ) ) {
			return preg_match( '/^[23][a-f0-9]{3}:/i', $ip ) === 1 && ! preg_match( '/^(?:2001:(?:0*:|db8:|[12][0-9a-f]:)|2002:|3fff:)/i', $ip );
		}
		return ! preg_match( '/^(?:0\.|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|169\.254\.|192\.0\.|192\.88\.99\.|198\.(?:1[89]|51\.100)\.|203\.0\.113\.|22[4-9]\.|23\d\.)/', $ip );
	}
	/** A server may send an address with bytes that are not UTF-8. The database refuses a checkpoint with them. */
	public static function utf8( string $sent ): string {
		return preg_match( '//u', $sent ) ? $sent : (string) preg_replace_callback( '/[\x80-\xff]/', static fn( $found ) => rawurlencode( $found[0] ), $sent );
	}
	/**
	 * Whether the server refused or did not answer. A redirect to another site is an answer.
	 *
	 * @param array<string,mixed> $r
	 */
	public static function refused( array $r ): bool {
		return self::OUTSIDE !== ( $r['error'] ?? '' ) && ( in_array( $r['status'], array( 0, 401, 403, 429 ), true ) || $r['status'] >= 500 || ! empty( $r['challenge'] ) );
	}
	/**
	 * @param list<string> $origins
	 * @return array<string,mixed>
	 */
	public static function fetch( string $url, array $origins, ?string $login = null ): array {
		$deny = array(
			'status' => 0,
			'error'  => 'Origin, DNS or transport refused',
		);
		if ( ! self::permitted( $url, $origins ) ) {
			return array(
				'status' => 0,
				'error'  => 'URL outside allowed public scope. Check path and approved origin.',
			);
		}
		if ( ! function_exists( 'dns_get_record' ) || ! function_exists( 'curl_init' ) || defined( 'WP_PROXY_HOST' ) ) {
			return $deny;
		}
		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL && ( new \WP_Http() )->block_request( $url ) ) {
			return array(
				'status' => 0,
				'error'  => 'WordPress external request policy blocked this host.',
			);
		}
		if ( ! wp_http_validate_url( $url ) || ! class_exists( '\WpOrg\Requests\Transport\Curl' ) || ! \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => true ) ) ) {
			return $deny;
		}
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$secure = str_starts_with( strtolower( $url ), 'https://' );
		$ips    = array();
		foreach ( (array) dns_get_record( $host, DNS_A | DNS_AAAA ) as $record ) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? null;
			if ( ! $ip ) {
				continue;
			}
			if ( ! self::public_ip( $ip ) ) {
				return $deny;
			}
			if ( ! str_contains( $ip, ':' ) ) {
				$ips[] = $ip;
			}
		}
		if ( ! $ips ) {
			return array(
				'status' => 0,
				'error'  => 'No supported public IPv4 address returned by DNS.',
			);
		}
		$target  = $host . ':' . ( $secure ? '443' : '80' ) . ':' . $ips[0];
		$pinned  = false;
		$pin     = static function ( $handle, $args, $request ) use ( $url, $target, &$pinned ) {
			if ( $request !== $url ) {
				return;
			}
            // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Pin DNS on WordPress HTTP API's own handle. wp_safe_remote_get has no IP pin argument.
			$pinned = curl_setopt_array(
				$handle,
				array(
					CURLOPT_RESOLVE        => array( $target ),
					CURLOPT_PROXY          => '',
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_FRESH_CONNECT  => true,
					CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_SSL_VERIFYHOST => 2,
				)
			);
			if ( ! $pinned ) {
				throw new \RuntimeException( 'Pin failed.' );
			}
		};
		$headers = array( 'Accept-Encoding' => 'identity' );
		if ( $login && $secure ) {
			$headers['Authorization'] = $login;
		}
		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );
		try {
			$r = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => self::LIMIT + 1,
					'sslverify'           => true,
					'headers'             => $headers,
					'cookies'             => array(),
					'user-agent'          => 'SoftPro-Stagetrace/' . VERSION,
					'decompress'          => false,
				)
			);
		} catch ( \Throwable ) {
			return $deny;
		} finally {
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}
		if ( is_wp_error( $r ) || ! $pinned ) {
			return $deny;
		}
		$body     = wp_remote_retrieve_body( $r );
		$status   = (int) wp_remote_retrieve_response_code( $r );
		$get      = static fn( $k ) => self::utf8( implode( ', ', (array) wp_remote_retrieve_header( $r, $k ) ) );
		$location = $get( 'location' );
		if ( '' !== $location && ! self::permitted( Url::resolve( $url, $location ), $origins ) ) {
			return array(
				'status' => 0,
				'error'  => self::OUTSIDE,
			);
		}
		$retry  = $get( 'retry-after' );
		$packed = ! in_array( strtolower( $get( 'content-encoding' ) ), array( '', 'identity' ), true );
		return array(
			'status'     => $status,
			'location'   => $location,
			'body'       => $body,
			'robots'     => implode( "\n", (array) wp_remote_retrieve_header( $r, 'x-robots-tag' ) ),
			'link'       => $get( 'link' ),
			'type'       => strtolower( $get( 'content-type' ) ),
			'retry'      => min( 300, max( 0, ctype_digit( $retry ) ? (int) $retry : (int) strtotime( $retry ) - time() ) ),
			'age'        => max( 0, (int) $get( 'age' ) ),
			'challenge'  => $get( 'cf-mitigated' ) === 'challenge',
			'compressed' => $packed,
			'truncated'  => $packed || strlen( $body ) > self::LIMIT || (int) $get( 'content-length' ) > strlen( $body ),
		);
	}
	/**
	 * Why the HTML of an answer was not read. Empty when it was.
	 *
	 * @param array<string,mixed> $r
	 */
	public static function unread( array $r ): string {
		return match ( true ) {
			! str_contains( $r['type'], 'html' )  => 'The address did not answer with an HTML page',
			'' === $r['body']                     => 'The page is empty. Look for a PHP error',
			! empty( $r['compressed'] )           => 'The server compressed the page although the request asked for plain text. Its HTML was not checked',
			strlen( $r['body'] ) > self::LIMIT    => 'The page is larger than 2 MiB. Its HTML was not checked',
			! empty( $r['truncated'] )            => 'The page did not arrive complete. Its HTML was not checked',
			default                               => '',
		};
	}
	/**
	 * @param array<string,mixed> $r
	 * @param array<int,mixed> $checks
	 * @return array<string,mixed>
	 */
	public static function inspect( string $url, array $r, array $checks = array() ): array {
		$status = $r['status'];
		$facts  = array( 'status' => $status );
		if ( ! empty( $r['challenge'] ) || in_array( $status, array( 0, 401, 403, 429 ), true ) || $status >= 500 ) {
			return $facts + array( 'error' => $r['error'] ?? ( ! empty( $r['challenge'] ) ? 'A browser challenge prevented verification.' : 'Response unavailable, HTTP ' . $status ) );
		}
		if ( 200 !== $status ) {
			return $facts + array( 'location' => $r['location'] ?? '' );
		}
		$facts['header_noindex'] = self::noindex( $r['robots'] );
		$unread                  = class_exists( 'DOMDocument' ) ? self::unread( $r ) : 'The PHP extension DOM is missing. HTML cannot be checked';
		if ( '' !== $unread ) {
			return $facts + array( 'error' => $unread );
		}
		// Without a word the parser drops all text after a byte that is not UTF-8 (libxml 2.13+) and stops at 256 nested elements.
		$body = function_exists( 'mb_scrub' ) ? mb_scrub( $r['body'], 'UTF-8' ) : $r['body'];
		$dom  = new \DOMDocument();
		if ( ! $dom->loadHTML( '<?xml encoding="UTF-8">' . $body . '<!--stagetrace-end-->', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
			return $facts + array( 'error' => 'Invalid HTML' );
		}
		$xpath = new \DOMXPath( $dom );
		if ( ! $xpath->query( '//comment()[.="stagetrace-end"]' )->length ) {
			return $facts + array( 'error' => 'The HTML could not be read to its end' );
		}
		$robots = '';
		// Google also obeys a tag that stray output has pushed out of the head.
		foreach ( $xpath->query( '//meta[@name][not(ancestor::noscript or ancestor::template)]' ) as $tag ) {
			if ( $tag instanceof \DOMElement && in_array( strtolower( $tag->getAttribute( 'name' ) ), array( 'robots', 'googlebot' ), true ) ) {
				$robots .= "\n" . $tag->getAttribute( 'content' );
			}
		}
		$links = array();
		foreach ( $xpath->query( '//head/link[@href]' ) as $tag ) {
			if ( $tag instanceof \DOMElement ) {
				$links[] = array( strtolower( $tag->getAttribute( 'rel' ) ), $tag->getAttribute( 'href' ), strtolower( $tag->getAttribute( 'hreflang' ) ) );
			}
		}
		preg_match_all( '~<([^>]+)>\s*;([^,]+)~', $r['link'], $headers, PREG_SET_ORDER );
		foreach ( $headers as [, $target, $attrs] ) {
			if ( preg_match( '/\brel=["\x27]?([a-z-]+)/i', $attrs, $rel ) ) {
				preg_match( '/hreflang=["\x27]?([a-z0-9-]+)/i', $attrs, $lang );
				$links[] = array( strtolower( $rel[1] ), $target, strtolower( $lang[1] ?? '' ) );
			}
		}
		if ( count( $links ) > 300 ) {
			return $facts + array( 'error' => 'Link parsing budget exceeded' );
		}
		$canonical = array();
		foreach ( $links as [$rel, $target] ) {
			if ( 'canonical' === $rel ) {
				$canonical[] = self::clean( Url::resolve( $url, $target ) );
			}
		}
		$facts += array(
			'meta_noindex'    => self::noindex( $robots ),
			'noindex'         => $facts['header_noindex'] || self::noindex( $robots ),
			'canonical'       => array_unique( $canonical ),
			'canonical_count' => count( $canonical ),
			'complete'        => self::closed( $body ),
		);
		return apply_filters( 'softpro_stagetrace_document', $facts, $xpath, $links, $url, $checks );
	}
	/** Whether the page has a closing html tag. A script, a comment or an attribute can hold the same characters. */
	private static function closed( string $html ): bool {
		$tags  = new \WP_HTML_Tag_Processor( $html );
		$query = array(
			'tag_name'    => 'html',
			'tag_closers' => 'visit',
		);
		while ( $tags->next_tag( $query ) ) {
			if ( $tags->is_tag_closer() ) {
				return true;
			}
		}
		return false;
	}
	/** One header or tag per line. A crawler's name counts for the rules after it, up to the next name. */
	private static function noindex( string $robots ): bool {
		foreach ( explode( "\n", strtolower( $robots ) ) as $line ) {
			$google = true;
			foreach ( explode( ',', $line ) as $rule ) {
				if ( preg_match( '/^\s*(max-|unavailable_after)/', $rule ) ) {
					continue;
				}
				if ( preg_match( '/^\s*([a-z0-9_-]+)\s*:(.*)$/', $rule, $named ) ) {
					$google = 'googlebot' === $named[1];
					$rule   = $named[2];
				}
				if ( $google && preg_match( '/\b(noindex|none)\b/', $rule ) ) {
					return true;
				}
			}
		}
		return false;
	}
	/** An address for the report. A query names another page but may be private: only the number of a WordPress page is kept. */
	public static function clean( string $url ): string {
		if ( ! Url::origin( $url ) || strlen( $url ) > 1024 || preg_match( '/[\x00-\x20]/', $url ) ) {
			return '';
		}
		[ $page, $query ] = explode( '?', explode( '#', $url, 2 )[0], 2 ) + array( '', '' );
		if ( '' === $query ) {
			return $page;
		}
		return $page . '?' . ( preg_match( self::NUMBERED, $query ) ? $query : '…' );
	}
}
