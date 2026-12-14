<?php
/**
 * Opt-in, cookieless, first-party page view tracker.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front end: enqueues a tiny async script that sends one beacon per page view
 * to this site's own REST API (never to a third party). Server: validates the
 * beacon, drops bots, Do Not Track and Global Privacy Control requests, and
 * stores one row with coarse fields only.
 *
 * Privacy
 *   No cookies, localStorage or fingerprinting scripts. The visitor id is a
 *   16-character HMAC of the truncated IP, user agent and site host under a
 *   salt replaced daily, so it cannot be linked across days. Raw IPs and user
 *   agents are never stored. Query strings are dropped except UTM tags, and
 *   only the referrer's host is kept.
 */
class Tracker {

	public const SALT_OPTION      = 'nitrospark_insights_salt';
	public const SESSION_GAP      = 30 * MINUTE_IN_SECONDS;
	public const RATE_LIMIT       = 60; // hits per visitor per minute.
	public const SCRIPT_HANDLE    = 'nitrospark-insights';
	public const ROUTE            = '/insights/hit';

	public static function register_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'attribute_order_id' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'attribute_order' ), 20, 1 );
	}

	/**
	 * Enqueues the beacon script on public pages when tracking is active.
	 * Logged-in editors are skipped so the site's own team is not counted.
	 */
	public static function enqueue(): void {
		if ( ! Settings::tracking_active() || is_admin() || is_preview() || current_user_can( 'edit_posts' ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			NITROSPARK_PLUGIN_URL . 'assets/insights/ns-insights.js',
			array(),
			NITROSPARK_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'async',
			)
		);

		$config = array(
			'endpoint' => rest_url( NITROSPARK_ROUTE_PREFIX . self::ROUTE ),
			'post'     => is_singular() ? (int) get_queried_object_id() : 0,
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.nsInsights=' . wp_json_encode( $config ) . ';', 'before' );
	}

	public static function register_route(): void {
		register_rest_route(
			NITROSPARK_ROUTE_PREFIX,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'collect' ),
				// Public by design: anonymous visitors send page views, and
				// page caches make nonces unusable. Input is validated in
				// collect() and the response never reveals anything.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Beacon endpoint. Always answers 204 so it reveals nothing.
	 */
	public static function collect( \WP_REST_Request $request ): \WP_REST_Response {
		$done = new \WP_REST_Response( null, 204 );
		$done->header( 'Cache-Control', 'no-store' );

		if ( ! Settings::tracking_active() || self::visitor_opted_out( $request ) ) {
			return $done;
		}

		$body = $request->get_body();
		if ( '' === $body || strlen( $body ) > 4096 ) {
			return $done;
		}

		$ua = substr( (string) $request->get_header( 'user_agent' ), 0, 512 );
		if ( Hit::is_bot( $ua ) || self::is_prefetch( $request ) ) {
			return $done;
		}

		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$hit       = Hit::parse( json_decode( $body, true ), $site_host );
		if ( null === $hit ) {
			return $done;
		}

		$visitor = Hit::visitor_id( self::daily_salt(), self::client_ip(), $ua, $site_host );
		if ( self::rate_limited( $visitor ) ) {
			return $done;
		}

		global $wpdb;
		$table   = Schema::events_table();
		$now_gmt = gmdate( 'Y-m-d H:i:s' );

		// A new session starts when this visitor has been idle for 30 minutes.
		$recent = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE visitor = %s AND ts >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$visitor,
				gmdate( 'Y-m-d H:i:s', time() - self::SESSION_GAP )
			)
		);

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'ts'           => $now_gmt,
				'day'          => wp_date( 'Y-m-d' ),
				'visitor'      => $visitor,
				'is_entry'     => $recent > 0 ? 0 : 1,
				'path'         => $hit['path'],
				'post_id'      => $hit['post_id'],
				'referrer'     => $hit['referrer'],
				'utm_source'   => $hit['utm_source'],
				'utm_medium'   => $hit['utm_medium'],
				'utm_campaign' => $hit['utm_campaign'],
				'device'       => Hit::device( $ua ),
				'country'      => self::country( $request ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return $done;
	}

	/**
	 * Honours Do Not Track and Global Privacy Control headers server-side too.
	 */
	public static function visitor_opted_out( ?\WP_REST_Request $request = null ): bool {
		$dnt = $request ? $request->get_header( 'dnt' ) : ( $_SERVER['HTTP_DNT'] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$gpc = $request ? $request->get_header( 'sec_gpc' ) : ( $_SERVER['HTTP_SEC_GPC'] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return '1' === trim( (string) $dnt ) || '1' === trim( (string) $gpc );
	}

	private static function is_prefetch( \WP_REST_Request $request ): bool {
		$purpose = strtolower( (string) ( $request->get_header( 'sec_purpose' ) ?: $request->get_header( 'purpose' ) ) );
		return str_contains( $purpose, 'prefetch' ) || str_contains( $purpose, 'prerender' );
	}

	/**
	 * The salt for today (UTC). Replaced, not kept, when the day changes.
	 */
	public static function daily_salt(): string {
		$today  = gmdate( 'Y-m-d' );
		$stored = get_option( self::SALT_OPTION );
		if ( is_array( $stored ) && ( $stored['day'] ?? '' ) === $today && ! empty( $stored['salt'] ) ) {
			return (string) $stored['salt'];
		}
		$salt = bin2hex( random_bytes( 32 ) );
		update_option( self::SALT_OPTION, array( 'day' => $today, 'salt' => $salt ), true );
		return $salt;
	}

	private static function client_ip(): string {
		if ( class_exists( '\WC_Geolocation' ) ) {
			return (string) \WC_Geolocation::get_ip_address();
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Two-letter country from a CDN header or WooCommerce's local MaxMind
	 * database when configured. Never calls an external geolocation API.
	 */
	private static function country( \WP_REST_Request $request ): string {
		foreach ( array( 'cf_ipcountry', 'cloudfront_viewer_country', 'x_country_code' ) as $header ) {
			$value = strtoupper( (string) $request->get_header( $header ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $value ) && 'XX' !== $value ) {
				return $value;
			}
		}
		if ( class_exists( '\WC_Geolocation' ) ) {
			$geo  = \WC_Geolocation::geolocate_ip( self::client_ip(), false, false );
			$code = strtoupper( (string) ( $geo['country'] ?? '' ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $code ) ) {
				return $code;
			}
		}
		return '';
	}

	/**
	 * Per-visitor limit of RATE_LIMIT hits per minute. Uses the object cache
	 * when one is installed, transients otherwise.
	 */
	private static function rate_limited( string $visitor ): bool {
		$key = 'nsrl_' . $visitor . '_' . gmdate( 'YmdHi' );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'nitrospark', MINUTE_IN_SECONDS * 2 );
			return (int) wp_cache_incr( $key, 1, 'nitrospark' ) > self::RATE_LIMIT;
		}
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, MINUTE_IN_SECONDS * 2 );
		return $count > self::RATE_LIMIT;
	}

	public static function attribute_order_id( $order_id ): void {
		self::attribute( (int) $order_id );
	}

	public static function attribute_order( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'get_id' ) ) {
			self::attribute( (int) $order->get_id() );
		}
	}

	/**
	 * Links a new order to the landing page, referrer and UTM tags of the
	 * buyer's most recent session today. Uses the same daily visitor id as
	 * page views, computed from the checkout request, so no cookie is needed.
	 * Only coarse page data is stored: no customer details.
	 */
	private static function attribute( int $order_id ): void {
		if ( $order_id <= 0 || ! Settings::tracking_active() || self::visitor_opted_out() ) {
			return;
		}

		$ua        = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 ) : '';
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$visitor   = Hit::visitor_id( self::daily_salt(), self::client_ip(), $ua, $site_host );

		global $wpdb;
		$events = Schema::events_table();
		$entry  = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT path, post_id, referrer, utm_source, utm_medium, utm_campaign FROM {$events} WHERE visitor = %s AND is_entry = 1 AND day = %s ORDER BY ts DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$visitor,
				wp_date( 'Y-m-d' )
			),
			ARRAY_A
		);
		if ( ! $entry ) {
			return;
		}

		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			Schema::attribution_table(),
			array(
				'order_id'        => $order_id,
				'created'         => current_time( 'mysql' ),
				'landing_path'    => $entry['path'],
				'landing_post_id' => (int) $entry['post_id'],
				'referrer'        => $entry['referrer'],
				'utm_source'      => $entry['utm_source'],
				'utm_medium'      => $entry['utm_medium'],
				'utm_campaign'    => $entry['utm_campaign'],
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}
}
