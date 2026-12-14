<?php

namespace NitroSpark\Controllers\NitroSpark;

use NitroSpark\Insights\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Insights settings for the NitroSpark admin page. Called by the React admin
 * with the logged-in administrator's cookie and REST nonce, never by the
 * NitroSpark platform: only a site administrator can turn tracking on.
 */
class InsightsSettings {

	public function permission() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'nitrospark_forbidden', __( 'Only administrators can change NitroSpark Insights settings.', 'nitrospark' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( Settings::get() + array( 'connected' => Settings::is_connected() ), 200 );
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$saved = Settings::update( array_intersect_key( $body, array_flip( array( 'tracking_enabled', 'retention_days' ) ) ) );
		return new \WP_REST_Response( $saved + array( 'connected' => Settings::is_connected() ), 200 );
	}
}
