<?php
/**
 * Traffic rollups and aggregates.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

use NitroSpark\Core\Author;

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

	/**
	 * Maximum distinct values kept per dimension per day in the rollup.
	 * Posts have no maximum, so an article that is missing had no views.
	 */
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

	/**
	 * Runs wherever the tables exist, also after counting is turned off, so
	 * old raw page views are still deleted on time.
	 */
	public static function ensure_scheduled(): void {
		if ( Schema::is_installed() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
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
	 * @param bool $with_today Also today, when counting has ended.
	 * @return string[] Days rolled up.
	 */
	public static function rollup_finished_days( bool $with_today = false ): array {
		global $wpdb;
		$events = Schema::events_table();
		$daily  = Schema::daily_table();
		$before = wp_date( 'Y-m-d', time() + ( $with_today ? DAY_IN_SECONDS : 0 ) );

		$days = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT e.day FROM {$events} e LEFT JOIN {$daily} d ON d.day = e.day AND d.dim = 'total' WHERE e.day < %s AND d.day IS NULL ORDER BY e.day", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$before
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
	 * Aggregates one day's raw rows into rollup rows. The total comes last,
	 * because it marks the day as finished once it is stored.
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

		foreach ( self::DIMENSIONS as $dim => $column ) {
			$where   = array( 'landing' => 'AND is_entry = 1', 'post' => 'AND post_id > 0' )[ $dim ] ?? '';
			$results = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT {$column} val, COUNT(*) pv, COUNT(DISTINCT visitor) v, SUM(is_entry) s FROM {$events} WHERE day = %s {$where} GROUP BY {$column} ORDER BY pv DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$day,
					'post' === $dim ? PHP_INT_MAX : self::ROLLUP_LIMIT
				),
				ARRAY_A
			);
			foreach ( $results as $r ) {
				$rows[] = self::row( $day, $dim, (string) $r['val'], $r['pv'], $r['v'], $r['s'] );
			}
		}
		$rows[] = self::row( $day, 'total', '', $total['pv'], $total['v'], $total['s'] );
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
	 * Finished days come from the rollup table; today is computed from raw
	 * rows. Multi-day visitor counts are the sum of daily unique visitors, so
	 * a person who visits on two days counts twice (no cross-day id exists).
	 *
	 * @param int $limit Size of each top list.
	 * @param int $page  Which page of the top lists, from 1.
	 */
	public static function report( string $after, string $before, string $interval, int $limit, int $page = 1 ): array {
		global $wpdb;
		$daily = Schema::daily_table();

		// WP-Cron may be late or switched off, so finish the past days first.
		self::run_daily();

		// Grouped by the database, so memory use does not grow with the range.
		$rows = array_merge(
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT dim, value, SUM(pageviews) pageviews, SUM(visitors) visitors, SUM(sessions) sessions FROM {$daily} WHERE day BETWEEN %s AND %s AND dim <> 'total' GROUP BY dim, value", $after, $before ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			),
			$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT day, dim, value, pageviews, visitors, sessions FROM {$daily} WHERE day BETWEEN %s AND %s AND dim = 'total'", $after, $before ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			)
		);

		$today = wp_date( 'Y-m-d' );
		if ( $after <= $today && $today <= $before ) {
			$rows = array_merge( $rows, self::compute_day( $today ) );
		}

		$zero      = array( 'pageviews' => 0, 'visitors' => 0, 'sessions' => 0 );
		$totals    = $zero;
		$intervals = array();
		$dims      = array();
		foreach ( $rows as $r ) {
			$metrics = array(
				'pageviews' => (int) $r['pageviews'],
				'visitors'  => (int) $r['visitors'],
				'sessions'  => (int) $r['sessions'],
			);
			if ( 'total' === $r['dim'] ) {
				$bucket               = Hit::bucket( $r['day'], $interval );
				$intervals[ $bucket ] = self::add( $intervals[ $bucket ] ?? $zero, $metrics );
				$totals               = self::add( $totals, $metrics );
				continue;
			}
			$dims[ $r['dim'] ][ $r['value'] ] = self::add( $dims[ $r['dim'] ][ $r['value'] ] ?? $zero, $metrics );
		}
		ksort( $intervals );

		$series = array();
		foreach ( $intervals as $start => $m ) {
			$series[] = array( 'start' => $start ) + $m;
		}

		$top = array();
		foreach ( array_keys( self::DIMENSIONS ) as $dim ) {
			$list = array();
			foreach ( $dims[ $dim ] ?? array() as $value => $m ) {
				$list[] = array( 'value' => (string) $value ) + $m;
			}
			// Ties are ordered by value, so pages of the list never overlap.
			$sort = 'landing' === $dim ? 'sessions' : 'pageviews';
			usort( $list, fn( $a, $b ) => array( $b[ $sort ], $a['value'] ) <=> array( $a[ $sort ], $b['value'] ) );
			$top[ $dim ] = array_slice( $list, ( $page - 1 ) * $limit, $limit );
		}
		$top['post'] = array_map( fn( $item ) => array_merge( $item, self::describe_post( (int) $item['value'] ) ), $top['post'] );

		$totals['pageviews_per_session'] = $totals['sessions'] > 0 ? round( $totals['pageviews'] / $totals['sessions'], 2 ) : 0;

		return self::envelope( $totals, $series, $top, $limit, $page, count( $dims['post'] ?? array() ) );
	}

	/**
	 * The same shape with nothing in it, for sites that do not count views.
	 */
	public static function empty_report( int $limit, int $page ): array {
		return self::envelope(
			array( 'pageviews' => 0, 'visitors' => 0, 'sessions' => 0, 'pageviews_per_session' => 0 ),
			array(),
			array_fill_keys( array_keys( self::DIMENSIONS ), array() ),
			$limit,
			$page,
			0
		);
	}

	private static function envelope( array $totals, array $series, array $top, int $limit, int $page, int $posts_total ): array {
		return array(
			'totals'    => $totals,
			'intervals' => $series,
			'top'       => $top,
			// posts_total: how many different posts had views in the range.
			'paging'    => array(
				'page'        => $page,
				'limit'       => $limit,
				'posts_total' => $posts_total,
			),
		);
	}

	private static function add( array $a, array $b ): array {
		foreach ( $b as $k => $v ) {
			$a[ $k ] = ( $a[ $k ] ?? 0 ) + $v;
		}
		return $a;
	}

	/**
	 * What identifies an article: its post id, and its address as url and path.
	 *
	 * @return array{post_id:int,title:string,url:string,path:string,post_type:string,is_nitrospark:bool}
	 */
	public static function describe_post( int $post_id ): array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || 'publish' !== $post->post_status ) {
			return array( 'post_id' => $post_id, 'title' => '', 'url' => '', 'path' => '', 'post_type' => '', 'is_nitrospark' => false );
		}
		$url = (string) get_permalink( $post );
		return array(
			'post_id'       => $post_id,
			'title'         => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
			'url'           => $url,
			// Written like the paths in the page list, so the two can be matched.
			'path'          => (string) Hit::clean_path( (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?: '/' ) ),
			'post_type'     => $post->post_type,
			'is_nitrospark' => Author::is_nitrospark( $post ),
		);
	}
}
