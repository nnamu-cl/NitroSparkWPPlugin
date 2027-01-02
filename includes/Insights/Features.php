<?php
/**
 * The data features an owner is told about.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every feature that reads or records data, with its name, text and the version
 * it came with. How it starts is in Settings::DEFAULTS. A new feature is one
 * entry here and one line there.
 *
 * On a site that is already connected, a new feature does not start with the
 * update. It waits until the owner was told (the notice in WordPress or an email
 * from NitroSpark) and WAIT has passed. Until then the site works as before.
 * A choice the owner made always wins.
 *
 * Features come in the groups of Settings::DEFAULTS. Where the owner switched off
 * future_<group>, a later feature of that group is held: it stays off until the
 * owner switches it on.
 */
class Features {

	/** Time between telling the owner and starting. */
	public const WAIT = 7 * DAY_IN_SECONDS;

	/**
	 * seen:    version the site was prepared for
	 * waiting: feature => time the owner was told, or 0
	 * held:    features that stay off because of future_<group>
	 * answers: setting => { at, by } of the owner's last answer
	 */
	public const OPTION = 'nitrospark_data_features';

	/** Feature => the version it came with, or started on with. */
	private const SINCE = array(
		'page_views'        => '1.1.0',
		'sales'             => '1.1.0',
		'raw_events'        => '1.3.0',
		'order_attribution' => '1.3.0',
	);

	/** A feature that cannot work when one of these was switched off. */
	private const NEEDS = array(
		'raw_events'        => array( 'page_views' ),
		'order_attribution' => array( 'page_views', 'sales' ),
	);

	/** Only offered when there is a shop. */
	private const SHOP_ONLY = array( 'sales', 'order_attribution' );

	/**
	 * What an owner reads about each feature.
	 *
	 * @return array<string,array{name:string,text:string,group:string,since:string,default:bool}>
	 */
	public static function all(): array {
		$texts = array(
			'page_views'        => array(
				__( 'Count article views', 'nitrospark' ),
				__( 'Totals per page, without cookies.', 'nitrospark' ),
			),
			'sales'             => array(
				__( 'Share shop sales totals', 'nitrospark' ),
				__( 'WooCommerce revenue, order counts and top products. No customer details.', 'nitrospark' ),
			),
			'raw_events'        => array(
				__( 'Record visitor events', 'nitrospark' ),
				__( 'Single page views with time on page, scroll depth, link clicks, device, source and a shortened IP address. Sent to NitroSpark, then deleted here.', 'nitrospark' ),
			),
			'order_attribution' => array(
				__( 'Link orders to visits', 'nitrospark' ),
				__( 'Shows which pages and sources lead to orders: products, quantities and the order total. No customer details.', 'nitrospark' ),
			),
		);

		$features = array();
		foreach ( self::SINCE as $key => $since ) {
			$features[ $key ] = array(
				'name'    => $texts[ $key ][0],
				'text'    => $texts[ $key ][1],
				'group'   => Settings::group_of( $key ),
				'since'   => $since,
				'default' => Settings::defaults()[ $key ],
			);
		}
		return $features;
	}

	/** @return array<string,array{name:string,future:string}> The groups, with the text of their future_ switch. */
	public static function groups(): array {
		return array(
			'activity' => array(
				'name'   => __( 'Visitor activity and article performance', 'nitrospark' ),
				'future' => __( 'New features of this kind start by themselves. You are always told a week before.', 'nitrospark' ),
			),
			'sales'    => array(
				'name'   => __( 'Sales', 'nitrospark' ),
				'future' => __( 'New features of this kind start by themselves. You are always told a week before.', 'nitrospark' ),
			),
		);
	}

	/** Whether this site could use the feature: a shop where one is needed, and nothing it needs was switched off. */
	public static function is_possible( string $key ): bool {
		if ( in_array( $key, self::SHOP_ONLY, true ) && ! Sales::woocommerce_active() ) {
			return false;
		}
		$chosen = Settings::chosen();
		foreach ( self::NEEDS[ $key ] ?? array() as $needed ) {
			if ( false === ( $chosen[ $needed ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Runs on every load and does its work once per version with new features:
	 * notes which ones have to wait on a site that is already connected.
	 */
	public static function prepare(): void {
		if ( self::is_prepared() ) {
			return;
		}
		Schema::locked(
			'nitrospark_ftr_',
			self::OPTION,
			static function (): bool {
				if ( self::is_prepared() ) {
					return true; // Another request finished while this one waited.
				}
				$state = self::state();
				if ( Settings::is_connected() ) {
					Settings::forget_old_order_default();
					foreach ( self::new_for_this_site( $state['seen'] ) as $key ) {
						if ( self::future_is_off( $key ) ) {
							$state['held'][] = $key;
						} else {
							$state['waiting'] += array( $key => 0 );
						}
					}
				}
				$state['seen'] = self::latest();
				update_option( self::OPTION, $state, true );
				return true;
			}
		);
	}

	/**
	 * Nobody has to wait for a feature that was named when the site was connected.
	 * One that was not named (an older approval screen) waits like on any other site.
	 *
	 * @param string[] $named Features the administrator answered.
	 */
	public static function site_connected( array $named ): void {
		$unnamed = array_diff( self::new_for_this_site( '1.2.1' ), $named );
		self::change(
			static function ( array $state ) use ( $unnamed ): array {
				$state['waiting'] += array_fill_keys( $unnamed, 0 );
				return $state;
			}
		);
	}

	/**
	 * Notes when and where the owner answered. Saying no to future features also
	 * holds those of the group that have not started yet.
	 *
	 * @param array<string,bool> $answers Setting => on or off.
	 */
	public static function answered( array $answers, string $by, int $at ): void {
		if ( ! $answers ) {
			return;
		}
		self::change(
			static function ( array $state ) use ( $answers, $by, $at ): array {
				foreach ( $answers as $key => $on ) {
					$state['answers'][ $key ] = array(
						'at' => $at,
						'by' => $by,
					);
				}
				foreach ( array_keys( $state['waiting'] ) as $key ) {
					if ( false === ( $answers[ 'future_' . Settings::group_of( $key ) ] ?? null ) && self::is_waiting( $key ) ) {
						unset( $state['waiting'][ $key ] );
						$state['held'][] = $key;
					}
				}
				return $state;
			}
		);
	}

	/** @return array{at:int,by:string} The owner's last answer about a setting; at is 0 without one. */
	public static function last_answer( string $key ): array {
		return self::state()['answers'][ $key ] ?? array(
			'at' => 0,
			'by' => '',
		);
	}

	/** Whether the feature is off although the owner did not switch it off. */
	public static function is_kept_back( string $key ): bool {
		return isset( self::SINCE[ $key ] ) && ( self::is_held( $key ) || self::is_waiting( $key ) );
	}

	public static function is_held( string $key ): bool {
		return in_array( $key, self::state()['held'], true );
	}

	private static function future_is_off( string $key ): bool {
		return false === ( Settings::chosen()[ 'future_' . Settings::group_of( $key ) ] ?? null );
	}

	/** Whether the feature has not started yet on this site. */
	public static function is_waiting( string $key ): bool {
		if ( ! self::is_prepared() ) {
			return Settings::is_connected(); // Never start anything before prepare() has looked at the site.
		}
		$told = self::state()['waiting'][ $key ] ?? null;
		return null !== $told && ( 0 === $told || time() < $told + self::WAIT );
	}

	/**
	 * Features to tell the owner about, with the time each one starts (0: not told yet).
	 *
	 * @return array<string,int>
	 */
	public static function announced(): array {
		$chosen = Settings::chosen();
		$list   = array();
		foreach ( self::state()['waiting'] as $key => $told ) {
			if ( isset( self::SINCE[ $key ] ) && Settings::defaults()[ $key ] && ! self::is_held( $key ) && ! isset( $chosen[ $key ] ) && self::is_possible( $key ) ) {
				$list[ $key ] = $told ? $told + self::WAIT : 0;
			}
		}
		return $list;
	}

	/**
	 * The owner was told. Counts once: telling again does not move the date.
	 *
	 * @param string[] $keys Features the owner was told about.
	 * @param int      $at   When. 0 is now.
	 * @return int When the last of them starts, 0 if none of them is waiting.
	 */
	public static function told( array $keys, int $at = 0 ): int {
		$keys = array_intersect( $keys, array_keys( self::announced() ) );
		$at   = $at > 0 ? min( $at, time() ) : time();
		self::change(
			static function ( array $state ) use ( $keys, $at ): array {
				foreach ( $keys as $key ) {
					$state['waiting'][ $key ] = $state['waiting'][ $key ] ?: $at;
				}
				return $state;
			}
		);
		return max( array_merge( array( 0 ), array_values( array_intersect_key( self::announced(), array_flip( $keys ) ) ) ) );
	}

	private static function change( callable $work ): void {
		Schema::locked(
			'nitrospark_ftr_',
			self::OPTION,
			static function () use ( $work ): bool {
				$state   = self::state();
				$changed = $work( $state );
				if ( $changed !== $state ) {
					$changed['held'] = array_values( array_unique( $changed['held'] ) );
					update_option( self::OPTION, $changed, true );
				}
				return true;
			}
		);
	}

	/**
	 * Features that start on by default, came after $seen, and were never chosen here.
	 * Also those 1.2.1 or older kept off without asking.
	 *
	 * @return string[]
	 */
	private static function new_for_this_site( string $seen ): array {
		$chosen = Settings::chosen();
		$new    = array();
		foreach ( self::SINCE as $key => $since ) {
			$is_new = version_compare( $since, $seen, '>' ) || Settings::was_kept_off( $key );
			if ( $is_new && Settings::defaults()[ $key ] && ! isset( $chosen[ $key ] ) ) {
				$new[] = $key;
			}
		}
		return $new;
	}

	private static function latest(): string {
		$versions = array_values( self::SINCE );
		usort( $versions, 'version_compare' );
		return end( $versions );
	}

	private static function is_prepared(): bool {
		return self::state()['seen'] === self::latest();
	}

	/** @return array{seen:string,waiting:array<string,int>,held:string[],answers:array<string,array{at:int,by:string}>} */
	private static function state(): array {
		$state = get_option( self::OPTION );
		$state = is_array( $state ) ? $state : array();
		return array(
			'seen'    => (string) ( $state['seen'] ?? '1.2.1' ),
			'waiting' => array_map( 'intval', (array) ( $state['waiting'] ?? array() ) ),
			'held'    => array_values( (array) ( $state['held'] ?? array() ) ),
			'answers' => (array) ( $state['answers'] ?? array() ),
		);
	}
}
