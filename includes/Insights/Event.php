<?php
/**
 * Pure helpers that turn what a page sends into one visitor event.
 *
 * Like Hit.php, the only WordPress call is wp_parse_url(), so this file can be
 * unit tested with plain PHP (see tests/unit/EventTest.php).
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

/**
 * Keeps the listed fields only. Query strings, click ids and anything unknown
 * are dropped here, before something is stored.
 */
class Event {

	/** Click id in the address of a page => the platform that added it. The id itself is never kept. */
	private const AD_PLATFORMS = array(
		'gclid'     => 'google',
		'gbraid'    => 'google',
		'wbraid'    => 'google',
		'msclkid'   => 'microsoft',
		'fbclid'    => 'meta',
		'ttclid'    => 'tiktok',
		'li_fat_id' => 'linkedin',
		'twclid'    => 'x',
		'epik'      => 'pinterest',
		'sccid'     => 'snapchat',
		'rdt_cid'   => 'reddit',
	);

	/** First match wins: most browsers also name the ones they are built on. */
	private const BROWSERS = array(
		'edge'    => '/edg(e|a|ios)?\//i',
		'opera'   => '/opr\/|opera|opios/i',
		'samsung' => '/samsungbrowser/i',
		'firefox' => '/firefox|fxios/i',
		'chrome'  => '/chrome|crios|chromium/i',
		'safari'  => '/safari|applewebkit/i',
	);

	private const SYSTEMS = array(
		'ios'      => '/iphone|ipad|ipod/i',
		'android'  => '/android/i',
		'windows'  => '/windows/i',
		'chromeos' => '/cros /i',
		'macos'    => '/mac os|macintosh/i',
		'linux'    => '/linux/i',
	);

	private const SCREENS = array( 'xs', 's', 'm', 'l', 'xl' );

	private const MAX_VISIBLE_MS = 24 * 60 * 60 * 1000;

	/**
	 * @param mixed    $payload    Decoded JSON body, see assets/insights/ns-events.js.
	 * @param string   $site_host  Host of the site's home URL.
	 * @param string   $user_agent User agent of the visitor.
	 * @param string[] $private    Path parts whose next part is a number of one order.
	 * @return array<string,mixed>|null The event without visit, time and place, or null when it is not valid.
	 */
	public static function parse( $payload, string $site_host, string $user_agent, array $private = array() ): ?array {
		if ( ! is_array( $payload ) ) {
			return null;
		}
		$page = $payload['i'] ?? '';
		$page = is_string( $page ) && 1 === preg_match( '/^[a-f0-9]{16}$/', $page ) ? $page : '';

		// A page cache can still serve the older script, which sends no type.
		switch ( $payload['t'] ?? 'view' ) {
			case 'view':
				return self::view( $payload, $site_host, $user_agent, $private, $page );
			case 'leave':
				return '' === $page ? null : array(
					'type'       => 'page_leave',
					'page'       => $page,
					'visible_ms' => self::number( $payload['v'] ?? 0, self::MAX_VISIBLE_MS ),
					'scroll'     => self::number( $payload['d'] ?? 0, 100 ),
				);
			case 'click':
				return '' === $page ? null : self::click( $payload, $site_host, $private, $page );
		}
		return null;
	}

	private static function view( array $payload, string $site_host, string $user_agent, array $private, string $page ): ?array {
		$hit = Hit::parse( $payload, $site_host );
		if ( null === $hit ) {
			return null;
		}
		$event = array(
			'type'         => 'page_view',
			'page'         => $page,
			'path'         => self::private_path( $hit['path'], $private ),
			'post_id'      => $hit['post_id'],
			'ref_host'     => $hit['referrer'],
			'utm_source'   => $hit['utm_source'],
			'utm_medium'   => $hit['utm_medium'],
			'utm_campaign' => $hit['utm_campaign'],
			'ad_platform'  => self::ad_platform( $payload['u'] ),
			'device'       => Hit::device( $user_agent ),
			'browser'      => self::first_match( self::BROWSERS, $user_agent ),
			'os'           => self::first_match( self::SYSTEMS, $user_agent ),
			'language'     => self::pattern( strtolower( self::text( $payload['l'] ?? '' ) ), '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/' ),
			'time_zone'    => self::pattern( self::text( $payload['z'] ?? '' ), '/^[A-Za-z0-9_+\/-]{1,40}$/' ),
			'screen'       => in_array( $payload['s'] ?? '', self::SCREENS, true ) ? $payload['s'] : '',
		);

		$from = self::address( $payload['r'] ?? '', $private );
		if ( $from && $from['host'] === Hit::bare_host( $site_host ) ) {
			$event['ref_host'] = $from['host'];
			$event['ref_path'] = $from['path'];
		}
		return self::without_empty( $event );
	}

	private static function click( array $payload, string $site_host, array $private, string $page ): ?array {
		$to = self::address( $payload['h'] ?? '', $private );
		if ( ! $to ) {
			return null;
		}
		$internal = $to['host'] === Hit::bare_host( $site_host );
		return array(
			'type'   => $internal ? 'link_internal' : 'link_outbound',
			'page'   => $page,
			'target' => $internal ? $to['path'] : mb_substr( $to['host'] . $to['path'], 0, 255 ),
		);
	}

	/**
	 * Host without www. and path of a web address, or null.
	 *
	 * @param mixed    $url     Address sent by the page.
	 * @param string[] $private See private_path().
	 * @return array{host:string,path:string}|null
	 */
	private static function address( $url, array $private ): ?array {
		if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$host = Hit::bare_host( (string) ( $parts['host'] ?? '' ) );
		$path = Hit::clean_path( (string) ( $parts['path'] ?? '/' ) ?: '/' );
		if ( 1 !== preg_match( '/^[a-z0-9.-]{1,191}$/', $host ) || null === $path ) {
			return null;
		}
		return array(
			'host' => $host,
			'path' => self::private_path( $path, $private ),
		);
	}

	/**
	 * A path without what points to one person: an email address in it, and the
	 * number that follows parts like "order-received".
	 *
	 * @param string[] $private Path parts that are followed by such a number.
	 */
	public static function private_path( string $path, array $private ): string {
		$parts = explode( '/', $path );
		foreach ( $parts as $i => $part ) {
			if ( str_contains( $part, '@' ) || ( $i > 0 && '' !== $part && in_array( $parts[ $i - 1 ], $private, true ) ) ) {
				$parts[ $i ] = '*';
			}
		}
		return implode( '/', $parts );
	}

	private static function ad_platform( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$query = array_change_key_case( $query );
		foreach ( self::AD_PLATFORMS as $field => $platform ) {
			if ( ! empty( $query[ $field ] ) ) {
				return $platform;
			}
		}
		return '';
	}

	private static function first_match( array $patterns, string $text ): string {
		foreach ( $patterns as $name => $pattern ) {
			if ( 1 === preg_match( $pattern, $text ) ) {
				return $name;
			}
		}
		return 'other';
	}

	private static function text( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	private static function pattern( string $value, string $pattern ): string {
		return 1 === preg_match( $pattern, $value ) ? $value : '';
	}

	private static function number( $value, int $max ): int {
		return is_numeric( $value ) ? (int) max( 0, min( $max, $value ) ) : 0;
	}

	/** Empty fields are not sent, which keeps the rows small. */
	public static function without_empty( array $event ): array {
		return array_filter( $event, static fn( $value ): bool => ! in_array( $value, array( '', 0, null ), true ) );
	}
}
