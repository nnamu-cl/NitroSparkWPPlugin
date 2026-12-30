<?php

namespace NitroSpark\Controllers\NitroSpark;

use NitroSpark\Core\ServiceUser;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Permission check for all NitroSpark content routes.
 *
 * These routes are called server-to-server by the NitroSpark platform,
 * never by a browser, so cookie/nonce authentication does not apply.
 * Instead, every request must carry the site-specific secret key that
 * was issued to this site during the admin-initiated connect flow
 * (see \NitroSpark\Controllers\Auth\Actions::callback()).
 */
class Auth {

	/**
	 * Validates the X-NitroSpark-Key request header against the stored
	 * auth key, then runs the request as the dedicated NitroSpark service
	 * user (never as an administrator). That user's role only allows
	 * writing posts and uploading media, so WordPress core capability checks
	 * limit every request to content work. Requests without a valid key are
	 * rejected before any route callback runs.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return true|\WP_Error
	 */
	public function permission( \WP_REST_Request $request ) {
		$stored_key   = (string) get_option( 'nitrospark_auth_key', '' );
		$provided_key = (string) $request->get_header( 'X-NitroSpark-Key' );

		if ( '' === $stored_key || '' === $provided_key || ! hash_equals( $stored_key, $provided_key ) ) {
			return new \WP_Error(
				'nitrospark_unauthorized',
				__( 'Invalid or missing NitroSpark authentication key.', 'nitrospark' ),
				array( 'status' => 401 )
			);
		}

		$user = ServiceUser::get();

		// Sites connected before 1.0.1 have a valid key but no publisher account,
		// because it was only created in the connect callback. Create it on the
		// first authenticated request instead of forcing every site to reconnect.
		// Only when the account is missing entirely: a changed or elevated account
		// is still refused below.
		if ( ! $user && ! get_user_by( 'id', (int) get_option( ServiceUser::OPTION, 0 ) ) ) {
			$user = $this->create_missing_service_user();
		}

		if ( ! $user ) {
			return new \WP_Error(
				'nitrospark_no_user',
				__( 'The NitroSpark publisher account is missing or has been changed. Please reconnect the site.', 'nitrospark' ),
				array( 'status' => 403 )
			);
		}

		// Run as the restricted NitroSpark publisher so core REST capability
		// checks (edit_posts, upload_files, ...) apply to everything we dispatch.
		wp_set_current_user( $user->ID );

		return true;
	}

	/**
	 * Creates the publisher account when it is missing, once.
	 *
	 * The platform can send several requests at the same moment, so a
	 * database lock makes sure only one of them creates the account. The
	 * others wait, then use the account the first one created.
	 *
	 * @return \WP_User|null The publisher account, or null if it could not be created.
	 */
	private function create_missing_service_user(): ?\WP_User {
		global $wpdb;

		// GET_LOCK is server wide, so the name is unique to this site's tables.
		$lock = 'nitrospark_su_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix );

		$suppress = $wpdb->suppress_errors( true );
		$locked   = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		$wpdb->suppress_errors( $suppress );

		// Another request may have created the account while this one waited,
		// so read the option from the database rather than this request's cache.
		wp_cache_delete( ServiceUser::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( ! get_user_by( 'id', (int) get_option( ServiceUser::OPTION, 0 ) ) ) {
			ServiceUser::ensure();
		}

		if ( $locked ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		return ServiceUser::get();
	}
}
