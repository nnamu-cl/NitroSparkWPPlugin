<?php

namespace NitroSpark\Controllers\NitroSpark;

use NitroSpark\Insights\Sales;
use NitroSpark\Insights\Settings;
use NitroSpark\Insights\Traffic;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * NitroSpark Insights REST endpoints (plugin-connected sites only).
 *
 * Platform routes (X-NitroSpark-Key, see Auth@permission):
 *   GET insights/status    feature availability and settings
 *   GET insights/sales     WooCommerce sales aggregates
 *   GET insights/traffic   page view aggregates from the opt-in tracker
 *
 * Query params for sales/traffic:
 *   after, before  Y-m-d in the site timezone, inclusive (default: last 30 days)
 *   interval       day | week | month (default day)
 *   limit          size of top lists, 1..100 (default 10)
 *   refresh        1 to skip the short result cache
 *
 * Every response is aggregate data. No customer or visitor personal data.
 */
class Insights {

	public const SCHEMA_VERSION = 1;
	private const MAX_RANGE_DAYS = 366;
	private const CACHE_SECONDS  = 10 * MINUTE_IN_SECONDS;

	public function status( \WP_REST_Request $request ): \WP_REST_Response {
		$settings = Settings::get();
		return new \WP_REST_Response(
			array(
				'schema'             => self::SCHEMA_VERSION,
				'plugin_version'     => NITROSPARK_VERSION,
				'woocommerce_active' => Sales::woocommerce_active(),
				'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
				'tracking_enabled'   => $settings['tracking_enabled'],
				'retention_days'     => $settings['retention_days'],
				'timezone'           => wp_timezone_string(),
				'currency'           => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
			),
			200
		);
	}

	public function sales( \WP_REST_Request $request ) {
		if ( ! Sales::woocommerce_active() ) {
			return new \WP_Error( 'nitrospark_no_woocommerce', 'WooCommerce is not active.', array( 'status' => 503 ) );
		}
		$params = $this->parse_params( $request );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		$source = (string) $request->get_param( 'source' );
		$source = in_array( $source, array( 'auto', 'lookup', 'orders' ), true ) ? $source : 'auto';

		return $this->cached(
			'sales',
			$params + array( 'source' => $source ),
			(bool) $request->get_param( 'refresh' ),
			fn() => Sales::report( $params['after'], $params['before'], $params['interval'], $params['limit'], $source ) + array(
				'currency' => get_woocommerce_currency(),
			)
		);
	}

	public function traffic( \WP_REST_Request $request ) {
		$params = $this->parse_params( $request );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		return $this->cached(
			'traffic',
			$params,
			(bool) $request->get_param( 'refresh' ),
			fn() => Traffic::report( $params['after'], $params['before'], $params['interval'], $params['limit'] ) + array(
				'tracking_enabled' => Settings::get()['tracking_enabled'],
				'visitors_note'    => 'Visitor ids reset daily, so multi-day visitor totals are a sum of daily unique visitors.',
			)
		);
	}

	/**
	 * @return array{after:string,before:string,interval:string,limit:int}|\WP_Error
	 */
	private function parse_params( \WP_REST_Request $request ) {
		$tz     = wp_timezone();
		$today  = new \DateTimeImmutable( 'today', $tz );
		$before = $this->parse_date( $request->get_param( 'before' ), $today, $tz );
		$after  = $this->parse_date( $request->get_param( 'after' ), $before ? $before->modify( '-29 days' ) : null, $tz );

		if ( ! $after || ! $before ) {
			return new \WP_Error( 'nitrospark_bad_date', 'after and before must be dates in Y-m-d format.', array( 'status' => 400 ) );
		}
		if ( $after > $before ) {
			return new \WP_Error( 'nitrospark_bad_range', 'after must be on or before before.', array( 'status' => 400 ) );
		}
		if ( (int) $after->diff( $before )->days + 1 > self::MAX_RANGE_DAYS ) {
			return new \WP_Error( 'nitrospark_range_too_long', 'The date range can be at most 366 days.', array( 'status' => 400 ) );
		}

		$interval = (string) ( $request->get_param( 'interval' ) ?? 'day' );
		if ( ! in_array( $interval, array( 'day', 'week', 'month' ), true ) ) {
			return new \WP_Error( 'nitrospark_bad_interval', 'interval must be day, week or month.', array( 'status' => 400 ) );
		}

		$limit = (int) ( $request->get_param( 'limit' ) ?? 10 );

		return array(
			'after'    => $after->format( 'Y-m-d' ),
			'before'   => $before->format( 'Y-m-d' ),
			'interval' => $interval,
			'limit'    => max( 1, min( 100, $limit ) ),
		);
	}

	private function parse_date( $value, ?\DateTimeImmutable $default, \DateTimeZone $tz ): ?\DateTimeImmutable {
		if ( null === $value || '' === $value ) {
			return $default;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );
		return ( $date && $date->format( 'Y-m-d' ) === $value ) ? $date : null;
	}

	/**
	 * Wraps a report in the common envelope and a short transient cache.
	 */
	private function cached( string $kind, array $params, bool $refresh, callable $build ): \WP_REST_Response {
		$key = 'nitrospark_ins_' . $kind . '_' . md5( wp_json_encode( $params ) );
		$hit = $refresh ? false : get_transient( $key );

		if ( false === $hit ) {
			$hit = array(
				'schema'       => self::SCHEMA_VERSION,
				'kind'         => $kind,
				'range'        => array(
					'after'  => $params['after'],
					'before' => $params['before'],
				),
				'interval'     => $params['interval'],
				'timezone'     => wp_timezone_string(),
				'generated_at' => gmdate( 'c' ),
			) + $build();
			set_transient( $key, $hit, self::CACHE_SECONDS );
		}

		return new \WP_REST_Response( $hit, 200 );
	}
}
