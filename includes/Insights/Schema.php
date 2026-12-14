<?php
/**
 * Database tables for NitroSpark Insights.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the Insights tables with dbDelta.
 *
 * Tables
 *   {prefix}nitrospark_events       raw page views, kept for the retention period
 *   {prefix}nitrospark_daily        per-day rollups by dimension, kept until uninstall
 *   {prefix}nitrospark_order_attr   landing page / referrer / UTM for each order (no PII)
 */
class Schema {

	public const DB_VERSION        = '1';
	public const DB_VERSION_OPTION = 'nitrospark_insights_db_version';

	public static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nitrospark_events';
	}

	public static function daily_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nitrospark_daily';
	}

	public static function attribution_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nitrospark_order_attr';
	}

	/**
	 * Runs dbDelta when the stored schema version is behind. Called on
	 * activation and on every load (cheap option read), because WordPress
	 * does not run the activation hook when a plugin is updated in place.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ) {
			return;
		}
		self::install();
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$events  = self::events_table();
		$daily   = self::daily_table();
		$attr    = self::attribution_table();

		// dbDelta is strict about formatting: two spaces after PRIMARY KEY,
		// one field per line, KEY not INDEX.
		dbDelta(
			"CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ts datetime NOT NULL,
  day date NOT NULL,
  visitor char(16) NOT NULL,
  is_entry tinyint(1) NOT NULL DEFAULT 0,
  path varchar(255) NOT NULL DEFAULT '',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  referrer varchar(191) NOT NULL DEFAULT '',
  utm_source varchar(100) NOT NULL DEFAULT '',
  utm_medium varchar(100) NOT NULL DEFAULT '',
  utm_campaign varchar(100) NOT NULL DEFAULT '',
  device varchar(10) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY day (day),
  KEY visitor_ts (visitor,ts)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$daily} (
  day date NOT NULL,
  dim varchar(20) NOT NULL,
  value varchar(255) NOT NULL DEFAULT '',
  pageviews int(10) unsigned NOT NULL DEFAULT 0,
  visitors int(10) unsigned NOT NULL DEFAULT 0,
  sessions int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,dim,value(150)),
  KEY dim_day (dim,day)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$attr} (
  order_id bigint(20) unsigned NOT NULL,
  created datetime NOT NULL,
  landing_path varchar(255) NOT NULL DEFAULT '',
  landing_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  referrer varchar(191) NOT NULL DEFAULT '',
  utm_source varchar(100) NOT NULL DEFAULT '',
  utm_medium varchar(100) NOT NULL DEFAULT '',
  utm_campaign varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY  (order_id),
  KEY created (created)
) {$charset};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Drops every Insights table. Used by uninstall.php only.
	 */
	public static function drop(): void {
		global $wpdb;
		foreach ( array( self::events_table(), self::daily_table(), self::attribution_table() ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		delete_option( self::DB_VERSION_OPTION );
	}
}
