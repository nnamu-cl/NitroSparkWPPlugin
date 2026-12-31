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
 * Creates and upgrades the Insights tables with dbDelta. They are created when
 * a site that counts article views is connected, or when an administrator turns
 * counting on, not on update or activation.
 *
 * Tables
 *   {prefix}nitrospark_events       raw page views, kept for the retention period
 *   {prefix}nitrospark_daily        per-day rollups by dimension, kept until uninstall
 *   {prefix}nitrospark_order_attr   landing page / referrer / UTM for each order (no PII)
 */
class Schema {

	public const DB_VERSION        = '1';
	public const DB_VERSION_OPTION = 'nitrospark_insights_db_version';
	private const RETRY_TRANSIENT  = 'nitrospark_ins_db_retry';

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
	 * Brings the tables up to date on sites that count views. Runs on every
	 * load (one cheap option read), because WordPress does not run the
	 * activation hook when a plugin is updated in place. Sites that do not
	 * count, or are not connected yet, get no tables at all.
	 */
	public static function maybe_upgrade(): void {
		if ( self::is_current() || ! Settings::get()['page_views'] || ! Settings::is_connected() || get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		if ( ! self::install() ) {
			// Do not try again on every page load.
			set_transient( self::RETRY_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS );
		}
	}

	/** Whether the tables exist in the current version. */
	public static function is_current(): bool {
		return get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION;
	}

	/** Whether the tables were ever created on this site. */
	public static function is_installed(): bool {
		return false !== get_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Creates or upgrades the tables, once. Requests can arrive together, so
	 * one of them does the work while the others wait.
	 *
	 * @return bool Whether the tables are in place.
	 */
	public static function install(): bool {
		if ( self::is_current() ) {
			return true;
		}

		return true === self::locked(
			'nitrospark_db_',
			self::DB_VERSION_OPTION,
			static function (): bool {
				if ( self::is_current() ) {
					return true; // Another request finished while this one waited.
				}
				self::create_tables();
				if ( ! self::tables_exist() ) {
					return false;
				}
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
				Traffic::ensure_scheduled();
				return true;
			}
		);
	}

	/**
	 * Runs $work while no other request on this site runs the same kind of
	 * work, with $option read fresh from the database.
	 *
	 * @return mixed The result of $work, or null when another request held the lock too long.
	 */
	public static function locked( string $prefix, string $option, callable $work ) {
		global $wpdb;

		// GET_LOCK is server wide, so the name is unique to this site's tables.
		$lock   = $prefix . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );
		$quiet  = $wpdb->suppress_errors( true );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );
		if ( '0' === (string) $locked ) {
			return null;
		}
		// Null means this database has no GET_LOCK (some clusters): go on without it.

		// What this request read before it waited may be out of date.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $option, 'options' );

		try {
			return $work();
		} finally {
			if ( null !== $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	private static function tables_exist(): bool {
		global $wpdb;
		foreach ( array( self::events_table(), self::daily_table(), self::attribution_table() ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( strtolower( $table ) !== strtolower( (string) $found ) ) {
				return false;
			}
		}
		return true;
	}

	private static function create_tables(): void {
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
	}
}
