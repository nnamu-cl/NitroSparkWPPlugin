<?php

namespace NitroSpark\Controllers\NitroSpark;

use NitroSpark\Insights\Features;
use NitroSpark\Insights\Sales;
use NitroSpark\Insights\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site owner's data choices. Only an administrator (manage_options) can
 * read or change them, signed in to wp-admin or with an application password.
 * The NitroSpark site key is not accepted here, so NitroSpark can never turn
 * a choice on by itself.
 *
 *   GET|POST admin/insights           fixed contract: every switch of Settings::DEFAULTS,
 *                                     connected, version
 *   GET|POST admin/insights/settings  the same stored settings plus the extras
 *                                     shown on the NitroSpark admin page
 */
class InsightsSettings {

	/** Also guards admin/connect. */
	public function permission() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'nitrospark_forbidden', __( 'Only administrators can view or change the NitroSpark settings.', 'nitrospark' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->contract(), 200 );
	}

	public function update( \WP_REST_Request $request ) {
		$saved = $this->save( $request, Settings::choices() );
		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $this->contract(), 200 );
	}

	public function get_all( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->all(), 200 );
	}

	public function update_all( \WP_REST_Request $request ) {
		$saved = $this->save( $request, array_merge( Settings::choices(), array( 'retention_days' ) ) );
		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $this->all(), 200 );
	}

	/** Saves the allowed fields that were sent, as JSON or as a form. */
	private function save( \WP_REST_Request $request, array $fields ) {
		$body = $request->get_json_params() ?: $request->get_body_params();
		return Settings::update( array_intersect_key( is_array( $body ) ? $body : array(), array_flip( $fields ) ) );
	}

	private function contract(): array {
		return array_intersect_key( Settings::get(), array_flip( Settings::choices() ) ) + array(
			'connected' => Settings::is_connected(),
			'version'   => NITROSPARK_VERSION,
		);
	}

	private function on_from_app( string $key ): string {
		$answer = Features::last_answer( $key );
		return 'app' === $answer['by'] && Settings::get()[ $key ] ? (string) wp_date( get_option( 'date_format' ), $answer['at'] ) : '';
	}

	private function all(): array {
		return $this->contract() + Settings::get() + array(
			'woocommerce_active' => Sales::woocommerce_active(),
			'features'           => Features::all(),
			'groups'             => Features::groups(),
			// Feature => the day it starts by itself, empty when the owner was not told yet.
			'starting'           => (object) array_map( static fn( int $time ): string => $time ? wp_date( get_option( 'date_format' ), $time ) : '', Features::announced() ),
			// Feature => the day it was switched on in the NitroSpark app.
			'on_from_app'        => (object) array_filter( array_map( array( $this, 'on_from_app' ), array_combine( Settings::choices(), Settings::choices() ) ) ),
		);
	}
}
