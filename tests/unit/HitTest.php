<?php
/**
 * Unit tests for NitroSpark\Insights\Hit (pure PHP, no WordPress).
 * Run: php tests/unit/HitTest.php
 */

declare( strict_types=1 );

// WordPress' own version is parse_url() made to behave the same on every PHP version.
function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

require __DIR__ . '/../../includes/Insights/Hit.php';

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

$chrome  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
$iphone  = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';
$ipad    = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/604.1';
$android = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

// Bots.
check( 'chrome is not a bot', Hit::is_bot( $chrome ), false );
check( 'googlebot', Hit::is_bot( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' ), true );
check( 'headless chrome', Hit::is_bot( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 HeadlessChrome/131.0 Safari/537.36' ), true );
check( 'curl', Hit::is_bot( 'curl/8.5.0' ), true );
check( 'empty ua', Hit::is_bot( '' ), true );

// Devices.
check( 'desktop', Hit::device( $chrome ), 'desktop' );
check( 'iphone', Hit::device( $iphone ), 'mobile' );
check( 'android phone', Hit::device( $android ), 'mobile' );
check( 'ipad', Hit::device( $ipad ), 'tablet' );

// IP truncation.
check( 'ipv4 /24', Hit::truncate_ip( '203.0.113.77' ), '203.0.113.0' );
check( 'ipv6 /48', Hit::truncate_ip( '2001:db8:abcd:12:3456::1' ), '2001:db8:abcd::' );
check( 'bad ip', Hit::truncate_ip( 'nope' ), '' );

// Visitor ids: same /24 + UA + day salt => same id; new salt => different id.
$a = Hit::visitor_id( 'salt1', '203.0.113.5', $chrome, 'shop.test' );
check( 'visitor id length', strlen( $a ), 16 );
check( 'same /24 same id', Hit::visitor_id( 'salt1', '203.0.113.200', $chrome, 'shop.test' ), $a );
check( 'new salt new id', Hit::visitor_id( 'salt2', '203.0.113.5', $chrome, 'shop.test' ) === $a, false );
check( 'id does not contain ip', str_contains( $a, '203' ), false );

// Parsing.
$hit = Hit::parse( array( 'u' => 'https://www.shop.test/blog/best-boots/?utm_source=Newsletter&utm_medium=email&utm_campaign=Spring+Sale&email=a@b.c', 'r' => 'https://www.google.com/search?q=boots', 'p' => '42' ), 'shop.test' );
check( 'path kept, query dropped', $hit['path'], '/blog/best-boots/' );
check( 'utm source lowercased', $hit['utm_source'], 'newsletter' );
check( 'utm campaign', $hit['utm_campaign'], 'spring sale' );
check( 'referrer host only', $hit['referrer'], 'google.com' );
check( 'post id', $hit['post_id'], 42 );
check( 'no email anywhere', str_contains( json_encode( $hit ), 'a@b.c' ), false );

$internal = Hit::parse( array( 'u' => 'https://shop.test/cart/', 'r' => 'https://shop.test/blog/' ), 'shop.test' );
check( 'internal referrer dropped', $internal['referrer'], '' );
check( 'other site rejected', Hit::parse( array( 'u' => 'https://evil.test/' ), 'shop.test' ), null );
check( 'non http rejected', Hit::parse( array( 'u' => 'javascript:alert(1)' ), 'shop.test' ), null );
check( 'missing url rejected', Hit::parse( array( 'r' => 'x' ), 'shop.test' ), null );
check( 'not an array rejected', Hit::parse( 'x', 'shop.test' ), null );
check( 'huge url rejected', Hit::parse( array( 'u' => 'https://shop.test/' . str_repeat( 'a', 3000 ) ), 'shop.test' ), null );
check( 'root path', Hit::parse( array( 'u' => 'https://shop.test' ), 'shop.test' )['path'], '/' );

// Paths: readable, never cut inside a character, never longer than the column.
$long = Hit::parse( array( 'u' => 'https://shop.test/' . str_repeat( '%D7%A9', 300 ) . '/' ), 'shop.test' )['path'];
check( 'long non-latin path fits the column', preg_match_all( '/./us', $long ), 255 );
check( 'encoded path decoded', Hit::parse( array( 'u' => 'https://shop.test/caf%C3%A9/' ), 'shop.test' )['path'], '/café/' );
check( 'invalid utf-8 kept encoded', Hit::parse( array( 'u' => 'https://shop.test/%E9t%E9/' ), 'shop.test' )['path'], '/%E9t%E9/' );
check( 'control characters rejected', Hit::parse( array( 'u' => 'https://shop.test/a%00b' ), 'shop.test' ), null );

// Buckets.
check( 'day bucket', Hit::bucket( '2026-12-10', 'day' ), '2026-12-10' );
check( 'week bucket (Thu -> Mon)', Hit::bucket( '2026-12-10', 'week' ), '2026-12-07' );
check( 'week bucket (Sun -> Mon)', Hit::bucket( '2026-12-13', 'week' ), '2026-12-07' );
check( 'month bucket', Hit::bucket( '2026-12-10', 'month' ), '2026-12-01' );

echo ( $count - $failures ) . "/{$count} passed\n";
exit( $failures > 0 ? 1 : 0 );
