<?php

namespace NitroSpark\Controllers\NitroSpark;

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
 *   GET|POST admin/insights           fixed contract: page_views, sales, connected, version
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
		$saved = $this->save( $request, array( 'page_views', 'sales' ) );
		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $this->contract(), 200 );
	}

	public function get_all( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->all(), 200 );
	}

	public function update_all( \WP_REST_Request $request ) {
		$saved = $this->save( $request, array( 'page_views', 'sales', 'order_attribution', 'retention_days' ) );
		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $this->all(), 200 );
	}

	/** Saves the allowed fields that were sent, as JSON or as a form. */
	private function save( \WP_REST_Request $request, array $fields ) {
		$body = $request->get_json_params() ?: $request->get_body_params();
		return Settings::update( array_intersect_key( is_array( $body ) ? $body : array(), array_flip( $fields ) ) );
	}

	private function contract(): array {
		$settings = Settings::get();
		return array(
			'page_views' => $settings['page_views'],
			'sales'      => $settings['sales'],
			'connected'  => Settings::is_connected(),
			'version'    => NITROSPARK_VERSION,
		);
	}

	private function all(): array {
		return $this->contract() + Settings::get() + array( 'woocommerce_active' => Sales::woocommerce_active() );
	}
}
