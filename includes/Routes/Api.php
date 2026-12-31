<?php
/**
 * NitroSpark Routes
 *
 * Defines and registers custom API routes for the NitroSpark using the Haruncpi\WpApi library.
 *
 * @package NitroSpark\Routes
 */

namespace NitroSpark\Routes;

use NitroSpark\Libs\API\Route;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

Route::prefix(
	NITROSPARK_ROUTE_PREFIX,
	function ( Route $route ) {

		// NitroSpark auth callback. Called server-to-server by NitroSpark with
		// { auth_key, state } after an administrator connects the site. The
		// permission callback requires a valid single-use state token.
		$route->post(
			'/callback',
			'\NitroSpark\Controllers\Auth\Actions@callback',
			'\NitroSpark\Controllers\Auth\Actions@permission'
		);

		// Connects the site with { auth_key, replace }. Administrators only.
		$route->post(
			'/admin/connect',
			'\NitroSpark\Controllers\Auth\Actions@connect',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);

		// The site owner's data choices. Administrators only, never the site key.
		$route->get(
			'/admin/insights',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@get',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);
		$route->post(
			'/admin/insights',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@update',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);
		$route->get(
			'/admin/insights/settings',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@get_all',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);
		$route->post(
			'/admin/insights/settings',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@update_all',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);

		// Whose name new articles show. Administrators only, never the site key.
		$route->get(
			'/admin/author',
			'\NitroSpark\Controllers\NitroSpark\AuthorSettings@get',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);
		$route->post(
			'/admin/author',
			'\NitroSpark\Controllers\NitroSpark\AuthorSettings@update',
			'\NitroSpark\Controllers\NitroSpark\InsightsSettings@permission'
		);

		// Allow hooks to add more custom API routes.
		do_action( 'nitrospark_api', $route );
	}
);

// NitroSpark proxy routes — every route requires a valid X-NitroSpark-Key
// header (see Controllers\NitroSpark\Auth@permission).
Route::prefix(
	NITROSPARK_ROUTE_PREFIX,
	function ( Route $route ) {

		// Posts.
		$route->get( '/actions/posts', '\NitroSpark\Controllers\NitroSpark\Posts@get_all' );
		$route->post( '/actions/posts', '\NitroSpark\Controllers\NitroSpark\Posts@create' );
		$route->post( '/actions/posts/{id}', '\NitroSpark\Controllers\NitroSpark\Posts@update' );
		$route->post( '/actions/posts/{id}/meta', '\NitroSpark\Controllers\NitroSpark\Posts@update_meta' );

		// Media.
		$route->get( '/actions/media', '\NitroSpark\Controllers\NitroSpark\Media@get_all' );
		$route->get( '/actions/media/{id}', '\NitroSpark\Controllers\NitroSpark\Media@get_one' );
		$route->post( '/actions/media', '\NitroSpark\Controllers\NitroSpark\Media@upload' );

		// Categories & pages.
		$route->get( '/actions/categories', '\NitroSpark\Controllers\NitroSpark\Taxonomy@get_categories' );
		$route->get( '/actions/pages', '\NitroSpark\Controllers\NitroSpark\Taxonomy@get_pages' );

		// WooCommerce (returns 503 when WooCommerce is not active).
		$route->get( '/actions/wc/products', '\NitroSpark\Controllers\NitroSpark\WooCommerce@get_products' );
		$route->get( '/actions/wc/products/categories', '\NitroSpark\Controllers\NitroSpark\WooCommerce@get_product_categories' );

		// Insights: aggregate sales and traffic data (no personal data). Each
		// one also needs the site owner's own choice, see InsightsSettings.
		// The beacon endpoint the tracker posts to is registered separately
		// in Insights\Tracker, because anonymous visitors call it.
		$route->get( '/insights/status', '\NitroSpark\Controllers\NitroSpark\Insights@status' );
		$route->get( '/insights/sales', '\NitroSpark\Controllers\NitroSpark\Insights@sales' );
		$route->get( '/insights/traffic', '\NitroSpark\Controllers\NitroSpark\Insights@traffic' );
	}
)->auth( '\NitroSpark\Controllers\NitroSpark\Auth@permission' );
