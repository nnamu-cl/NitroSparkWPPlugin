<?php
/**
 * Seeds products and orders for the Insights e2e test. Run with:
 *   wp eval-file wp-content/plugins/nitrospark/tests/e2e/seed.php
 * Prints JSON with the ids it created.
 *
 * Orders (site timezone):
 *   2 days ago  completed   2 x Alpha Boot (10) + 1 x Beta Boot (25) = 45
 *   yesterday   processing  1 x Gamma Sock (5)                       = 5
 *   today (now) completed   3 x Beta Boot (25)                       = 75, then 25 refunded
 *   today (now) pending     1 x Alpha Boot (10)                      = not counted
 */

$boots = wp_insert_term( 'Boots', 'product_cat' );
$socks = wp_insert_term( 'Socks', 'product_cat' );

function ns_e2e_product( string $name, string $price, int $cat ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( $price );
	$p->set_virtual( true );
	$p->set_status( 'publish' );
	$p->set_category_ids( array( $cat ) );
	return $p->save();
}

$alpha = ns_e2e_product( 'Alpha Boot', '10', (int) $boots['term_id'] );
$beta  = ns_e2e_product( 'Beta Boot', '25', (int) $boots['term_id'] );
$gamma = ns_e2e_product( 'Gamma Sock', '5', (int) $socks['term_id'] );

function ns_e2e_order( array $lines, string $status, string $when ): WC_Order {
	$order = wc_create_order();
	foreach ( $lines as $product_id => $qty ) {
		$order->add_product( wc_get_product( $product_id ), $qty );
	}
	$order->set_billing_email( 'e2e@example.test' );
	$order->calculate_totals( false );
	$order->set_date_created( ( new DateTimeImmutable( $when, wp_timezone() ) )->getTimestamp() );
	$order->set_status( $status );
	$order->save();
	return $order;
}

$o1 = ns_e2e_order( array( $alpha => 2, $beta => 1 ), 'completed', '-2 days 10:00' );
$o2 = ns_e2e_order( array( $gamma => 1 ), 'processing', '-1 day 11:00' );
$o3 = ns_e2e_order( array( $beta => 3 ), 'completed', 'now' );
$o4 = ns_e2e_order( array( $alpha => 1 ), 'pending', 'now' );

$refund = wc_create_refund(
	array(
		'order_id' => $o3->get_id(),
		'amount'   => 25,
		'reason'   => 'e2e',
	)
);

// A published post written by the NitroSpark publisher account.
$service = NitroSpark\Core\ServiceUser::ensure();
$post_id = wp_insert_post(
	array(
		'post_title'   => 'Best boots for winter',
		'post_name'    => 'best-boots-for-winter',
		'post_status'  => 'publish',
		'post_content' => 'Our guide.',
		'post_author'  => is_wp_error( $service ) ? 1 : $service->ID,
	)
);

echo wp_json_encode(
	array(
		'products' => array( 'alpha' => $alpha, 'beta' => $beta, 'gamma' => $gamma ),
		'orders'   => array( $o1->get_id(), $o2->get_id(), $o3->get_id(), $o4->get_id() ),
		'refund'   => is_wp_error( $refund ) ? $refund->get_error_message() : $refund->get_id(),
		'post_id'  => $post_id,
		'post_url' => get_permalink( $post_id ),
	)
);
