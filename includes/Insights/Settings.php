<?php
/**
 * NitroSpark Insights settings.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site-level settings for Insights, stored in one non-autoloaded option.
 *
 * Tracking is OFF by default. It only runs when a site administrator turns it
 * on in the NitroSpark admin page AND the site is connected to NitroSpark.
 */
class Settings {

	public const OPTION = 'nitrospark_insights_settings';

	public const MIN_RETENTION_DAYS     = 1;
	public const MAX_RETENTION_DAYS     = 365;
	public const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * @return array{tracking_enabled:bool,retention_days:int}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'tracking_enabled' => ! empty( $stored['tracking_enabled'] ),
			'retention_days'   => self::clamp_retention( $stored['retention_days'] ?? self::DEFAULT_RETENTION_DAYS ),
		);
	}

	/**
	 * Saves the given fields (others keep their current value).
	 *
	 * @param array<string,mixed> $input Fields to change.
	 * @return array{tracking_enabled:bool,retention_days:int}
	 */
	public static function update( array $input ): array {
		$current = self::get();

		if ( array_key_exists( 'tracking_enabled', $input ) ) {
			$current['tracking_enabled'] = rest_sanitize_boolean( $input['tracking_enabled'] );
		}
		if ( array_key_exists( 'retention_days', $input ) ) {
			$current['retention_days'] = self::clamp_retention( $input['retention_days'] );
		}

		update_option( self::OPTION, $current, false );
		return $current;
	}

	public static function clamp_retention( $value ): int {
		$days = (int) $value;
		if ( $days <= 0 ) {
			$days = self::DEFAULT_RETENTION_DAYS;
		}
		return max( self::MIN_RETENTION_DAYS, min( self::MAX_RETENTION_DAYS, $days ) );
	}

	/**
	 * Insights is a feature for plugin-connected sites only.
	 */
	public static function is_connected(): bool {
		return '' !== (string) get_option( 'nitrospark_auth_key', '' );
	}

	/**
	 * True when the tracker should run: connected and opted in.
	 */
	public static function tracking_active(): bool {
		return self::is_connected() && self::get()['tracking_enabled'];
	}
}
