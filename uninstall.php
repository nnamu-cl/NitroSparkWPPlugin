<?php
/**
 * NitroSpark uninstall cleanup.
 *
 * Removes all options the plugin stored when the plugin is deleted.
 *
 * @package NitroSpark
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove the NitroSpark publisher account, keeping its posts by handing
// them to the administrator who connected the site (or any administrator, when
// that user is gone or may no longer write posts). Articles that already show
// another user stay with that user.
$nitrospark_service_user_id = (int) get_option( 'nitrospark_service_user_id', 0 );
if ( $nitrospark_service_user_id && get_user_meta( $nitrospark_service_user_id, 'nitrospark_service_user', true ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';

	$nitrospark_reassign = (int) get_option( 'nitrospark_connected_by', 0 );
	if ( ! $nitrospark_reassign || ! user_can( $nitrospark_reassign, 'edit_posts' ) ) {
		$nitrospark_admins   = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		$nitrospark_reassign = $nitrospark_admins ? (int) $nitrospark_admins[0] : 0;
	}

	if ( $nitrospark_reassign ) {
		wp_delete_user( $nitrospark_service_user_id, $nitrospark_reassign );
	}
}
remove_role( 'nitrospark_publisher' );

delete_option( 'nitrospark_auth_key' );
delete_option( 'nitrospark_auth_user_id' );
delete_option( 'nitrospark_connected_by' );
delete_option( 'nitrospark_service_user_id' );
delete_option( 'nitrospark_debug_log' );

// The author choice and the mark on NitroSpark's articles, then
// NitroSpark Insights: choices, daily salt, tables, short-lived cached values and the daily job.
delete_metadata( 'user', 0, 'nitrospark_notice_seen', '', true );

$nitrospark_remove_site_data = static function (): void {
	global $wpdb;
	delete_option( 'nitrospark_author' );
	delete_post_meta_by_key( '_nitrospark' );
	delete_option( 'nitrospark_insights_settings' );
	delete_option( 'nitrospark_insights_checked' );
	delete_option( 'nitrospark_insights_salt' );
	delete_option( 'nitrospark_data_features' );
	delete_option( 'nitrospark_events_dropped' );
	delete_option( 'nitrospark_sending' );
	delete_option( 'nitrospark_insights_db_version' );
	wp_clear_scheduled_hook( 'nitrospark_insights_daily' );
	wp_clear_scheduled_hook( 'nitrospark_send_events' );
	wp_clear_scheduled_hook( 'nitrospark_send_again' );
	foreach ( array( 'nitrospark_events', 'nitrospark_daily', 'nitrospark_order_attr', 'nitrospark_queue', 'nitrospark_visits' ) as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( array( '_transient_', '_transient_timeout_' ) as $kind ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $kind . 'nitrospark_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
};
if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $nitrospark_site_id ) {
		switch_to_blog( $nitrospark_site_id );
		$nitrospark_remove_site_data();
		restore_current_blog();
	}
} else {
	$nitrospark_remove_site_data();
}
