<?php
/**
 * Visitor events waiting to be sent to NitroSpark.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sender sends the events at least every 12 hours. NitroSpark stores them and
 * names the ones it has. Only those are deleted, so nothing is lost when a
 * transfer stops halfway.
 */
class Queue {

	/**
	 * Safety limits for when sending fails for a long time. A page view
	 * is two to three rows, so this is at least 33,000 page views. Above either
	 * limit the oldest rows are deleted and counted in DROPPED_OPTION.
	 */
	public const MAX_ROWS  = 100000;
	public const MAX_BYTES = 30 * 1024 * 1024;

	/** Above these, events are sent without waiting for the site's usual time. */
	private const EARLY_ROWS  = 20000;
	private const EARLY_BYTES = 6 * 1024 * 1024;

	public const DROPPED_OPTION = 'nitrospark_events_dropped';

	/** The limits are checked on one in this many new rows. */
	private const CHECK_EVERY = 200;

	/** Old daily totals moved into the queue per request. */
	private const TOTALS_PER_REQUEST = 500;

	/** @param array<string,mixed> $event An event with the same $id as a stored one replaces it. */
	public static function add( string $id, array $event ): void {
		self::insert( $id, $event );
		if ( 1 === wp_rand( 1, self::CHECK_EVERY ) ) {
			self::check_size();
		}
	}

	private static function check_size(): void {
		self::enforce_limits( self::MAX_ROWS, self::MAX_BYTES );
		$size = self::size();
		if ( $size['rows'] > self::EARLY_ROWS || $size['bytes'] > self::EARLY_BYTES ) {
			Sender::send_soon();
		}
	}

	/** @return array{rows:int,bytes:int} */
	private static function size(): array {
		global $wpdb;
		$table = Schema::queue_table();
		$size  = $wpdb->get_row( "SELECT COUNT(*) n, COALESCE(SUM(LENGTH(body)), 0) bytes FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'rows'  => (int) ( $size['n'] ?? 0 ),
			'bytes' => (int) ( $size['bytes'] ?? 0 ),
		);
	}

	private static function insert( string $id, array $event ): bool {
		global $wpdb;
		$body = wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// Replacing gives the row a new seq, so the answer about an older copy cannot delete it.
		return false !== $wpdb->replace( Schema::queue_table(), array( 'event_id' => $id, 'body' => $body ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The oldest events.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function oldest( int $limit ): array {
		global $wpdb;
		self::add_old_totals();

		$table = Schema::queue_table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT seq, event_id, body FROM {$table} ORDER BY seq LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$events = array();
		foreach ( $rows as $row ) {
			$events[] = array(
				'seq' => (int) $row['seq'],
				'id'  => $row['event_id'],
			) + (array) json_decode( $row['body'], true );
		}
		return $events;
	}

	public static function count(): int {
		global $wpdb;
		$table = Schema::queue_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Deletes the rows NitroSpark has stored. Both seq and id must match.
	 *
	 * @param array<int,array{0:int,1:string}> $pairs
	 */
	public static function delete( array $pairs ): int {
		global $wpdb;
		if ( ! $pairs ) {
			return 0;
		}
		$table  = Schema::queue_table();
		$marks  = implode( ',', array_fill( 0, count( $pairs ), '(%d,%s)' ) );
		$values = array_merge( ...$pairs );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE (seq, event_id) IN ({$marks})", $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}

	/** Deletes everything that was not handed over, and who is on the site right now. */
	public static function clear(): void {
		global $wpdb;
		foreach ( array( Schema::queue_table(), Schema::visits_table() ) as $table ) {
			$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/** Deletes the oldest rows above the limits and notes how many that were. */
	public static function enforce_limits( int $max_rows, int $max_bytes ): int {
		global $wpdb;
		$table = Schema::queue_table();
		$size  = self::size();
		$rows  = $size['rows'];
		$bytes = $size['bytes'];

		$excess = max( 0, $rows - $max_rows );
		if ( $bytes > $max_bytes ) {
			$excess = max( $excess, (int) ceil( $rows * ( 1 - $max_bytes / $bytes ) ) );
		}
		if ( 0 === $excess ) {
			return 0;
		}

		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} ORDER BY seq LIMIT %d", $excess ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		Schema::locked(
			'nitrospark_drop_',
			self::DROPPED_OPTION,
			static fn(): bool => update_option(
				self::DROPPED_OPTION,
				array(
					'total'   => self::dropped()['total'] + $deleted,
					'last_at' => time(),
				),
				false
			)
		);
		return $deleted;
	}

	/** @return array{total:int,last_at:?int} */
	public static function dropped(): array {
		$stored = get_option( self::DROPPED_OPTION );
		return array(
			'total'   => (int) ( $stored['total'] ?? 0 ),
			'last_at' => isset( $stored['last_at'] ) ? (int) $stored['last_at'] : null,
		);
	}

	/**
	 * Queues the totals this site counted before it recorded events, a few per
	 * request, and deletes them here. Each one always gets the same id, so a
	 * request that stops halfway cannot make it count twice.
	 */
	private static function add_old_totals(): void {
		global $wpdb;
		$events = Schema::events_table();
		$daily  = Schema::daily_table();
		if ( null === $wpdb->get_var( "SELECT 1 FROM {$daily} LIMIT 1" ) && null === $wpdb->get_var( "SELECT 1 FROM {$events} LIMIT 1" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return;
		}
		Schema::locked(
			'nitrospark_mv_',
			self::DROPPED_OPTION,
			static function () use ( $wpdb, $events, $daily ): bool {
				Traffic::rollup_finished_days( true );
				// Only days that are in the totals, so a failed rollup loses nothing.
				$wpdb->query( "DELETE e FROM {$events} e JOIN {$daily} d ON d.day = e.day AND d.dim = 'total'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$daily} ORDER BY day, dim, value LIMIT %d", self::TOTALS_PER_REQUEST ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $rows as $row ) {
					$key   = array_intersect_key( $row, array_flip( array( 'day', 'dim', 'value' ) ) );
					$id    = substr( md5( implode( '|', $key ) ), 0, 16 );
					$event = array(
						'type' => 'daily_total',
						'at'   => strtotime( $row['day'] . ' UTC' ) * 1000,
						'data' => $key + array_map( 'intval', array_intersect_key( $row, array_flip( array( 'pageviews', 'visitors', 'sessions' ) ) ) ),
					);
					if ( self::insert( $id, $event ) ) {
						$wpdb->delete( $daily, $key ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					}
				}
				return true;
			}
		);
	}
}
