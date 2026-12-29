<?php
/**
 * Reads one address over HTTP.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

interface Fetcher {

	/** Must not follow redirects: each step is judged on its own. */
	public function get( string $url ): Response;
}
