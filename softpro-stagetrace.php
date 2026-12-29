<?php
/**
 * Plugin Name:       SoftPro Stagetrace
 * Description:       Records your site before a release and checks it afterwards: staging links, permalinks, indexing, cache, webhooks and redirect maps.
 * Version:           0.3.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            SoftPro Digital
 * Author URI:        https://softpro.digital
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Domain Path: /languages
 * Text Domain:       softpro-stagetrace
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.3.1';

spl_autoload_register(
	static function ( string $name ): void {
		if ( str_starts_with( $name, __NAMESPACE__ . '\\' ) ) {
			$file = __DIR__ . '/src/' . strtr( substr( $name, strlen( __NAMESPACE__ ) + 1 ), '\\', '/' ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

// Register bundled translations on older installations without automatic path registration.
if ( version_compare( get_bloginfo( 'version' ), '6.8', '<' ) ) {
	$GLOBALS['wp_textdomain_registry']->set_custom_path( 'softpro-stagetrace', __DIR__ . '/languages' );
}
register_activation_hook(
	__FILE__,
	static function () {
		if ( is_multisite() ) {
			wp_die( esc_html__( 'Single-site WordPress is required.', 'softpro-stagetrace' ) );
		}
		if ( ! wp_next_scheduled( 'softpro_stagetrace_cleanup' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'softpro_stagetrace_cleanup' );
		}
	}
);
register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
		wp_clear_scheduled_hook( 'softpro_stagetrace_cleanup' );
		// During an in-place rollback WP-CLI may already have removed the 0.3 worker files.
		if ( ! is_file( __DIR__ . '/src/Jobs.php' ) || ! is_file( __DIR__ . '/src/Store.php' ) ) {
			return;
		}
		$j = Jobs::current();
		if ( in_array( $j['status'] ?? '', array( 'running', 'queued' ), true ) ) {
			try {
				Jobs::control( 'pause', $j['id'] );
			} catch ( \Throwable ) {
				// A busy worker must not block deactivation. Its last checkpoint remains on disk.
				wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
			}
		}
	}
);
if ( is_multisite() ) {
	return;
}
add_action(
	'softpro_stagetrace_cleanup',
	static function () {
		try {
			Store::locked( static fn()=>Store::prune() );
		} catch ( \Throwable ) {
			return; // Tomorrow again. An exception here would stop the other events of WP-Cron.
		}
	}
);
add_action(
	'softpro_stagetrace_tick',
	static function () {
		$end = microtime( true ) + 10;
		try {
			do {
				$j    = Jobs::tick();
				$wait = max( 0, ( $j['wait'] ?? 0 ) - time() );
				if ( $wait > 2 ) {
					break;
				}
				sleep( $wait );
			} while ( 'running' === $j['status'] && microtime( true ) < $end );
		} catch ( \Throwable ) {
			if ( in_array( Jobs::current()['status'] ?? '', array( 'queued', 'running' ), true ) ) {
				Jobs::schedule();
			}
		}
	}
);
add_action(
	'admin_init',
	static function () {
		if ( current_user_can( 'manage_options' ) && ! wp_next_scheduled( 'softpro_stagetrace_cleanup' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'softpro_stagetrace_cleanup' );
		}
	}
);
add_action( 'admin_menu', array( Admin\Page::class, 'add' ) );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( Admin\Page::class, 'add_link' ) );
// Last, when the site is loaded as completely as for WP-CLI. Admin\Request checks the nonce.
if ( isset( $_POST['softpro_stagetrace'] ) && ! is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
	add_action( 'wp_loaded', array( Admin\Request::class, 'handle' ), PHP_INT_MAX );
}

if ( defined( 'WP_CLI' ) && \WP_CLI ) {
	// WP-CLI 3 keeps PHP's 128M, and a store with WooCommerce needs nearly all of it just to load.
	if ( 'stagetrace' === current( \WP_CLI::get_runner()->arguments ) ) {
		wp_raise_memory_limit( 'admin' );
	}
	\WP_CLI::add_command( 'stagetrace', Cli\Command::class );
}
