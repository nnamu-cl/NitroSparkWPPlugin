<?php
/**
 * Proof that the owner switched a feature on in the NitroSpark app.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site key alone can only switch features off. Switching one on needs a
 * signature that the NitroSpark app makes for a signed-in owner, with a private
 * key that the server answering this site does not have. Each approval is for
 * one site, one feature and one moment.
 */
class OwnerApproval {

	/**
	 * Base64 ed25519 key of the NitroSpark app. While it is empty nothing can be
	 * switched on from the app. NITROSPARK_OWNER_KEY in wp-config.php replaces it.
	 */
	private const PUBLIC_KEY = '';

	private const MAX_AGE     = 14 * DAY_IN_SECONDS;
	private const CLOCK_ERROR = 10 * MINUTE_IN_SECONDS;

	public static function is_valid( string $site_id, string $feature, int $at, string $signature, int $now ): bool {
		if ( $at < $now - self::MAX_AGE || $at > $now + self::CLOCK_ERROR ) {
			return false;
		}
		$key  = base64_decode( defined( 'NITROSPARK_OWNER_KEY' ) ? (string) NITROSPARK_OWNER_KEY : self::PUBLIC_KEY, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$sign = base64_decode( $signature, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! is_string( $key ) || ! is_string( $sign ) || 32 !== strlen( $key ) || 64 !== strlen( $sign ) ) {
			return false;
		}
		try {
			// WordPress brings this function along where PHP has none.
			return sodium_crypto_sign_verify_detached( $sign, "nitrospark-owner-1\n{$site_id}\n{$feature}\non\n{$at}", $key );
		} catch ( \Throwable $error ) {
			return false;
		}
	}
}
