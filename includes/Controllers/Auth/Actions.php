<?php

namespace NitroSpark\Controllers\Auth;

use NitroSpark\Core\ServiceUser;
use NitroSpark\Insights\Features;
use NitroSpark\Insights\Schema;
use NitroSpark\Insights\Sender;
use NitroSpark\Insights\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the site key NitroSpark issued, which connects the site.
 *
 *   POST callback       ends the connect flow that starts in the WordPress admin
 *   POST admin/connect  an administrator connects the site directly
 *
 * callback: NitroSpark's server POSTs here after a site administrator connects
 * the site from the WordPress admin. The request is server-to-server, so cookie
 * and nonce authentication do not apply. Instead, the route's permission
 * callback requires a single-use, short-lived state token that is only
 * created when an administrator opens the NitroSpark admin page.
 *
 * admin/connect: the route requires manage_options, from a signed-in
 * administrator or an administrator's application password.
 */
class Actions {

	/**
	 * Maximum accepted length of the auth key issued by NitroSpark.
	 */
	private const MAX_KEY_LENGTH = 512;

	/**
	 * Logs a message when WP_DEBUG is enabled. No-op otherwise.
	 *
	 * @param string $message Message to log.
	 */
	private function log( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[NitroSpark] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Returns the transient key for a state token.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return string Empty string when the request carries no usable state token.
	 */
	private function state_transient_key( \WP_REST_Request $request ): string {
		$state = (string) $request->get_param( 'state' );

		// Tokens are 32 lowercase hex characters (see Admin\Assets::get_connect_url()).
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $state ) ) {
			return '';
		}

		return 'nitrospark_connect_state_' . $state;
	}

	/**
	 * Permission callback for the auth callback route.
	 *
	 * Allows the request only when it carries a valid, unexpired state token
	 * that was issued to a user who can still manage the site.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return true|\WP_Error
	 */
	public function permission( \WP_REST_Request $request ) {
		$transient_key = $this->state_transient_key( $request );
		$user_id       = '' !== $transient_key ? (int) get_transient( $transient_key ) : 0;

		if ( ! $user_id || ! user_can( $user_id, 'manage_options' ) ) {
			$this->log( 'Auth callback rejected: invalid or expired state token.' );
			return new \WP_Error(
				'nitrospark_invalid_state',
				__( 'Invalid or expired state token.', 'nitrospark' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Receives the auth_key from NitroSpark and saves it to WP options.
	 *
	 * Expected POST body (JSON):
	 *   auth_key  the key NitroSpark issued for this site
	 *   state     the token originally sent in the connect URL
	 *   the switches in Settings::DEFAULTS  optional, what the
	 *             administrator allowed on the approval screen (true or false).
	 *             A new site starts with the defaults for the rest (see Settings),
	 *             and waits with those the screen did not know (see Features).
	 *
	 * The state token has already been validated by permission().
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function callback( \WP_REST_Request $request ) {
		$transient_key = $this->state_transient_key( $request );
		$user_id       = (int) get_transient( $transient_key );

		// Single use: delete the token before doing anything else.
		delete_transient( $transient_key );

		$auth_key = $this->valid_key( $request->get_param( 'auth_key' ) );
		if ( is_wp_error( $auth_key ) ) {
			return $auth_key;
		}

		$is_new = ! Settings::is_connected();

		// The token is used up, so if the lock takes too long, go on without it.
		$save  = fn() => $this->save( $auth_key, $user_id );
		$saved = $this->locked( $save ) ?? $save();

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		// The site is connected from here on, whatever happens to the choices.
		// They can be changed on the NitroSpark admin page.
		$choices = $this->choices( $request->get_json_params() ?: $request->get_body_params() );
		if ( $is_new ) {
			Features::site_connected( array_keys( $choices ) );
		}
		$applied = Settings::update( $choices );
		if ( is_wp_error( $applied ) ) {
			$this->log( 'Connected, but the data choices were not saved: ' . $applied->get_error_message() );
			if ( 'nitrospark_invalid_choice' === $applied->get_error_code() ) {
				// The administrator answered, but the answer cannot be read. It may have been no.
				Settings::update( array_fill_keys( array_keys( $choices ), false ) );
			}
			$applied = Settings::get();
		}
		$this->start();

		return new \WP_REST_Response(
			array(
				'success'    => true,
				'page_views' => $applied['page_views'],
				'sales'      => $applied['sales'],
				'raw_events' => $applied['raw_events'],
			),
			200
		);
	}

	/**
	 * Connects the site for the administrator who sent the request.
	 *
	 * Expected POST body:
	 *   auth_key  the key NitroSpark issued for this site
	 *   replace   optional, true to replace a different key that is stored
	 *   the switches in Settings::DEFAULTS  optional, as in callback()
	 *
	 * Neither the answer nor an error ever contains a key.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function connect( \WP_REST_Request $request ) {
		// Only from the body: a key in the address would end up in server logs.
		$body     = $request->get_json_params() ?: $request->get_body_params();
		$auth_key = $this->valid_key( $body['auth_key'] ?? '' );
		if ( is_wp_error( $auth_key ) ) {
			return $auth_key;
		}

		// Refused before the site is connected, so a no is never lost.
		$choices = $this->choices( $body );
		foreach ( $choices as $choice ) {
			if ( ! rest_is_boolean( $choice ) ) {
				return new \WP_Error(
					'nitrospark_invalid_choice',
					__( 'The data choices must be true or false.', 'nitrospark' ),
					array( 'status' => 400 )
				);
			}
		}

		// Anything that is not clearly true does not replace a key.
		$replace = $body['replace'] ?? false;
		$replace = rest_is_boolean( $replace ) && rest_sanitize_boolean( $replace );

		$is_new = ! Settings::is_connected();
		$saved  = $this->locked(
			function () use ( $auth_key, $replace ) {
				$stored = (string) get_option( 'nitrospark_auth_key', '' );
				if ( '' !== $stored && hash_equals( $stored, $auth_key ) ) {
					return true;
				}
				if ( '' !== $stored && ! $replace ) {
					return new \WP_Error(
						'nitrospark_already_connected',
						__( 'This site is already connected to NitroSpark with a different key.', 'nitrospark' ),
						array( 'status' => 409 )
					);
				}
				return $this->save( $auth_key, get_current_user_id() );
			}
		);

		if ( null === $saved ) {
			return new \WP_Error(
				'nitrospark_busy',
				__( 'The site is being connected by another request. Please try again.', 'nitrospark' ),
				array( 'status' => 503 )
			);
		}
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( $is_new ) {
			Features::site_connected( array_keys( $choices ) );
		}

		$applied = Settings::update( $choices );
		if ( is_wp_error( $applied ) ) {
			// The same request can be sent again: the key is stored by now, so only the choices are saved.
			return $applied;
		}
		$this->start();

		return new \WP_REST_Response(
			array(
				'connected' => true,
				'version'   => NITROSPARK_VERSION,
			),
			200
		);
	}

	/**
	 * The choices the request answers.
	 *
	 * @param mixed $body Body of the request.
	 * @return array<string,mixed>
	 */
	private function choices( $body ): array {
		return array_intersect_key( is_array( $body ) ? $body : array(), array_flip( Settings::choices() ) );
	}

	/** Creates the tables of a site that starts counting. If it fails, page loads try again. */
	private function start(): void {
		Sender::send_soon(); // Tells NitroSpark that the site is ready.
		if ( Settings::get()['page_views'] && ! Schema::install() ) {
			$this->log( 'Connected, but the tables for article views could not be created.' );
		}
	}

	/**
	 * Checks an auth_key the way it was sent.
	 *
	 * @param mixed $value Value from the request.
	 * @return string|\WP_Error The key to store.
	 */
	private function valid_key( $value ) {
		$auth_key = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';

		if ( '' === $auth_key || strlen( $auth_key ) > self::MAX_KEY_LENGTH ) {
			$this->log( 'Auth key rejected: missing or malformed.' );
			return new \WP_Error(
				'nitrospark_invalid_key',
				__( 'Missing or malformed auth_key.', 'nitrospark' ),
				array( 'status' => 400 )
			);
		}

		return $auth_key;
	}

	/**
	 * Runs $work while no other request connects the site or creates the
	 * publisher account (Controllers\NitroSpark\Auth uses the same lock), so
	 * requests that arrive together leave one account and one key.
	 *
	 * @param callable $work Must not return null.
	 * @return mixed The result of $work, or null when the lock took too long.
	 */
	private function locked( callable $work ) {
		return Schema::locked(
			'nitrospark_su_',
			'nitrospark_auth_key',
			static function () use ( $work ) {
				wp_cache_delete( ServiceUser::OPTION, 'options' );
				return $work();
			}
		);
	}

	/**
	 * Creates the publisher account and stores the key.
	 *
	 * @param string $auth_key Key that passed valid_key().
	 * @param int    $user_id  The administrator who approved the connection.
	 * @return true|\WP_Error
	 */
	private function save( string $auth_key, int $user_id ) {
		// NitroSpark requests run as a dedicated, least-privilege publisher
		// account, never as the administrator who approved the connection.
		$service_user = ServiceUser::ensure();
		if ( is_wp_error( $service_user ) ) {
			$this->log( 'Could not create the NitroSpark publisher account: ' . $service_user->get_error_message() );
			return new \WP_Error(
				'nitrospark_service_user_failed',
				__( 'Could not create the NitroSpark publisher account.', 'nitrospark' ),
				array( 'status' => 500 )
			);
		}

		// Persist the auth key site-wide. Not autoloaded: the key is only
		// needed on NitroSpark REST requests and the admin page.
		update_option( 'nitrospark_auth_key', $auth_key, false );
		update_option( 'nitrospark_connected_by', $user_id, false );

		$this->log( 'Auth key saved; connection approved by user ' . $user_id . '.' );
		return true;
	}
}
