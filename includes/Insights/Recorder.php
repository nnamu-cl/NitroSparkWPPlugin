<?php
/**
 * Records visitor events.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns page views, clicks and shop actions into events for the queue. Runs
 * only while Settings::raw_events_active(); Tracker does the checks that apply
 * to every beacon (bots, Do Not Track, editors) before it calls this class.
 *
 * Privacy
 *   Nothing is stored in the visitor's browser. To recognise the next page of a
 *   visit, the site keeps a hash of the shortened IP address, browser and site
 *   under a secret that is replaced daily. It is matched with the last 30
 *   minutes only, then deleted, and never leaves the site. Events carry a random
 *   visit id instead, so two visits of one person cannot be linked. IP addresses
 *   are shortened before they are stored.
 */
class Recorder {

	/** @param mixed $payload Decoded JSON body of a beacon. */
	public static function record( $payload, string $user_agent, string $ip, string $country ): void {
		if ( is_array( $payload ) && 'object' === ( $payload['t'] ?? '' ) ) {
			self::visit( $user_agent, $ip, false, true );
			return;
		}

		$event = Event::parse( $payload, self::site_host(), $user_agent, self::private_path_parts() );
		if ( null === $event ) {
			return;
		}
		$is_view = 'page_view' === $event['type'];
		$visit   = self::visit( $user_agent, $ip, $is_view );
		if ( null === $visit ) {
			return;
		}

		if ( $is_view ) {
			$event = self::with_post( $event ) + Event::without_empty(
				array(
					'ip'      => Hit::truncate_ip( $ip ),
					'country' => $country,
				)
			);
		}
		// A page reports again when it is hidden a second time. Same id, so the later report wins.
		$id = 'page_leave' === $event['type'] ? substr( hash( 'sha256', 'leave' . $event['page'] ), 0, 16 ) : self::random_id();
		self::store( $id, $event, $visit );
	}

	/** woocommerce_add_to_cart */
	public static function added_to_cart( $cart_item_key, $product_id, $quantity ): void {
		self::record_shop(
			'add_to_cart',
			self::random_id(),
			array(
				'product_id' => (int) $product_id,
				'quantity'   => (float) $quantity,
			)
		);
	}

	public static function order_placed_id( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( $order ) {
			self::order_placed( $order );
		}
	}

	/** Total, currency and products of a new order. Nothing about the customer. */
	public static function order_placed( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$products = array();
		foreach ( $order->get_items() as $item ) {
			$products[] = array(
				'id'       => (int) $item->get_product_id(),
				'quantity' => (float) $item->get_quantity(),
			);
		}
		self::record_shop(
			'order',
			// WooCommerce can report one order twice. The site's own secret keeps the order number out of the id.
			substr( hash_hmac( 'sha256', 'order' . $order->get_id(), wp_salt( 'nonce' ) ), 0, 16 ),
			array(
				'total'    => (string) $order->get_total(),
				'currency' => $order->get_currency(),
				'products' => array_slice( $products, 0, 50 ),
			)
		);
	}

	/** @param array<string,mixed> $data */
	private static function record_shop( string $type, string $id, array $data ): void {
		if ( ! Settings::raw_events_active() || ! Settings::sales_active() || Tracker::visitor_opted_out() || current_user_can( 'edit_posts' ) ) {
			return;
		}
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 ) : '';
		if ( Hit::is_bot( $user_agent ) ) {
			return;
		}
		$visit = self::visit( $user_agent, Tracker::client_ip(), false );
		if ( null === $visit ) {
			return;
		}
		$linked = Settings::order_attribution_active() ? $visit : '';
		self::store( $id, array( 'type' => $type, 'data' => $data ), $linked );
	}

	private static function store( string $id, array $event, string $visit ): void {
		$event = array(
			'type' => $event['type'],
			'at'   => (int) round( microtime( true ) * 1000 ),
		) + Event::without_empty( array( 'visit' => $visit ) ) + $event;
		Queue::add( $id, $event );
	}

	/**
	 * The random id of the visit this request belongs to.
	 *
	 * @param bool $may_start Only a page view starts a new visit.
	 * @param bool $objects   The visitor asks not to be recorded.
	 * @return string|null Empty when no visit is known. Null when nothing may be recorded:
	 *                     the visitor objected, or sends more than the limit per minute.
	 */
	private static function visit( string $user_agent, string $ip, bool $may_start, bool $objects = false ): ?string {
		global $wpdb;
		$table  = Schema::visits_table();
		$now    = time();
		$hash   = Hit::visit_hash( Tracker::daily_salt(), $ip, $user_agent, self::site_host() );
		$expiry = $now - Tracker::SESSION_GAP;

		// An objection is kept for as long as it can be matched: until the daily secret changes.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "DELETE FROM {$table} WHERE seen < %d AND (objected = 0 OR seen < %d)", $expiry, $now - $now % DAY_IN_SECONDS ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		// One statement, so two requests at the same moment get the same visit.
		// MySQL assigns from left to right: every IF reads the old values of the later columns.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (hash, visit, seen, minute, hits, objected) VALUES (%s, %s, %d, %d, 1, %d)
				ON DUPLICATE KEY UPDATE
					visit = IF(visit = '' OR seen < %d, VALUES(visit), visit),
					hits = IF(minute = VALUES(minute), hits + 1, 1),
					minute = VALUES(minute),
					objected = GREATEST(objected, VALUES(objected)),
					seen = VALUES(seen)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$hash,
				$may_start ? self::random_id() : '',
				$now,
				intdiv( $now, MINUTE_IN_SECONDS ),
				(int) $objects,
				$expiry
			)
		);
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT visit, hits, objected FROM {$table} WHERE hash = %s", $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $row || (int) $row['objected'] || (int) $row['hits'] > Tracker::RATE_LIMIT ) {
			return null;
		}
		return $row['visit'];
	}

	/** The id comes from the page, so it is only kept when it is a public post. */
	private static function with_post( array $event ): array {
		$post_id = $event['post_id'] ?? 0;
		unset( $event['post_id'] );
		if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
			$event['post_id']   = $post_id;
			$event['post_type'] = (string) get_post_type( $post_id );
		}
		return $event;
	}

	/** Shop addresses that are followed by an order number, in the words this shop uses. */
	private static function private_path_parts(): array {
		return array_filter(
			array(
				(string) get_option( 'woocommerce_checkout_order_received_endpoint', 'order-received' ),
				(string) get_option( 'woocommerce_checkout_pay_endpoint', 'order-pay' ),
				(string) get_option( 'woocommerce_myaccount_view_order_endpoint', 'view-order' ),
			)
		);
	}

	private static function site_host(): string {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private static function random_id(): string {
		return bin2hex( random_bytes( 8 ) );
	}
}
