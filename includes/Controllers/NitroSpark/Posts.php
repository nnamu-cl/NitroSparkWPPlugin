<?php

namespace NitroSpark\Controllers\NitroSpark;

use NitroSpark\Core\Author;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Proxy controller for WordPress Posts REST endpoints.
 *
 * All methods forward requests to the real /wp/v2/posts endpoints via
 * internal REST dispatch — no HTTP round-trip, identical response format.
 */
class Posts {

	/**
	 * GET /nitrospark-actions/posts → GET /wp/v2/posts
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_all( \WP_REST_Request $request ): \WP_REST_Response {
		$internal = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$internal->set_query_params( $request->get_query_params() );

		return rest_do_request( $internal );
	}

	/**
	 * POST /nitrospark-actions/posts → POST /wp/v2/posts
	 *
	 * The article gets the author the site owner wants (see Core\Author) and
	 * the mark that tells NitroSpark's articles from others. The mark is saved
	 * with the post itself, so it is there even if another plugin fails later.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function create( \WP_REST_Request $request ): \WP_REST_Response {
		$internal = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$internal->set_body( $request->get_body() );
		$internal->set_header( 'Content-Type', 'application/json' );
		Author::fill_in( $internal );

		$mark = static function ( $post ) {
			if ( $post instanceof \stdClass ) {
				$post->meta_input = array( Author::MARK => 1 ) + (array) ( $post->meta_input ?? array() );
			}
			return $post;
		};
		add_filter( 'rest_pre_insert_post', $mark, 99 );
		try {
			return rest_do_request( $internal );
		} finally {
			remove_filter( 'rest_pre_insert_post', $mark, 99 );
		}
	}

	/**
	 * POST /nitrospark-actions/posts/{id} → POST /wp/v2/posts/{id}
	 *
	 * Never changes the author of an existing article.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		$id       = (int) $request->get_param( 'id' );
		$internal = new \WP_REST_Request( 'POST', "/wp/v2/posts/{$id}" );
		$internal->set_body( $request->get_body() );
		$internal->set_header( 'Content-Type', 'application/json' );
		unset( $internal['author'] );

		return rest_do_request( $internal );
	}

	/**
	 * POST /nitrospark-actions/posts/{id}/meta → POST /wp/v2/posts/{id}/meta
	 *
	 * Used by NitroSpark to update Elementor meta fields.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function update_meta( \WP_REST_Request $request ): \WP_REST_Response {
		$id       = (int) $request->get_param( 'id' );
		$internal = new \WP_REST_Request( 'POST', "/wp/v2/posts/{$id}/meta" );
		$internal->set_body( $request->get_body() );
		$internal->set_header( 'Content-Type', 'application/json' );

		return rest_do_request( $internal );
	}
}
