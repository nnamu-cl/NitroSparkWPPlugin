<?php
/**
 * Cookieless, first-party page view counter, and the entrance for visitor events.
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
 * While Settings::raw_events_active(), pages get ns-events.js instead and what it
 * sends goes to Recorder. The rest of this comment is about the counter.
 *
 * Privacy
 *   No cookies or localStorage. The visitor id is a 16-character HMAC of the
 *   truncated IP, user agent and site host under a salt replaced daily, so it
 *   cannot be linked across days. Raw IPs and user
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
		add_action( 'woocommerce_checkout_order_processed', array( Recorder::class, 'order_placed_id' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( Recorder::class, 'order_placed' ), 20, 1 );
		add_action( 'woocommerce_add_to_cart', array( Recorder::class, 'added_to_cart' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'attribute_order' ), 20, 1 );
	}

	/**
	 * Enqueues the beacon script on public pages when counting is on.
	 * Logged-in editors are skipped so the site's own team is not counted.
	 *
	 * The page only carries the post id and the endpoint, nothing about the
	 * visitor, so it works the same when a page cache serves it to everyone.
	 */
	public static function enqueue(): void {
		if ( ! Settings::page_views_active() || is_admin() || is_preview() || current_user_can( 'edit_posts' ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			NITROSPARK_PLUGIN_URL . ( Settings::raw_events_active() ? 'assets/insights/ns-events.js' : 'assets/insights/ns-insights.js' ),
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

		if ( ! Settings::page_views_active() || self::visitor_opted_out( $request ) || self::is_site_editor() ) {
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

		$payload = json_decode( $body, true );
		if ( Settings::raw_events_active() ) {
			Recorder::record( $payload, $ua, self::client_ip(), self::country( $request ) );
			Sender::send_if_late();
			return $done;
		}

		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$hit       = Hit::parse( $payload, $site_host );
		if ( null === $hit ) {
			return $done;
		}

		// The id comes from the page, so only keep it when it is a public post.
		if ( $hit['post_id'] > 0 && 'publish' !== get_post_status( $hit['post_id'] ) ) {
			$hit['post_id'] = 0;
		}

		$visitor = Hit::visitor_id( self::daily_salt(), self::client_ip(), $ua, $site_host );

		global $wpdb;
		$table   = Schema::events_table();
		$now     = time();
		$now_gmt = gmdate( 'Y-m-d H:i:s', $now );

		// A new session starts when this visitor has been idle for 30 minutes.
		// The same rows give the per-minute limit.
		$seen = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) recent, SUM(ts > %s) last_minute FROM {$table} WHERE visitor = %s AND ts >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', $now - MINUTE_IN_SECONDS ),
				$visitor,
				gmdate( 'Y-m-d H:i:s', $now - self::SESSION_GAP )
			),
			ARRAY_A
		);
		if ( (int) ( $seen['last_minute'] ?? 0 ) >= self::RATE_LIMIT ) {
			return $done;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'ts'           => $now_gmt,
				'day'          => wp_date( 'Y-m-d' ),
				'visitor'      => $visitor,
				'is_entry'     => (int) ( $seen['recent'] ?? 0 ) > 0 ? 0 : 1,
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

	/**
	 * Whether the beacon comes from a browser signed in as someone who edits
	 * this site. Such pages carry no script, but a page cache may still serve
	 * them one. Beacons have no nonce, so WordPress treats them as signed out
	 * and the existing sign-in cookie is checked here instead.
	 */
	private static function is_site_editor(): bool {
		$user_id = wp_validate_auth_cookie( '', 'logged_in' );
		return $user_id && user_can( $user_id, 'edit_posts' );
	}

	/**
	 * The visitor's address, used as input for the daily visitor id and
	 * shortened in visitor events. Never stored in full. Behind a CDN or proxy
	 * the forwarded address is used, or every visitor would look like the same
	 * one. It can be faked, which would only change that visitor's own id.
	 */
	public static function client_ip(): string {
		foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $name ) {
			$value = isset( $_SERVER[ $name ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) ) : '';
			$ip    = trim( explode( ',', $value )[0] );
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
		return '';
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

	public static function attribute_order_id( $order_id ): void {
		self::attribute( (int) $order_id );
	}

	public static function attribute_order( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'get_id' ) ) {
			self::attribute( (int) $order->get_id() );
		}
	}

	/**
	 * Only when the owner chose it (see Settings::order_attribution_active()).
	 *
	 * Links a new order to the landing page, referrer and UTM tags of the
	 * buyer's most recent session today. Uses the same daily visitor id as
	 * page views, computed from the checkout request, so no cookie is needed.
	 * Only coarse page data is stored: no customer details.
	 */
	private static function attribute( int $order_id ): void {
		if ( $order_id <= 0 || Settings::raw_events_active() || ! Settings::order_attribution_active() || self::visitor_opted_out() ) {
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
