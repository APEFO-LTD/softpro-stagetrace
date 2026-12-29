<?php
/**
 * Removes the plugin's own options.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'softpro_stagetrace_baseline' );
delete_option( 'softpro_stagetrace_map' );
delete_option( 'softpro_stagetrace_run' );
delete_option( 'softpro_stagetrace_accepted' );

wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
wp_clear_scheduled_hook( 'softpro_stagetrace_cleanup' );
foreach ( array_keys( (array) get_option( 'softpro_stagetrace_index', array() ) ) as $softpro_stagetrace_id ) {
	if ( wp_is_uuid( $softpro_stagetrace_id ) ) {
		delete_option( 'softpro_stagetrace_item_' . $softpro_stagetrace_id );
	}
}
foreach ( array( 'job', 'settings', 'scope', 'index', 'audit' ) as $softpro_stagetrace_key ) {
	delete_option( 'softpro_stagetrace_' . $softpro_stagetrace_key );
}
