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
 * DEFAULTS is the only place that says how each setting starts, by group. The option holds
 * only what an administrator chose, so a new default in a plugin update reaches
 * every site where that setting was never chosen, and never overrules a choice.
 * On a connected site it first waits until the owner was told (see Features).
 *
 * Nothing is counted or read before an administrator connects the site.
 *
 *   page_views         count article views on this site and let NitroSpark read the totals
 *   sales              let NitroSpark read WooCommerce sales totals
 *   raw_events         record visitor events and send them to NitroSpark (needs page_views)
 *   order_attribution  link orders to the visit that led to them (needs page_views and sales)
 *   future_*           let later features of the same group start by themselves, after the notice
 *   retention_days     how long single page views are kept while raw_events is off
 */
class Settings {

	public const OPTION = 'nitrospark_insights_settings';

	public const DEFAULTS = array(
		'activity' => array(
			'page_views'      => true,
			'raw_events'      => true,
			'future_activity' => true,
		),
		'sales'    => array(
			'sales'             => true,
			'order_attribution' => true,
			'future_sales'      => true,
		),
		'site'     => array(
			'retention_days' => 30,
		),
	);

	public const MIN_RETENTION_DAYS = 1;
	public const MAX_RETENTION_DAYS = 365;

	/** Set once keep_older_sites_off() has looked at this site. */
	public const CHECKED_OPTION = 'nitrospark_insights_checked';

	/** Inside the option: page_views and sales are off, but nobody chose that. */
	private const NOT_CHOSEN = 'not_chosen';

	/** @return array<string,mixed> Setting => how it starts. */
	public static function defaults(): array {
		return array_merge( ...array_values( self::DEFAULTS ) );
	}

	/** @return string[] The settings that are switches. */
	public static function choices(): array {
		return array_keys( array_filter( self::defaults(), 'is_bool' ) );
	}

	public static function group_of( string $key ): string {
		foreach ( self::DEFAULTS as $group => $settings ) {
			if ( isset( $settings[ $key ] ) ) {
				return $group;
			}
		}
		return '';
	}

	/** @return array<string,bool|int> What really happens now. */
	public static function get(): array {
		$chosen   = self::chosen();
		$settings = $chosen + self::defaults();

		foreach ( self::choices() as $choice ) {
			$settings[ $choice ] = true === $settings[ $choice ] && ( isset( $chosen[ $choice ] ) || ! Features::is_kept_back( $choice ) );
		}
		// What cannot work without another setting is off as well.
		$settings['raw_events']        = $settings['raw_events'] && $settings['page_views'];
		$settings['order_attribution'] = $settings['order_attribution'] && $settings['page_views'] && $settings['sales'];
		$settings['retention_days']    = self::clamp_retention( $settings['retention_days'] );
		return $settings;
	}

	/** What the database holds: only the settings that were chosen. */
	private static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * What an administrator chose, without what older versions stored by themselves.
	 *
	 * @return array<string,mixed>
	 */
	public static function chosen(): array {
		$chosen = array_intersect_key( self::stored(), self::defaults() );
		foreach ( array_keys( $chosen ) as $key ) {
			if ( self::was_kept_off( $key ) ) {
				unset( $chosen[ $key ] );
			}
		}
		return $chosen;
	}

	/** Whether the setting is only off because 1.2.1 or older kept it off without a choice. */
	public static function was_kept_off( string $key ): bool {
		return in_array( $key, array( 'page_views', 'sales' ), true ) && isset( self::stored()[ self::NOT_CHOSEN ] );
	}

	/**
	 * 1.1.0 to 1.2.0 stored every setting as soon as one was saved, so an order
	 * link that is off there is the old default, not a choice. They stored
	 * retention_days along with it, which tells these sites apart. A site that
	 * ever linked an order had switched it on, so its off is a choice.
	 */
	public static function forget_old_order_default(): void {
		$stored = self::stored();
		if ( false === ( $stored['order_attribution'] ?? null ) && isset( $stored['retention_days'] ) && ! Schema::has_order_links() ) {
			unset( $stored['order_attribution'] );
			update_option( self::OPTION, $stored, true );
		}
	}

	/**
	 * Before 1.2.1 everything was off until an administrator turned it on. Sites
	 * that were connected then and never chose are marked here, and wait until the
	 * owner was told (see Features). Runs once per site, on the first load of 1.2.1
	 * or later, so before a new site can be connected.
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
		$start   = array_intersect_key( self::chosen() + self::defaults(), array_flip( self::choices() ) );
		$choices = array_map( static fn( $on ): bool => true === $on, $start );
		if ( ! Sales::woocommerce_active() ) {
			$choices = array_diff_key( $choices, self::DEFAULTS['sales'] );
		}
		return $choices;
	}

	/**
	 * Saves the given fields, and only those: a setting that was never chosen keeps following DEFAULTS.
	 *
	 * @param array<string,mixed> $input Fields to change. Choices must be booleans.
	 * @param string              $by    Where the owner answered: wordpress, app or email.
	 * @param int                 $at    When. 0 is now.
	 * @return array<string,mixed>|\WP_Error The saved settings.
	 */
	public static function update( array $input, string $by = 'wordpress', int $at = 0 ) {
		$changes = array();
		foreach ( self::choices() as $choice ) {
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
				$stored = array_merge( self::stored(), $changes );
				if ( isset( $changes['page_views'] ) || isset( $changes['sales'] ) ) {
					// The other one was still not chosen, so it is not stored as a choice.
					$stored = array_merge( self::chosen(), $changes );
				}
				update_option( self::OPTION, $stored, true );
				return self::get();
			}
		);
		if ( is_array( $saved ) ) {
			Features::answered( array_intersect_key( $changes, array_flip( self::choices() ) ), $by, $at ?: time() );
			$saved = self::get();
			if ( 'wordpress' === $by ) {
				Sender::send_soon(); // So the NitroSpark app shows the same.
			}
		}
		if ( is_array( $saved ) && ! self::raw_events_active() && Schema::is_current() ) {
			Queue::clear(); // Switched off: what was not sent yet is deleted.
		}
		return $saved ?? new \WP_Error( 'nitrospark_busy', __( 'The settings are being changed by another request. Please try again.', 'nitrospark' ), array( 'status' => 503 ) );
	}

	public static function clamp_retention( $value ): int {
		$days = is_numeric( $value ) ? (int) $value : 0;
		if ( $days <= 0 ) {
			$days = self::defaults()['retention_days'];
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
	 * True when visitor events are recorded. They replace the totals.
	 */
	public static function raw_events_active(): bool {
		return self::get()['raw_events'] && self::page_views_active();
	}

	/**
	 * True when NitroSpark may read sales totals.
	 */
	public static function sales_active(): bool {
		return self::get()['sales'] && self::is_connected();
	}

	/**
	 * True when orders are linked to visits. Needs its own choice plus
	 * both data sources it combines.
	 */
	public static function order_attribution_active(): bool {
		return self::get()['order_attribution'] && self::is_connected();
	}
}
