<?php
/**
 * The state of the site before a release.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

/**
 * Kept in one option that WordPress does not load on ordinary requests.
 *
 * @phpstan-import-type Route from Routing\RouteSampler
 */
final class Baseline {

	private const OPTION  = 'softpro_stagetrace_baseline';
	private const VERSION = 1;

	/**
	 * @param int               $time     Unix time.
	 * @param string            $home     Address of the site.
	 * @param list<Route>       $routes   Sampled addresses with their answers.
	 * @param array<int,string> $webhooks Status by id.
	 */
	public function __construct( public readonly int $time, public readonly string $home, public readonly array $routes, public readonly array $webhooks ) {}

	public static function load(): ?self {
		$stored = get_option( self::OPTION );
		if ( ! is_array( $stored ) || self::VERSION !== ( $stored['version'] ?? null ) ) {
			return null;
		}
		return new self( $stored['time'], $stored['home'], $stored['routes'], $stored['webhooks'] );
	}

	public function save(): bool {
		$data = array( 'version' => self::VERSION ) + get_object_vars( $this );
		return update_option( self::OPTION, $data, false ) || get_option( self::OPTION ) === $data;
	}
}
