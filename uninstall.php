<?php
/**
 * Deleting the plugin removes everything it stored: its options, its cached status, the per-user
 * connection data, pending background tasks, and the Varly fields it saved with WooCommerce orders.
 * The orders themselves stay as they are. Varly stops the order API key.
 *
 * @package Varly
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-varly-settings.php';
require_once __DIR__ . '/includes/class-varly-connect.php';

/**
 * Removes the plugin's data from the current site.
 *
 * @return void
 */
function varly_uninstall_site() {
	global $wpdb;

	// The order API key: nothing on this site knows it any more, so Varly stops it (never from a copy
	// of the site, whose original still uses it; see Varly_Connect::revoke_remote()).
	Varly_Connect::revoke_remote();

	delete_option( 'varly_settings' );
	delete_option( 'varly_state' );
	delete_option( 'varly_prehide' );
	delete_transient( 'varly_status' );
	delete_transient( 'varly_keep_checked' );

	// Pending background sends of orders and of the daily order list.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'varly' );
	}
	wp_unschedule_hook( 'varly_send_order' );
	wp_unschedule_hook( 'varly_send_order_list' );
	wp_unschedule_hook( 'varly_order_list_daily' );
	wp_unschedule_hook( 'varly_void_order' );
	wp_unschedule_hook( 'varly_refresh_consent' );
	wp_unschedule_hook( 'varly_refresh_prehide' );

	// Visit IDs and "sent" marks on orders: stored as post meta, or in WooCommerce's own order
	// tables (HPOS). Both, because WooCommerce can keep the two in sync.
	$keys = array( '_varly_vid', '_varly_sid', '_varly_anon', '_varly_order', '_varly_sent', '_varly_site' );
	foreach ( $keys as $key ) {
		delete_post_meta_by_key( $key );
	}
	$table = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall; checks whether WooCommerce's order table exists.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
		foreach ( $keys as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall; WooCommerce has no API to delete a meta key from all orders.
			$wpdb->delete( $table, array( 'meta_key' => $key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time cleanup.
		}
	}
}

// Per-user data (a connection in progress, a message waiting to be shown). User meta is shared by
// all sites of a network, so once.
delete_metadata( 'user', 0, 'varly_connect', '', true );
delete_metadata( 'user', 0, 'varly_notice', '', true );

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $varly_blog_id ) {
		switch_to_blog( (int) $varly_blog_id );
		varly_uninstall_site();
		restore_current_blog();
	}
} else {
	varly_uninstall_site();
}
