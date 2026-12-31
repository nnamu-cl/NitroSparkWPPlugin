<?php

namespace NitroSpark\Controllers\NitroSpark;

use NitroSpark\Core\Author;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whose name new articles show. Administrators only, never the site key (see
 * InsightsSettings@permission).
 *
 *   GET|POST admin/author  { author } is a user id, or 0 for NitroSpark
 */
class AuthorSettings {

	public function get( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( Author::setting(), 200 );
	}

	public function update( \WP_REST_Request $request ) {
		$saved = Author::choose( $request->get_param( 'author' ) );
		return is_wp_error( $saved ) ? $saved : $this->get( $request );
	}
}
