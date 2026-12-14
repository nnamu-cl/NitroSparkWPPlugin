<?php
/**
 * Traffic rollups and aggregates.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

use NitroSpark\Core\ServiceUser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rolls raw page views up into per-day rows, prunes raw rows past the
 * retention period, and answers aggregate queries for a date range.
 *
 * Days are site-local dates (the WordPress timezone setting).
 */
class Traffic {

	public const CRON_HOOK = 'nitrospark_insights_daily';

	/** Maximum distinct values kept per dimension per day in the rollup. */
	private const ROLLUP_LIMIT = 500;

	/**
	 * Dimension name => raw column. "landing" counts session entries only.
	 */
	private const DIMENSIONS = array(
		'page'         => 'path',
		'post'         => 'post_id',
		'referrer'     => 'referrer',
		'utm_source'   => 'utm_source',
		'utm_medium'   => 'utm_medium',
		'utm_campaign' => 'utm_campaign',
		'device'       => 'device',
		'country'      => 'country',
		'landing'      => 'path',
	);

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run_daily' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			// Shortly after midnight UTC; the job rolls up every finished site-local day.
			wp_schedule_event( strtotime( 'tomorrow 00:15 UTC' ), 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Cron job: roll up finished days, then prune raw rows past retention.
	 *
	 * @return array{rolled_up:string[],pruned:int}
	 */
	public static function run_daily(): array {
		$rolled = self::rollup_finished_days();
		$pruned = self::prune( Settings::get()['retention_days'] );
		return array(
			'rolled_up' => $rolled,
			'pruned'    => $pruned,
		);
	}

	/**
	 * Rolls up every day before today that has raw rows and no rollup yet.
	 *
	 * @return string[] Days rolled up.
	 */
	public static function rollup_finished_days(): array {
		global $wpdb;
		$events = Schema::events_table();
		$daily  = Schema::daily_table();
		$today  = wp_date( 'Y-m-d' );

		$days = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT e.day FROM {$events} e LEFT JOIN {$daily} d ON d.day = e.day AND d.dim = 'total' WHERE e.day < %s AND d.day IS NULL ORDER BY e.day", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$today
			)
		);

		foreach ( $days as $day ) {
			foreach ( self::compute_day( $day ) as $row ) {
				$wpdb->replace( $daily, $row, array( '%s', '%s', '%s', '%d', '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		return array_map( 'strval', $days );
	}

	/**
	 * Deletes raw rows older than the retention period. Rollups are kept.
	 */
	public static function prune( int $retention_days ): int {
		global $wpdb;
		$events = Schema::events_table();
		$cutoff = wp_date( 'Y-m-d', time() - $retention_days * DAY_IN_SECONDS );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE day < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Aggregates one day's raw rows into rollup rows.
	 *
	 * @return array<int,array{day:string,dim:string,value:string,pageviews:int,visitors:int,sessions:int}>
	 */
	public static function compute_day( string $day ): array {
		global $wpdb;
		$events = Schema::events_table();
		$rows   = array();

		$total = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) pv, COUNT(DISTINCT visitor) v, SUM(is_entry) s FROM {$events} WHERE day = %s", $day ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( ! $total || 0 === (int) $total['pv'] ) {
			return array();
		}
		$rows[] = self::row( $day, 'total', '', $total['pv'], $total['v'], $total['s'] );

		foreach ( self::DIMENSIONS as $dim => $column ) {
			$where   = 'landing' === $dim ? 'AND is_entry = 1' : '';
			$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT {$column} val, COUNT(*) pv, COUNT(DISTINCT visitor) v, SUM(is_entry) s FROM {$events} WHERE day = %s {$where} GROUP BY {$column} ORDER BY pv DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$day,
					self::ROLLUP_LIMIT
				),
				ARRAY_A
			);
			foreach ( $results as $r ) {
				if ( 'post' === $dim && 0 === (int) $r['val'] ) {
					continue;
				}
				$rows[] = self::row( $day, $dim, (string) $r['val'], $r['pv'], $r['v'], $r['s'] );
			}
		}
		return $rows;
	}

	private static function row( string $day, string $dim, string $value, $pv, $v, $s ): array {
		return array(
			'day'       => $day,
			'dim'       => $dim,
			'value'     => $value,
			'pageviews' => (int) $pv,
			'visitors'  => (int) $v,
			'sessions'  => (int) $s,
		);
	}

	/**
	 * Aggregates for a site-local date range (inclusive).
	 *
	 * Rolled-up days come from the rollup table; days not rolled up yet
	 * (today, or before the first cron run) are computed from raw rows.
	 * Multi-day visitor counts are the sum of daily unique visitors, so a
	 * person who visits on two days counts twice (no cross-day id exists).
	 */
	public static function report( string $after, string $before, string $interval, int $limit ): array {
		global $wpdb;
		$daily = Schema::daily_table();

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT day, dim, value, pageviews, visitors, sessions FROM {$daily} WHERE day BETWEEN %s AND %s", $after, $before ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$rolled = array();
		foreach ( $rows as $r ) {
			if ( 'total' === $r['dim'] ) {
				$rolled[ $r['day'] ] = true;
			}
		}

		$events   = Schema::events_table();
		$raw_days = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT DISTINCT day FROM {$events} WHERE day BETWEEN %s AND %s", $after, $before ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		foreach ( $raw_days as $day ) {
			if ( empty( $rolled[ $day ] ) ) {
				$rows = array_merge( $rows, self::compute_day( (string) $day ) );
			}
		}

		$totals    = array( 'pageviews' => 0, 'visitors' => 0, 'sessions' => 0 );
		$intervals = array();
		$dims      = array();
		foreach ( $rows as $r ) {
			$metrics = array(
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
				'sessions'  => (int) $r['sessions'],
			);
			if ( 'total' === $r['dim'] ) {
				$bucket = Hit::bucket( $r['day'], $interval );
				$intervals[ $bucket ] = self::add( $intervals[ $bucket ] ?? array( 'pageviews' => 0, 'visitors' => 0, 'sessions' => 0 ), $metrics );
				$totals               = self::add( $totals, $metrics );
				continue;
			}
			$dims[ $r['dim'] ][ $r['value'] ] = self::add( $dims[ $r['dim'] ][ $r['value'] ] ?? array( 'pageviews' => 0, 'visitors' => 0, 'sessions' => 0 ), $metrics );
		}
		ksort( $intervals );

		$series = array();
		foreach ( $intervals as $start => $m ) {
			$series[] = array( 'start' => $start ) + $m;
		}

		$top = array();
		foreach ( array_keys( self::DIMENSIONS ) as $dim ) {
			$values = $dims[ $dim ] ?? array();
			$sort   = 'landing' === $dim ? 'sessions' : 'pageviews';
			uasort( $values, fn( $a, $b ) => $b[ $sort ] <=> $a[ $sort ] );
			$list = array();
			foreach ( array_slice( $values, 0, $limit, true ) as $value => $m ) {
				$list[] = array( 'value' => (string) $value ) + $m;
			}
			$top[ $dim ] = $list;
		}
		$top['post'] = self::describe_posts( $top['post'] );

		$totals['pageviews_per_session'] = $totals['sessions'] > 0 ? round( $totals['pageviews'] / $totals['sessions'], 2 ) : 0;

		return array(
			'totals'    => $totals,
			'intervals' => $series,
			'top'       => $top,
		);
	}

	private static function add( array $a, array $b ): array {
		foreach ( $b as $k => $v ) {
			$a[ $k ] = ( $a[ $k ] ?? 0 ) + $v;
		}
		return $a;
	}

	/**
	 * Adds title, URL and whether NitroSpark published it, for post rows.
	 */
	public static function describe_posts( array $list ): array {
		foreach ( $list as &$item ) {
			$item = array_merge( $item, self::describe_post( (int) $item['value'] ) );
		}
		return $list;
	}

	/**
	 * @return array{post_id:int,title:string,url:string,post_type:string,is_nitrospark:bool}
	 */
	public static function describe_post( int $post_id ): array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return array( 'post_id' => $post_id, 'title' => '', 'url' => '', 'post_type' => '', 'is_nitrospark' => false );
		}
		$service_user = (int) get_option( ServiceUser::OPTION, 0 );
		return array(
			'post_id'       => $post_id,
			'title'         => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
			'url'           => (string) get_permalink( $post ),
			'post_type'     => $post->post_type,
			'is_nitrospark' => $service_user > 0 && (int) $post->post_author === $service_user,
		);
	}
}
