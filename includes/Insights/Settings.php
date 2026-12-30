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
 * The site owner's data choices, stored in one option.
 *
 * Nothing is read until an administrator allows it: a missing option means
 * everything is off, after installing and after an update alike. page_views and
 * sales are part of what the administrator approves when connecting the site,
 * where both are on unless they are switched off (see connect_choices()).
 *
 *   page_views         count article views on this site and let NitroSpark read the totals
 *   sales              let NitroSpark read WooCommerce sales totals
 *   order_attribution  link orders to the page that brought the buyer (needs both of the above)
 */
class Settings {

	public const OPTION = 'nitrospark_insights_settings';

	public const CHOICES = array( 'page_views', 'sales', 'order_attribution' );

	public const MIN_RETENTION_DAYS     = 1;
	public const MAX_RETENTION_DAYS     = 365;
	public const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * @return array{page_views:bool,sales:bool,order_attribution:bool,retention_days:int}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$settings = array();
		foreach ( self::CHOICES as $choice ) {
			$settings[ $choice ] = true === ( $stored[ $choice ] ?? false );
		}
		$settings['retention_days'] = self::clamp_retention( $stored['retention_days'] ?? self::DEFAULT_RETENTION_DAYS );
		return $settings;
	}

	/**
	 * The choices offered on the approval screen, and how each one starts: on,
	 * or the way the administrator left it if the settings were saved before.
	 * Sales are only offered when there is a shop.
	 *
	 * @return array<string,bool>
	 */
	public static function connect_choices(): array {
		$decided = is_array( get_option( self::OPTION, null ) );
		$current = self::get();

		$choices = array( 'page_views' => $decided ? $current['page_views'] : true );
		if ( Sales::woocommerce_active() ) {
			$choices['sales'] = $decided ? $current['sales'] : true;
		}
		return $choices;
	}

	/**
	 * Saves the given fields (others keep their current value).
	 *
	 * @param array<string,mixed> $input Fields to change. Choices must be booleans.
	 * @return array<string,mixed>|\WP_Error The saved settings.
	 */
	public static function update( array $input ) {
		$changes = array();
		foreach ( self::CHOICES as $choice ) {
			if ( ! array_key_exists( $choice, $input ) ) {
				continue;
			}
			// Consent must be unambiguous, so anything that is not clearly
			// true or false is refused rather than guessed.
			if ( ! rest_is_boolean( $input[ $choice ] ) ) {
				/* translators: %s: name of the setting. */
				return new \WP_Error( 'nitrospark_invalid_choice', sprintf( __( '%s must be true or false.', 'nitrospark' ), $choice ), array( 'status' => 400 ) );
			}
			$changes[ $choice ] = rest_sanitize_boolean( $input[ $choice ] );
		}
		if ( array_key_exists( 'retention_days', $input ) ) {
			$changes['retention_days'] = self::clamp_retention( $input['retention_days'] );
		}
		if ( ! $changes ) {
			return self::get();
		}

		// The tables only exist on sites that count views.
		if ( ! empty( $changes['page_views'] ) && ! Schema::install() ) {
			return new \WP_Error( 'nitrospark_tables_failed', __( 'Article view counting could not be turned on: the database tables could not be created.', 'nitrospark' ), array( 'status' => 500 ) );
		}

		// Two changes at the same moment must not undo each other.
		$saved = Schema::locked(
			'nitrospark_set_',
			self::OPTION,
			static function () use ( $changes ): array {
				$settings = array_merge( self::get(), $changes );
				update_option( self::OPTION, $settings, true );
				return $settings;
			}
		);
		return $saved ?? new \WP_Error( 'nitrospark_busy', __( 'The settings are being changed by another request. Please try again.', 'nitrospark' ), array( 'status' => 503 ) );
	}

	public static function clamp_retention( $value ): int {
		$days = is_numeric( $value ) ? (int) $value : 0;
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
	 * True when views are being counted: turned on and connected.
	 */
	public static function page_views_active(): bool {
		return self::get()['page_views'] && self::is_connected();
	}

	/**
	 * True when NitroSpark may read sales totals.
	 */
	public static function sales_active(): bool {
		return self::get()['sales'] && self::is_connected();
	}

	/**
	 * True when orders are linked to landing pages. Needs its own choice plus
	 * both data sources it combines.
	 */
	public static function order_attribution_active(): bool {
		$settings = self::get();
		return $settings['order_attribution'] && $settings['page_views'] && $settings['sales'] && self::is_connected();
	}
}
