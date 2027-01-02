<?php
/**
 * Unit tests for NitroSpark\Insights\Event (pure PHP, no WordPress).
 * Run: php tests/unit/EventTest.php
 */

declare( strict_types=1 );

function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

require __DIR__ . '/../../includes/Insights/Hit.php';
require __DIR__ . '/../../includes/Insights/Event.php';

use NitroSpark\Insights\Event;
use NitroSpark\Insights\Hit;

$failures = 0;
$count    = 0;
function check( string $name, $actual, $expected ): void {
	global $failures, $count;
	$count++;
	if ( $actual !== $expected ) {
		$failures++;
		fwrite( STDERR, "FAIL {$name}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n" );
	}
}

const PAGE = '77aa01bc23de45f0';
$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
$parse  = static fn( $payload, string $ua = '' ): ?array => Event::parse( $payload, 'www.shop.test', $ua ?: $GLOBALS['iphone'], array( 'order-received' ) );
$view   = static fn( array $more = array() ): ?array => $parse( $more + array( 't' => 'view', 'i' => PAGE, 'u' => 'https://shop.test/boots/', 'r' => '' ) );

// A full page view: every listed field, and nothing else.
$event = $view(
	array(
		'u' => 'https://www.shop.test/boots/?utm_source=News&gclid=SECRETCLICK&email=a@b.c',
		'r' => 'https://www.google.com/search?q=private',
		'p' => 12,
		'l' => 'en-GB',
		'z' => 'Europe/London',
		's' => 'xs',
		'x' => 'unknown',
	)
);
check(
	'page view',
	$event,
	array(
		'type'        => 'page_view',
		'page'        => PAGE,
		'path'        => '/boots/',
		'post_id'     => 12,
		'ref_host'    => 'google.com',
		'utm_source'  => 'news',
		'ad_platform' => 'google',
		'device'      => 'mobile',
		'browser'     => 'safari',
		'os'          => 'ios',
		'language'    => 'en-gb',
		'time_zone'   => 'Europe/London',
		'screen'      => 'xs',
	)
);
check( 'no click id, query or email', 1 === preg_match( '/SECRETCLICK|private|a@b/', json_encode( $event ) ), false );

// Where the visitor came from.
$internal = $view( array( 'r' => 'https://shop.test/blog/?q=secret' ) );
check( 'internal referrer has a path without query', array( $internal['ref_host'], $internal['ref_path'] ), array( 'shop.test', '/blog/' ) );
check( 'other site: host only', isset( $view( array( 'r' => 'https://news.test/story/' ) )['ref_path'] ), false );

// Ad platforms.
foreach ( array( 'fbclid' => 'meta', 'msclkid' => 'microsoft', 'ttclid' => 'tiktok', 'twclid' => 'x', 'ScCid' => 'snapchat', 'wbraid' => 'google' ) as $field => $platform ) {
	check( $field, $view( array( 'u' => "https://shop.test/?{$field}=abc" ) )['ad_platform'], $platform );
}
check( 'no click id, no platform', isset( $view()['ad_platform'] ), false );

// Older script from a page cache.
check( 'no type and no page id is still a view', $parse( array( 'u' => 'https://shop.test/', 'r' => '', 'p' => 0 ) )['type'], 'page_view' );

// Leaving a page.
check( 'leave', $parse( array( 't' => 'leave', 'i' => PAGE, 'v' => 48200, 'd' => 85 ) ), array( 'type' => 'page_leave', 'page' => PAGE, 'visible_ms' => 48200, 'scroll' => 85 ) );
check( 'leave: numbers stay in range', $parse( array( 't' => 'leave', 'i' => PAGE, 'v' => 1e12, 'd' => -5 ) ), array( 'type' => 'page_leave', 'page' => PAGE, 'visible_ms' => 86400000, 'scroll' => 0 ) );
check( 'leave without a page id', $parse( array( 't' => 'leave', 'v' => 1 ) ), null );

// Clicks.
check( 'internal link', $parse( array( 't' => 'click', 'i' => PAGE, 'h' => 'https://www.shop.test/cart/?x=1#top' ) ), array( 'type' => 'link_internal', 'page' => PAGE, 'target' => '/cart/' ) );
check( 'outbound link', $parse( array( 't' => 'click', 'i' => PAGE, 'h' => 'https://www.maker.test/a?ref=1' ) ), array( 'type' => 'link_outbound', 'page' => PAGE, 'target' => 'maker.test/a' ) );
check( 'mail link', $parse( array( 't' => 'click', 'i' => PAGE, 'h' => 'mailto:someone@example.test' ) ), null );

// Nothing that points to one person in a path.
check( 'order number', $view( array( 'u' => 'https://shop.test/checkout/order-received/1234/?key=wc_order_x' ) )['path'], '/checkout/order-received/*/' );
check( 'email in a path', $view( array( 'u' => 'https://shop.test/unsubscribe/a%40b.test/' ) )['path'], '/unsubscribe/*/' );

// Refused or reduced.
check( 'other site', $view( array( 'u' => 'https://evil.test/' ) ), null );
check( 'unknown type', $parse( array( 't' => 'spy', 'i' => PAGE ) ), null );
check( 'not an array', $parse( 'x' ), null );
check( 'types that are not text', $parse( array( 't' => array(), 'i' => array(), 'u' => 1 ) ), null );
$odd = $view( array( 'i' => 'nope', 'l' => '<b>', 'z' => 'a b', 's' => 'huge' ) );
check( 'odd values are left out', array_intersect_key( $odd, array_flip( array( 'page', 'language', 'time_zone', 'screen' ) ) ), array() );

// Browsers and systems.
foreach ( array(
	'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36 Edg/143.0' => array( 'edge', 'windows' ),
	'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15' => array( 'safari', 'macos' ),
	'Mozilla/5.0 (Linux; Android 14; SM-S911B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0 Mobile Safari/537.36' => array( 'samsung', 'android' ),
	'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0' => array( 'firefox', 'linux' ),
) as $ua => $expected ) {
	$e = $parse( array( 'u' => 'https://shop.test/' ), $ua );
	check( implode( ' on ', $expected ), array( $e['browser'], $e['os'] ), $expected );
}

// The hash that recognises the next page of a visit.
check( 'same network and browser: same hash', Hit::visit_hash( 's', '203.0.113.5', $iphone, 'a.test' ), Hit::visit_hash( 's', '203.0.113.99', $iphone, 'a.test' ) );
check( 'next day: another hash', Hit::visit_hash( 's', '203.0.113.5', $iphone, 'a.test' ) === Hit::visit_hash( 't', '203.0.113.5', $iphone, 'a.test' ), false );
check( 'not the daily visitor code', str_starts_with( Hit::visit_hash( 's', '203.0.113.5', $iphone, 'a.test' ), Hit::visitor_id( 's', '203.0.113.5', $iphone, 'a.test' ) ), false );

echo ( $count - $failures ) . "/{$count} passed\n";
exit( $failures > 0 ? 1 : 0 );
