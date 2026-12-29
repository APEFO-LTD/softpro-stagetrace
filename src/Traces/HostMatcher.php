<?php
/**
 * Finds staging hosts in stored text.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Traces;

use InvalidArgumentException;

/**
 * Counts references to staging hosts in plain, JSON-escaped and URL-encoded text.
 *
 * A host may carry a port and a path ("localhost:8080", "example.com/staging"). Subdomains of a staging
 * host count as staging; hosts that only end or begin the same way do not.
 */
final class HostMatcher {

	/** The host must not continue an unrelated name. An escape such as %2F or \n also ends on a letter or digit. */
	private const START = '(?:(?<![a-z0-9-])|(?<=%[0-9a-f]{2})|(?<=%25[0-9a-f]{2})|(?<=\\\\u[0-9a-f]{4})|(?<=\\\\[nrt]))';
	private const END   = '(?![a-z0-9-])(?!\.[a-z0-9])';

	/** Ways a separator is written in stored text. */
	private const SEPARATORS = array(
		'/' => '(?:\\\\?/|\\\\u002f|%2f|%252f)',
		':' => '(?::|%3a|%253a)',
	);

	/** @var list<string> */
	private array $hosts;

	/** @var list<string> Longest first, so "staging.example.com" is not also counted as "example.com". */
	private array $ordered;

	private string $pattern;

	/**
	 * @param array<string> $hosts Staging hosts; full addresses are accepted.
	 * @throws InvalidArgumentException When the list is empty or a host would match unrelated text.
	 */
	public function __construct( array $hosts ) {
		$this->hosts = array_values( array_unique( array_map( self::normalize( ... ), $hosts ) ) );
		if ( array() === $this->hosts ) {
			throw new InvalidArgumentException( 'Name at least one staging host.' );
		}

		$this->ordered = $this->hosts;
		usort( $this->ordered, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$patterns      = array_map( static fn( string $host ): string => '(' . strtr( preg_quote( $host, '~' ), array( '\\:' => self::SEPARATORS[':'] ) + self::SEPARATORS ) . ')', $this->ordered );
		$this->pattern = '~' . self::START . '(?:' . implode( '|', $patterns ) . ')' . self::END . '~i';
	}

	/** @return list<string> Hosts in lower case, without a scheme. */
	public function hosts(): array {
		return $this->hosts;
	}

	/** @return list<string> Lower-case terms for a cheap SQL filter. Text without any of them has no trace. */
	public function search_terms(): array {
		return array_values( array_unique( array_map( static fn( string $host ): string => substr( $host, 0, strcspn( $host, ':/' ) ), $this->hosts ) ) );
	}

	public function count( string $value ): int {
		return (int) preg_match_all( $this->pattern, $value );
	}

	/**
	 * Counts by host. A link sends visitors to staging, an e-mail address does not.
	 *
	 * @return array{links:array<string,int>,emails:array<string,int>}
	 */
	public function find( string $value ): array {
		$found = array(
			'links'  => array(),
			'emails' => array(),
		);
		preg_match_all( $this->pattern, $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			$host = $this->ordered[ array_key_last( $match ) - 1 ];
			$kind = self::is_email( $value, $match[0][1] ) ? 'emails' : 'links';

			$found[ $kind ][ $host ] = ( $found[ $kind ][ $host ] ?? 0 ) + 1;
		}
		return $found;
	}

	/** Whether the host at this offset belongs to "name@host". A login in an address ("https://name:password@host") does not count. */
	private static function is_email( string $value, int $offset ): bool {
		$before = substr( $value, max( 0, $offset - 200 ), min( 200, $offset ) );
		$login  = self::SEPARATORS['/'] . '{2}[^\s"\'<>/?#@]*';
		$at     = '(?:@|%40)(?:[a-z0-9-]+\.)*\z~i';
		return preg_match( "~[a-z0-9._+-]$at", $before ) && ! preg_match( "~$login$at", $before );
	}

	private static function normalize( string $host ): string {
		$host = rtrim( (string) preg_replace( '~^[a-z][a-z0-9+.-]*://~', '', strtolower( trim( $host ) ) ), '/' );
		if ( ! preg_match( '~^[a-z0-9.-]+(?::\d+)?(?:/[^\s?#]*)?$~', $host ) || ! preg_match( '~^(?:localhost|[^/]+:\d+|[^/]*[^./]\.[^./][^/]*)(?:$|[:/])~', $host ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" is not a host name, such as staging.example.com.', $host ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
		}
		return $host;
	}
}
