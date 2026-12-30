<?php
/**
 * Plugin Name: SoftPro Stagetrace test site
 * Description: Gives the disposable test site a post type, redirects and switches for planted faults.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

// The checks read only this constant and the files under it. Without the folder the site has no WP Rocket.
if ( is_dir( WP_CONTENT_DIR . '/cache/wp-rocket' ) ) {
	define( 'WP_ROCKET_CACHE_PATH', WP_CONTENT_DIR . '/cache/wp-rocket/' );
}

add_action(
	'init',
	static function (): void {
		if ( get_option( 'fixture_reviews_removed' ) ) {
			return;
		}
		register_post_type(
			'review',
			array(
				'label'       => 'Reviews',
				'public'      => true,
				'has_archive' => 'reviews',
				'rewrite'     => array( 'slug' => get_option( 'fixture_reviews_slug', 'reviews' ) ),
			)
		);
		register_taxonomy(
			'brand',
			'review',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'brand' ),
			)
		);
	}
);

// Styles inside the page, as performance plugins write them.
add_action(
	'wp_head',
	static function (): void {
		echo '<style>', str_repeat( '.a{color:red}', (int) get_option( 'fixture_styles', 0 ) ), '</style>';
	},
	0
);

add_action(
	'template_redirect',
	static function (): void {
		$path      = (string) strtok( (string) $_SERVER['REQUEST_URI'], '?' );
		$redirects = get_option( 'fixture_redirects', array() );
		if ( isset( $redirects[ $path ] ) ) {
			[ $status, $target ] = $redirects[ $path ];
			if ( '' === $target ) {
				wp_die( 'Closed', 'Closed', array( 'response' => (int) $status ) );
			}
			wp_redirect( home_url( $target ), $status );
			exit;
		}
		if ( is_404() && get_option( 'fixture_hide_404' ) ) {
			wp_redirect( home_url( '/' ), 301 );
			exit;
		}
	},
	0
);

add_action(
	'parse_request',
	static function (): void {
		if ( get_option( 'fixture_prints' ) ) {
			echo 'Warning: something is deprecated';
		}
		if ( get_option( 'fixture_exits' ) ) {
			exit;
		}
	}
);

// A membership plugin hides content from visitors, and only outside wp-admin.
if ( ! is_admin() && get_option( 'fixture_members_only' ) ) {
	add_action(
		'pre_get_posts',
		static function ( WP_Query $query ): void {
			if ( 'review' === $query->get( 'post_type' ) && ! is_user_logged_in() ) {
				$query->set( 'post__in', array( 0 ) );
			}
		}
	);
}

// A large store takes nearly all of PHP's default 128M just to load, before WP-CLI reads the options of a command.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_hook(
		'after_wp_load',
		static function (): void {
			if ( get_option( 'fixture_fills_memory' ) && 'stagetrace' === ( WP_CLI::get_runner()->arguments[0] ?? '' ) ) {
				// PHP takes memory in pieces of 2 MB: one block up to the last piece, then most of that piece, too.
				$last    = 128 * MB_IN_BYTES - memory_get_usage( true ) - 2 * MB_IN_BYTES;
				$ballast   = array( str_repeat( 'x', $last - 8 * KB_IN_BYTES ) );
				$before  = memory_get_usage( true );
				while ( memory_get_usage( true ) === $before ) {
					$ballast[] = str_repeat( 'x', 4000 );
				}
				for ( $i = 0; $i < 400; $i++ ) {
					$ballast[] = str_repeat( 'x', 4000 );
				}
				$GLOBALS['fixture_ballast'] = $ballast;
			}
		}
	);
}
