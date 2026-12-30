<?php
/**
 * WooCommerce sales aggregates.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aggregate sales figures for a site-local date range. Returns totals only:
 * no customer names, emails, addresses or order notes ever leave the site.
 *
 * Two sources, same output:
 *   wc_order_stats  WooCommerce Analytics lookup tables. One GROUP BY query,
 *                   fast on large stores, the same data WooCommerce > Analytics
 *                   shows, and independent of HPOS vs posts storage.
 *   wc_get_orders   WooCommerce's CRUD order query (HPOS-safe), paginated.
 *                   Used when Analytics is disabled, its tables are missing,
 *                   or its background import has not caught up yet.
 *
 * Definitions (match WooCommerce Analytics)
 *   orders        orders with a paid status or refunded, created in range
 *   gross_sales   order totals including tax and shipping
 *   refunds       refunded amounts of refunds created in range (positive)
 *   net_revenue   order totals minus tax and shipping, minus net refunds
 *   items_sold    quantities on those orders
 *   avg_order_value  net_revenue / orders
 */
class Sales {

	private const PAGE_SIZE = 200;

	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' );
	}

	/**
	 * Statuses counted as sales (without the wc- prefix).
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		$statuses = array_merge( wc_get_is_paid_statuses(), array( 'refunded' ) );
		return array_values( array_unique( (array) apply_filters( 'nitrospark_insights_sales_statuses', $statuses ) ) );
	}

	/**
	 * @param string $after    Y-m-d, site-local, inclusive.
	 * @param string $before   Y-m-d, site-local, inclusive.
	 * @param string $interval day|week|month.
	 * @param int    $limit    Size of top product / category lists.
	 * @param string $source   auto|lookup|orders.
	 * @param bool   $order_attribution Whether the owner allows orders to be linked to landing pages.
	 */
	public static function report( string $after, string $before, string $interval, int $limit, string $source = 'auto', bool $order_attribution = false ): array {
		if ( 'auto' === $source ) {
			$source = self::lookup_tables_usable( $after, $before ) ? 'lookup' : 'orders';
		} elseif ( 'lookup' === $source && ! self::lookup_tables_exist() ) {
			$source = 'orders';
		}

		$data = 'lookup' === $source ? self::from_lookup_tables( $after, $before ) : self::from_orders( $after, $before );

		// Bucket the per-day series into the requested interval.
		$buckets = array();
		foreach ( $data['days'] as $day => $m ) {
			$b             = Hit::bucket( $day, $interval );
			$buckets[ $b ] = self::add( $buckets[ $b ] ?? self::zero(), $m );
		}
		ksort( $buckets );
		$intervals = array();
		foreach ( $buckets as $start => $m ) {
			$intervals[] = array( 'start' => $start ) + self::finish( $m );
		}

		$totals = self::zero();
		foreach ( $data['days'] as $m ) {
			$totals = self::add( $totals, $m );
		}

		return array(
			'source'         => 'lookup' === $source ? 'wc_order_stats' : 'wc_get_orders',
			'totals'         => self::finish( $totals ),
			'intervals'      => $intervals,
			'top_products'   => self::top_products( $data['products'], $limit ),
			'top_categories' => self::top_categories( $data['products'], $limit ),
			'attribution'    => self::attribution( $order_attribution ? $data['order_net'] : array(), $limit ),
		);
	}

	private static function zero(): array {
		return array(
			'orders'      => 0,
			'gross_sales' => 0.0,
			'net_sales'   => 0.0,
			'refunds'     => 0.0,
			'refunds_net' => 0.0,
			'items_sold'  => 0,
			'tax'         => 0.0,
			'shipping'    => 0.0,
		);
	}

	private static function add( array $a, array $b ): array {
		foreach ( $b as $k => $v ) {
			$a[ $k ] = ( $a[ $k ] ?? 0 ) + $v;
		}
		return $a;
	}

	/**
	 * Turns raw sums into the public metric set.
	 */
	private static function finish( array $m ): array {
		$dp  = wc_get_price_decimals();
		$net = $m['net_sales'] - $m['refunds_net'];
		return array(
			'orders'          => (int) $m['orders'],
			'gross_sales'     => round( $m['gross_sales'], $dp ),
			'refunds'         => round( $m['refunds'], $dp ),
			'net_revenue'     => round( $net, $dp ),
			'items_sold'      => (int) $m['items_sold'],
			'avg_order_value' => $m['orders'] > 0 ? round( $net / $m['orders'], $dp ) : 0,
			'tax'             => round( $m['tax'], $dp ),
			'shipping'        => round( $m['shipping'], $dp ),
		);
	}

	// ------------------------------------------------------------------
	// Source: WooCommerce Analytics lookup tables
	// ------------------------------------------------------------------

	public static function lookup_tables_exist(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_order_stats';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Lookup tables are used only when they exist, Analytics is enabled and
	 * the newest order in range has been imported (WooCommerce fills these
	 * tables in the background, so they can lag behind new orders).
	 */
	private static function lookup_tables_usable( string $after, string $before ): bool {
		if ( ! self::lookup_tables_exist() ) {
			return false;
		}
		if ( 'no' === get_option( 'woocommerce_analytics_enabled', 'yes' ) ) {
			return false;
		}

		$latest = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => self::statuses(),
				'date_created' => self::range_timestamps( $after, $before ),
				'orderby'      => 'date',
				'order'        => 'DESC',
				'limit'        => 1,
				'return'       => 'ids',
			)
		);
		if ( empty( $latest ) ) {
			return true;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'wc_order_stats';
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE order_id = %d", (int) $latest[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function from_lookup_tables( string $after, string $before ): array {
		global $wpdb;
		$stats    = $wpdb->prefix . 'wc_order_stats';
		$products = $wpdb->prefix . 'wc_order_product_lookup';
		$start    = $after . ' 00:00:00';
		$end      = $before . ' 23:59:59';

		$statuses     = array_map( fn( $s ) => 'wc-' . $s, self::statuses() );
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$order_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, DATE(date_created) d, total_sales, net_total, num_items_sold, tax_total, shipping_total
				 FROM {$stats} WHERE parent_id = 0 AND status IN ({$placeholders}) AND date_created BETWEEN %s AND %s",
				array_merge( $statuses, array( $start, $end ) )
			),
			ARRAY_A
		);

		$refund_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(date_created) d, SUM(total_sales) gross, SUM(net_total) net
				 FROM {$stats} WHERE parent_id > 0 AND date_created BETWEEN %s AND %s GROUP BY DATE(date_created)",
				$start,
				$end
			),
			ARRAY_A
		);

		$product_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.product_id, SUM(p.product_qty) qty, SUM(p.product_net_revenue) revenue
				 FROM {$products} p INNER JOIN {$stats} s ON s.order_id = p.order_id
				 WHERE s.parent_id = 0 AND s.status IN ({$placeholders}) AND s.date_created BETWEEN %s AND %s
				 GROUP BY p.product_id",
				array_merge( $statuses, array( $start, $end ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$days      = array();
		$order_net = array();
		foreach ( $order_rows as $r ) {
			$days[ $r['d'] ] = self::add(
				$days[ $r['d'] ] ?? self::zero(),
				array(
					'orders'      => 1,
					'gross_sales' => (float) $r['total_sales'],
					'net_sales'   => (float) $r['net_total'],
					'items_sold'  => (int) $r['num_items_sold'],
					'tax'         => (float) $r['tax_total'],
					'shipping'    => (float) $r['shipping_total'],
				)
			);
			$order_net[ (int) $r['order_id'] ] = (float) $r['net_total'];
		}
		foreach ( $refund_rows as $r ) {
			// Refund rows are stored as negative amounts.
			$days[ $r['d'] ] = self::add(
				$days[ $r['d'] ] ?? self::zero(),
				array(
					'refunds'     => -(float) $r['gross'],
					'refunds_net' => -(float) $r['net'],
				)
			);
		}
		ksort( $days );

		$by_product = array();
		foreach ( $product_rows as $r ) {
			$by_product[ (int) $r['product_id'] ] = array(
				'items_sold'  => (int) $r['qty'],
				'net_revenue' => (float) $r['revenue'],
			);
		}

		return array(
			'days'      => $days,
			'products'  => $by_product,
			'order_net' => $order_net,
		);
	}

	// ------------------------------------------------------------------
	// Source: wc_get_orders (HPOS-safe CRUD)
	// ------------------------------------------------------------------

	private static function range_timestamps( string $after, string $before ): string {
		$tz    = wp_timezone();
		$start = ( new \DateTimeImmutable( $after . ' 00:00:00', $tz ) )->getTimestamp();
		$end   = ( new \DateTimeImmutable( $before . ' 23:59:59', $tz ) )->getTimestamp();
		return $start . '...' . $end;
	}

	private static function from_orders( string $after, string $before ): array {
		$tz         = wp_timezone();
		$range      = self::range_timestamps( $after, $before );
		$days       = array();
		$by_product = array();
		$order_net  = array();

		for ( $page = 1; ; $page++ ) {
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => self::statuses(),
					'date_created' => $range,
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'limit'        => self::PAGE_SIZE,
					'page'         => $page,
				)
			);

			foreach ( $orders as $order ) {
				$created  = $order->get_date_created();
				$day      = $created ? $created->setTimezone( $tz )->format( 'Y-m-d' ) : $after;
				$tax      = (float) $order->get_total_tax();
				$shipping = (float) $order->get_shipping_total();
				$total    = (float) $order->get_total();
				$items    = 0;

				foreach ( $order->get_items() as $item ) {
					$qty    = (int) $item->get_quantity();
					$items += $qty;
					$pid    = (int) $item->get_product_id();
					$by_product[ $pid ] = self::add(
						$by_product[ $pid ] ?? array( 'items_sold' => 0, 'net_revenue' => 0.0 ),
						array( 'items_sold' => $qty, 'net_revenue' => (float) $item->get_total() )
					);
				}

				$days[ $day ] = self::add(
					$days[ $day ] ?? self::zero(),
					array(
						'orders'      => 1,
						'gross_sales' => $total,
						'net_sales'   => $total - $tax - $shipping,
						'items_sold'  => $items,
						'tax'         => $tax,
						'shipping'    => $shipping,
					)
				);
				$order_net[ $order->get_id() ] = $total - $tax - $shipping;
			}

			if ( count( $orders ) < self::PAGE_SIZE ) {
				break;
			}
		}

		for ( $page = 1; ; $page++ ) {
			$refunds = wc_get_orders(
				array(
					'type'         => 'shop_order_refund',
					'date_created' => $range,
					'limit'        => self::PAGE_SIZE,
					'page'         => $page,
				)
			);
			foreach ( $refunds as $refund ) {
				$created = $refund->get_date_created();
				$day     = $created ? $created->setTimezone( $tz )->format( 'Y-m-d' ) : $after;
				// Refund objects carry negative totals.
				$total   = (float) $refund->get_total();
				$net     = $total - (float) $refund->get_total_tax() - (float) $refund->get_shipping_total();
				$days[ $day ] = self::add(
					$days[ $day ] ?? self::zero(),
					array(
						'refunds'     => -$total,
						'refunds_net' => -$net,
					)
				);
			}
			if ( count( $refunds ) < self::PAGE_SIZE ) {
				break;
			}
		}

		ksort( $days );
		return array(
			'days'      => $days,
			'products'  => $by_product,
			'order_net' => $order_net,
		);
	}

	// ------------------------------------------------------------------
	// Top lists and attribution
	// ------------------------------------------------------------------

	private static function top_products( array $by_product, int $limit ): array {
		uasort( $by_product, fn( $a, $b ) => $b['net_revenue'] <=> $a['net_revenue'] );
		$dp  = wc_get_price_decimals();
		$out = array();
		foreach ( array_slice( $by_product, 0, $limit, true ) as $id => $m ) {
			$out[] = array(
				'product_id'  => (int) $id,
				'name'        => $id ? html_entity_decode( get_the_title( $id ), ENT_QUOTES ) : '',
				'items_sold'  => (int) $m['items_sold'],
				'net_revenue' => round( $m['net_revenue'], $dp ),
			);
		}
		return $out;
	}

	/**
	 * A product in several categories counts in each, as in WooCommerce Analytics.
	 */
	private static function top_categories( array $by_product, int $limit ): array {
		$cats = array();
		foreach ( $by_product as $id => $m ) {
			$terms = $id ? wp_get_post_terms( (int) $id, 'product_cat', array( 'fields' => 'all' ) ) : array();
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$cats[ $term->term_id ] = self::add(
					$cats[ $term->term_id ] ?? array( 'items_sold' => 0, 'net_revenue' => 0.0, 'name' => $term->name ),
					array( 'items_sold' => $m['items_sold'], 'net_revenue' => $m['net_revenue'] )
				);
				$cats[ $term->term_id ]['name'] = $term->name;
			}
		}
		uasort( $cats, fn( $a, $b ) => $b['net_revenue'] <=> $a['net_revenue'] );
		$dp  = wc_get_price_decimals();
		$out = array();
		foreach ( array_slice( $cats, 0, $limit, true ) as $id => $m ) {
			$out[] = array(
				'category_id' => (int) $id,
				'name'        => html_entity_decode( (string) $m['name'], ENT_QUOTES ),
				'items_sold'  => (int) $m['items_sold'],
				'net_revenue' => round( $m['net_revenue'], $dp ),
			);
		}
		return $out;
	}

	/**
	 * Orders in range that the tracker linked to a landing page, grouped by
	 * landing page, referrer and UTM source.
	 *
	 * @param array<int,float> $order_net Net revenue by order id.
	 */
	private static function attribution( array $order_net, int $limit ): array {
		global $wpdb;
		$table = Schema::attribution_table();
		$rows  = array();

		foreach ( array_chunk( array_keys( $order_net ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows         = array_merge(
				$rows,
				$wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare( "SELECT order_id, landing_path, landing_post_id, referrer, utm_source FROM {$table} WHERE order_id IN ({$placeholders})", $chunk ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
					ARRAY_A
				)
			);
		}

		$dp      = wc_get_price_decimals();
		$groups  = array( 'landing_page' => array(), 'referrer' => array(), 'utm_source' => array() );
		$revenue = 0.0;
		foreach ( $rows as $r ) {
			$net      = $order_net[ (int) $r['order_id'] ] ?? 0.0;
			$revenue += $net;
			$keys     = array(
				'landing_page' => $r['landing_path'] . "\t" . (int) $r['landing_post_id'],
				'referrer'     => '' === $r['referrer'] ? '(direct)' : $r['referrer'],
				'utm_source'   => '' === $r['utm_source'] ? '(none)' : $r['utm_source'],
			);
			foreach ( $keys as $group => $key ) {
				$groups[ $group ][ $key ] = self::add( $groups[ $group ][ $key ] ?? array( 'orders' => 0, 'net_revenue' => 0.0 ), array( 'orders' => 1, 'net_revenue' => $net ) );
			}
		}

		$out = array(
			'attributed_orders'      => count( $rows ),
			'attributed_net_revenue' => round( $revenue, $dp ),
		);
		foreach ( $groups as $group => $values ) {
			uasort( $values, fn( $a, $b ) => $b['net_revenue'] <=> $a['net_revenue'] );
			$list = array();
			foreach ( array_slice( $values, 0, $limit, true ) as $key => $m ) {
				$item = array(
					'orders'      => $m['orders'],
					'net_revenue' => round( $m['net_revenue'], $dp ),
				);
				if ( 'landing_page' === $group ) {
					list( $path, $post_id ) = explode( "\t", (string) $key );
					$item                   = array( 'path' => $path ) + Traffic::describe_post( (int) $post_id ) + $item;
				} else {
					$item = array( 'value' => (string) $key ) + $item;
				}
				$list[] = $item;
			}
			$out[ 'by_' . $group ] = $list;
		}
		return $out;
	}
}
