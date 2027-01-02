<?php
/**
 * Pure helpers for parsing and classifying tracker hits.
 *
 * The only WordPress call in this file is wp_parse_url(), so it can be unit
 * tested with plain PHP
 * (see tests/unit/HitTest.php).
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

/**
 * Validates and reduces a raw beacon payload to the few coarse fields we keep.
 */
class Hit {

	/**
	 * User agents we never count. Real browsers that execute the beacon script
	 * are what we want; this list catches crawlers, uptime checkers and
	 * headless tools that do run JavaScript.
	 */
	private const BOT_PATTERN = '/bot|crawl|spider|slurp|scrap|fetch|monitor|uptime|preview|headless|phantom|puppeteer|playwright|selenium|lighthouse|pagespeed|gtmetrix|python|curl|wget|httpclient|java\/|go-http|okhttp|axios|node-fetch|facebookexternalhit|embedly|whatsapp|telegram|discord|skype|bingpreview|yandex|baidu|semrush|ahrefs|mj12|dotbot|petal|bytespider|gptbot|ccbot|claude|perplexity/i';

	public const UTM_FIELDS = array( 'utm_source', 'utm_medium', 'utm_campaign' );

	public static function is_bot( string $user_agent ): bool {
		$ua = trim( $user_agent );
		if ( '' === $ua || strlen( $ua ) < 20 ) {
			return true;
		}
		return 1 === preg_match( self::BOT_PATTERN, $ua );
	}

	/**
	 * Coarse device class from the user agent: mobile, tablet or desktop.
	 */
	public static function device( string $user_agent ): string {
		if ( preg_match( '/ipad|tablet|kindle|silk|playbook|(android(?!.*mobile))/i', $user_agent ) ) {
			return 'tablet';
		}
		if ( preg_match( '/mobi|iphone|ipod|android|blackberry|opera mini|iemobile|windows phone/i', $user_agent ) ) {
			return 'mobile';
		}
		return 'desktop';
	}

	/**
	 * Truncates an IP before it is hashed: IPv4 to /24, IPv6 to /48.
	 * The result is never stored, only used as hash input.
	 */
	public static function truncate_ip( string $ip ): string {
		$packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $packed ) {
			return '';
		}
		if ( 4 === strlen( $packed ) ) {
			return inet_ntop( substr( $packed, 0, 3 ) . "\0" );
		}
		return inet_ntop( substr( $packed, 0, 6 ) . str_repeat( "\0", 10 ) );
	}

	/**
	 * Daily visitor id: HMAC of truncated IP, user agent and site host under a
	 * salt that is replaced every day. The salt is never stored past its day,
	 * so ids cannot be linked across days or reversed to an IP.
	 */
	public static function visitor_id( string $salt, string $ip, string $user_agent, string $host ): string {
		return substr( hash_hmac( 'sha256', self::truncate_ip( $ip ) . '|' . $user_agent . '|' . strtolower( $host ), $salt ), 0, 16 );
	}

	/**
	 * Recognises the next request of a visit, from the same inputs as visitor_id().
	 * Kept for 30 minutes after the last request and never sent anywhere (see Recorder).
	 */
	public static function visit_hash( string $salt, string $ip, string $user_agent, string $host ): string {
		return substr( hash_hmac( 'sha256', 'visit|' . self::truncate_ip( $ip ) . '|' . $user_agent . '|' . strtolower( $host ), $salt ), 0, 32 );
	}

	/**
	 * Normalises a host for comparison: lowercase, without "www.".
	 */
	public static function bare_host( string $host ): string {
		$host = strtolower( trim( $host ) );
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Parses a beacon payload.
	 *
	 * @param mixed  $payload   Decoded JSON body: { u: page URL, r: referrer, p: post id }.
	 * @param string $site_host Host of the site's home URL.
	 * @return array<string,mixed>|null Null when the hit is invalid or not for this site.
	 */
	public static function parse( $payload, string $site_host ): ?array {
		if ( ! is_array( $payload ) || ! isset( $payload['u'] ) || ! is_string( $payload['u'] ) ) {
			return null;
		}
		if ( strlen( $payload['u'] ) > 2048 ) {
			return null;
		}

		$url = wp_parse_url( $payload['u'] );
		if ( ! is_array( $url ) || empty( $url['host'] ) || ! in_array( strtolower( $url['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		if ( self::bare_host( $url['host'] ) !== self::bare_host( $site_host ) ) {
			return null;
		}

		$path = (string) ( $url['path'] ?? '/' );
		$path = '' === $path ? '/' : $path;
		// Keep the path only. Query strings can carry personal data (emails,
		// tokens, search terms), so they are dropped except for UTM tags.
		$path = self::clean_path( $path );
		if ( null === $path ) {
			return null;
		}

		$utm = array_fill_keys( self::UTM_FIELDS, '' );
		if ( ! empty( $url['query'] ) ) {
			parse_str( $url['query'], $query );
			foreach ( self::UTM_FIELDS as $field ) {
				if ( isset( $query[ $field ] ) && is_string( $query[ $field ] ) ) {
					$utm[ $field ] = self::clean_label( $query[ $field ] );
				}
			}
		}

		$referrer = '';
		if ( isset( $payload['r'] ) && is_string( $payload['r'] ) && '' !== $payload['r'] && strlen( $payload['r'] ) <= 2048 ) {
			$ref_host = wp_parse_url( $payload['r'], PHP_URL_HOST );
			if ( is_string( $ref_host ) && '' !== $ref_host ) {
				$ref_host = self::bare_host( $ref_host );
				// Internal navigation is not a referrer. Only the host is kept.
				if ( $ref_host !== self::bare_host( $site_host ) && 1 === preg_match( '/^[a-z0-9.-]{1,191}$/', $ref_host ) ) {
					$referrer = $ref_host;
				}
			}
		}

		$post_id = isset( $payload['p'] ) && is_numeric( $payload['p'] ) ? (int) $payload['p'] : 0;

		return array(
			'path'         => $path,
			'referrer'     => $referrer,
			'post_id'      => max( 0, $post_id ),
			'utm_source'   => $utm['utm_source'],
			'utm_medium'   => $utm['utm_medium'],
			'utm_campaign' => $utm['utm_campaign'],
		);
	}

	/**
	 * A URL path as readable text, at most 255 characters (the column size).
	 * Never cut in the middle of a character: the database refuses such rows.
	 */
	public static function clean_path( string $path ): ?string {
		$decoded = rawurldecode( $path );
		$path    = 1 === preg_match( '//u', $decoded ) ? $decoded : $path;
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) || 1 !== preg_match( '/^.{1,255}/us', $path, $match ) ) {
			return null;
		}
		return $match[0];
	}

	/**
	 * Lowercased, printable, at most 100 characters.
	 */
	public static function clean_label( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = preg_replace( '/[^a-z0-9 ._\-\/+]/', '', $value ) ?? '';
		return substr( $value, 0, 100 );
	}

	/**
	 * Groups dated values into interval buckets.
	 *
	 * @param string $day      Y-m-d.
	 * @param string $interval day, week (ISO, Monday start) or month.
	 * @return string Bucket start date, Y-m-d.
	 */
	public static function bucket( string $day, string $interval ): string {
		$d = new \DateTimeImmutable( $day );
		if ( 'week' === $interval ) {
			return $d->modify( '-' . ( (int) $d->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' );
		}
		if ( 'month' === $interval ) {
			return $d->format( 'Y-m-01' );
		}
		return $d->format( 'Y-m-d' );
	}
}
