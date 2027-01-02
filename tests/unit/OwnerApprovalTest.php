<?php
/**
 * Unit tests for NitroSpark\Insights\OwnerApproval. Needs PHP's sodium; WordPress brings its own copy.
 * Run: php tests/unit/OwnerApprovalTest.php
 */

declare( strict_types=1 );

const ABSPATH           = '/';
const DAY_IN_SECONDS    = 86400;
const MINUTE_IN_SECONDS = 60;

require __DIR__ . '/../../includes/Insights/OwnerApproval.php';

use NitroSpark\Insights\OwnerApproval;

if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	fwrite( STDERR, "sodium is missing\n" );
	exit( 1 );
}

const SITE = '0123456789abcdef0123456789abcdef';
const NOW  = 1798867300;

$pair     = sodium_crypto_sign_keypair();
$secret   = sodium_crypto_sign_secretkey( $pair );
$sign     = static fn( string $text, string $with = '' ): string => base64_encode( sodium_crypto_sign_detached( $text, $with ?: $secret ) );
$text     = static fn( int $at = NOW ): string => 'nitrospark-owner-1' . "\n" . SITE . "\nraw_events\non\n" . $at;
$good     = $sign( $text() );
$failures = 0;

function check( string $name, bool $actual, bool $expected ): void {
	global $failures;
	if ( $actual !== $expected ) {
		$failures++;
		fwrite( STDERR, "FAIL {$name}\n" );
	}
}

check( 'without a public key nothing is valid', OwnerApproval::is_valid( SITE, 'raw_events', NOW, $good, NOW ), false );
define( 'NITROSPARK_OWNER_KEY', base64_encode( sodium_crypto_sign_publickey( $pair ) ) );

check( 'valid', OwnerApproval::is_valid( SITE, 'raw_events', NOW, $good, NOW ), true );
check( 'valid for 14 days', OwnerApproval::is_valid( SITE, 'raw_events', NOW, $good, NOW + 14 * 86400 ), true );
check( 'too old', OwnerApproval::is_valid( SITE, 'raw_events', NOW, $good, NOW + 14 * 86400 + 1 ), false );
check( 'from the future', OwnerApproval::is_valid( SITE, 'raw_events', NOW, $good, NOW - 601 ), false );
check( 'another site', OwnerApproval::is_valid( strrev( SITE ), 'raw_events', NOW, $good, NOW ), false );
check( 'another feature', OwnerApproval::is_valid( SITE, 'sales', NOW, $good, NOW ), false );
check( 'another time', OwnerApproval::is_valid( SITE, 'raw_events', NOW + 1, $good, NOW ), false );
check( 'another key', OwnerApproval::is_valid( SITE, 'raw_events', NOW, $sign( $text(), sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() ) ), NOW ), false );
foreach ( array( '', 'x', '***', base64_encode( 'short' ), base64_encode( str_repeat( "\0", 64 ) ) ) as $bad ) {
	check( "nonsense {$bad}", OwnerApproval::is_valid( SITE, 'raw_events', NOW, $bad, NOW ), false );
}

echo $failures ? "{$failures} failed\n" : "OwnerApproval: all passed\n";
exit( $failures ? 1 : 0 );
