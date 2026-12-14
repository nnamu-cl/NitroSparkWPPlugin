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
// them to the administrator who connected the site (or any administrator).
$nitrospark_service_user_id = (int) get_option( 'nitrospark_service_user_id', 0 );
if ( $nitrospark_service_user_id && get_user_meta( $nitrospark_service_user_id, 'nitrospark_service_user', true ) ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';

	$nitrospark_reassign = (int) get_option( 'nitrospark_connected_by', 0 );
	if ( ! $nitrospark_reassign || ! get_user_by( 'id', $nitrospark_reassign ) ) {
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

// NitroSpark Insights: settings, daily salt, tables and the rollup job.
delete_option( 'nitrospark_insights_settings' );
delete_option( 'nitrospark_insights_salt' );
wp_clear_scheduled_hook( 'nitrospark_insights_daily' );
global $wpdb;
foreach ( array( 'nitrospark_events', 'nitrospark_daily', 'nitrospark_order_attr' ) as $nitrospark_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$nitrospark_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
delete_option( 'nitrospark_insights_db_version' );
foreach ( array( 'nitrospark_ins_', 'nsrl_' ) as $nitrospark_prefix ) {
	foreach ( array( '_transient_', '_transient_timeout_' ) as $nitrospark_kind ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $nitrospark_kind . $nitrospark_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
