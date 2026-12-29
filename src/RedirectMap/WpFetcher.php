<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use SoftPro\Stagetrace\Network;
final class WpFetcher implements Fetcher {
	/** @param list<string> $origins */
	public function __construct( private ?Credentials $credentials = null, private array $origins = array() ) {}
	public function get( string $url ): Response {
		$start     = microtime( true );
		$r         = Network::fetch( $url, $this->origins, $this->credentials?->header_for( $url ) );
		$html      = 200 === $r['status'] && str_contains( $r['type'] ?? '', 'html' );
		$canonical = $html ? Response::canonical_in( $r['body'] ) : null;
		if ( null !== $canonical ) {
			$canonical = Network::clean( Url::resolve( $url, Network::utf8( $canonical ) ) );
		}
		if ( $html && ! empty( $r['truncated'] ) && ! str_contains( strtolower( $r['body'] ), '</head>' ) ) {
			return new Response( 0, error:'Incomplete document head' );
		}
		return new Response( $r['status'], $r['location'] ?? null, $canonical, ! empty( $r['retry'] ) ? $r['retry'] : null, $r['challenge'] ?? false, microtime( true ) - $start, $r['error'] ?? '' );
	}
}
