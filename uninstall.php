<?php
/**
 * Removes the plugin's settings when it is deleted from the Plugins screen.
 * Coupons already given to shoppers, and order notes, are kept so past
 * orders still make sense. Product and category rules are removed.
 *
 * @package OpenHag
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Deletes OpenHag's options, scheduled jobs, product and category rules, and transients.
 */
function openhag_uninstall() {
	global $wpdb;

	delete_option( 'openhag_settings' );
	delete_option( 'openhag_store' );
	delete_option( 'openhag_migrated' );
	wp_clear_scheduled_hook( 'openhag_daily_cleanup' );
	wp_clear_scheduled_hook( 'openhag_refresh_status' );

	$post_keys = array( '_openhag_mode', '_openhag_floor_type', '_openhag_floor_value', '_openhag_style', '_openhag_cost', '_openhag_floor' );
	foreach ( $post_keys as $key ) {
		delete_post_meta_by_key( $key );
	}
	$term_keys = array( 'openhag_mode', 'openhag_floor_type', 'openhag_floor_value', 'openhag_style' );
	foreach ( $term_keys as $key ) {
		$wpdb->delete( $wpdb->termmeta, array( 'meta_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time cleanup on uninstall.
	}
	// The plan status, connection code, one-time cart links, notices and rate-limit counters.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_openhag\\_%' OR option_name LIKE '\\_transient\\_timeout\\_openhag\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time cleanup on uninstall.
}

openhag_uninstall();
