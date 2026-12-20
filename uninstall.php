<?php
/**
 * Removes the plugin's data when it's deleted from the Plugins screen.
 *
 * @package Blotato
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'blotato_as_api_key' );
delete_option( 'blotato_as_settings' );
delete_option( 'blotato_as_destinations' );
delete_option( 'blotato_as_account' );
delete_option( 'blotato_as_woo' );
delete_option( 'blotato_as_woo_queue' );
delete_option( 'blotato_as_woo_queue_next' );
delete_option( 'blotato_as_woo_recent' );

foreach ( array( '_blotato_as_share', '_blotato_as_destinations', '_blotato_as_message', '_blotato_as_shared', '_blotato_as_media', '_blotato_as_pending', '_blotato_as_log', '_blotato_as_woo_milestone' ) as $blotato_as_meta_key ) {
	delete_post_meta_by_key( $blotato_as_meta_key );
}

foreach ( array( 'sale', 'back_in_stock', 'low_stock', 'review', 'coupon', 'milestone' ) as $blotato_as_event ) {
	foreach ( array( 'pending', 'shared', 'change' ) as $blotato_as_kind ) {
		delete_post_meta_by_key( '_blotato_as_woo_' . $blotato_as_kind . '_' . $blotato_as_event );
	}
}
delete_metadata( 'comment', 0, '_blotato_as_shared', '', true );
delete_metadata( 'user', 0, 'blotato_as_recent_sources', '', true );
delete_metadata( 'user', 0, 'blotato_as_recent_visuals', '', true );

wp_unschedule_hook( 'blotato_as_share_post' );
wp_unschedule_hook( 'blotato_as_retry' );
wp_unschedule_hook( 'blotato_as_check_status' );
wp_unschedule_hook( 'blotato_as_woo_share' );
wp_unschedule_hook( 'blotato_as_woo_queue' );
