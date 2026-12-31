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
 * The site owner's data choices.
 *
 * DEFAULTS is the only place that says how each setting starts. The option holds
 * only what an administrator chose, so a new default in a plugin update reaches
 * every site where that setting was never chosen, and never overrules a choice.
 *
 * Nothing is counted or read before an administrator connects the site.
 *
 *   page_views         count article views on this site and let NitroSpark read the totals
 *   sales              let NitroSpark read WooCommerce sales totals
 *   order_attribution  link orders to the page that brought the buyer (needs both of the above)
 *   retention_days     how long single page views are kept
 */
class Settings {

	public const OPTION = 'nitrospark_insights_settings';

	public const DEFAULTS = array(
		'page_views'        => true,
		'sales'             => true,
		'order_attribution' => false,
		'retention_days'    => 30,
	);

	public const CHOICES = array( 'page_views', 'sales', 'order_attribution' );

	public const MIN_RETENTION_DAYS = 1;
	public const MAX_RETENTION_DAYS = 365;

	/** Set once keep_older_sites_off() has looked at this site. */
	public const CHECKED_OPTION = 'nitrospark_insights_checked';

	/** Inside the option: page_views and sales are off, but nobody chose that. */
	private const NOT_CHOSEN = 'not_chosen';

	/**
	 * @return array{page_views:bool,sales:bool,order_attribution:bool,retention_days:int}
	 */
	public static function get(): array {
		$settings = array_merge( self::DEFAULTS, array_intersect_key( self::stored(), self::DEFAULTS ) );

		foreach ( self::CHOICES as $choice ) {
			$settings[ $choice ] = true === $settings[ $choice ];
		}
		$settings['retention_days'] = self::clamp_retention( $settings['retention_days'] );
		return $settings;
	}

	/** What the database holds: only the settings that were chosen. */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Before 1.2.1 everything was off until an administrator turned it on. Sites
	 * that were connected then and never chose stay off. Runs once per site, on
	 * the first load of 1.2.1 or later, so before a new site can be connected.
	 */
	public static function keep_older_sites_off(): void {
		if ( get_option( self::CHECKED_OPTION ) ) {
			return;
		}
		if ( self::is_connected() && ! self::stored() ) {
			update_option(
				self::OPTION,
				array(
					'page_views'     => false,
					'sales'          => false,
					self::NOT_CHOSEN => true,
				),
				true
			);
		}
		update_option( self::CHECKED_OPTION, 1, true );
	}

	/**
	 * The choices offered on the approval screen, and how each one starts: the
	 * way the administrator left it, or the default if it was never chosen.
	 * Sales are only offered when there is a shop.
	 *
	 * @return array<string,bool>
	 */
	public static function connect_choices(): array {
		$start = isset( self::stored()[ self::NOT_CHOSEN ] ) ? self::DEFAULTS : self::get();

		$choices = array( 'page_views' => $start['page_views'] );
		if ( Sales::woocommerce_active() ) {
			$choices['sales'] = $start['sales'];
		}
		return $choices;
	}

	/**
	 * Saves the given fields, and only those: a setting that was never chosen keeps following DEFAULTS.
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
				$chosen = array_merge( self::stored(), $changes );
				if ( isset( $changes['page_views'] ) || isset( $changes['sales'] ) ) {
					unset( $chosen[ self::NOT_CHOSEN ] );
				}
				update_option( self::OPTION, $chosen, true );
				return self::get();
			}
		);
		return $saved ?? new \WP_Error( 'nitrospark_busy', __( 'The settings are being changed by another request. Please try again.', 'nitrospark' ), array( 'status' => 503 ) );
	}

	public static function clamp_retention( $value ): int {
		$days = is_numeric( $value ) ? (int) $value : 0;
		if ( $days <= 0 ) {
			$days = self::DEFAULTS['retention_days'];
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
	 * True when views are being counted: turned on, connected, and the tables exist.
	 */
	public static function page_views_active(): bool {
		return self::get()['page_views'] && self::is_connected() && Schema::is_current();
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
