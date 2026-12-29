<?php
/**
 * Runs the checks on a site without installing the plugin: wp --require=<folder>/trial.php stagetrace verify
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_hook(
		'after_wp_load',
		static function (): void {
			require_once __DIR__ . '/softpro-stagetrace.php';
		}
	);
}
