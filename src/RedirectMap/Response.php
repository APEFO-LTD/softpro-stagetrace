<?php
/**
 * What an address answered.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

final class Response {

	/** Answers of a firewall, a login or an overloaded server. They say nothing about the page. */
	private const REFUSALS = array( 0, 401, 403, 429, 502, 503, 504 );

	/**
	 * @param int         $status      HTTP status, 0 when there was no answer.
	 * @param string|null $location    Location header, as sent.
	 * @param string|null $canonical   Canonical address in the page, as written.
	 * @param int|null    $retry_after Seconds the server asked to wait.
	 * @param bool        $challenge   Whether a bot check answered instead of the page.
	 * @param float       $seconds     Time the answer took.
	 * @param string      $error       Why there was no answer, or why the page was not read.
	 */
	public function __construct(
		public readonly int $status,
		public readonly ?string $location = null,
		public readonly ?string $canonical = null,
		public readonly ?int $retry_after = null,
		public readonly bool $challenge = false,
		public readonly float $seconds = 0.0,
		public readonly string $error = '',
	) {}

	public function is_refusal(): bool {
		return $this->challenge || in_array( $this->status, self::REFUSALS, true );
	}

	public function is_redirect(): bool {
		return in_array( $this->status, array( 301, 302, 303, 307, 308 ), true );
	}

	public function is_permanent(): bool {
		return 301 === $this->status || 308 === $this->status;
	}

	public static function canonical_in( string $html ): ?string {
		$html = preg_replace( '/<!--.*?-->/s', '', $html ) ?? $html;
		preg_match_all( '/<link\s[^>]*>/i', $html, $links );
		foreach ( $links[0] as $link ) {
			if ( 'canonical' === strtolower( self::attribute( $link, 'rel' ) ) ) {
				$href = self::attribute( $link, 'href' );
				return '' === $href ? null : $href;
			}
		}
		return null;
	}

	private static function attribute( string $tag, string $name ): string {
		if ( ! preg_match( '/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $tag, $match ) ) {
			return '';
		}
		return trim( html_entity_decode( (string) end( $match ), ENT_QUOTES | ENT_HTML5 ) );
	}
}
