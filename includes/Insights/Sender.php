<?php
/**
 * Sends visitor events to NitroSpark.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every 12 hours, at a time of its own that is drawn once, a connected site
 * sends its events and its data settings to NITROSPARK_API_URL over https. The
 * answer names the events that were stored, and only those are deleted here.
 * Without an answer everything stays and is sent again later.
 *
 * The request and the answer are signed with the site key, which itself is
 * never sent. The answer can also carry what the owner changed outside
 * WordPress: NitroSpark can switch a feature off, but on only with the owner's
 * approval (see OwnerApproval).
 *
 * Runs in WP-Cron, never while a page is being made.
 */
class Sender {

	public const CRON_HOOK  = 'nitrospark_send_events';
	public const AGAIN_HOOK = 'nitrospark_send_again';

	/** { failures, paused_until, last_ok_at, last_error } */
	public const OPTION = 'nitrospark_sending';

	private const BATCH       = 500;
	private const TIMEOUT     = 10;
	private const MAX_SECONDS = 20;

	/** Pauses after failures in a row. The last one repeats. */
	private const PAUSES = array( 10 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 2 * HOUR_IN_SECONDS, 4 * HOUR_IN_SECONDS, 8 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS );

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run' ) );
		add_action( self::AGAIN_HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	/** Draws the site's own time once. WordPress keeps it from then on. */
	public static function ensure_scheduled(): void {
		if ( Settings::is_connected() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + wp_rand( 0, 12 * HOUR_IN_SECONDS - 1 ), 'twicedaily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::AGAIN_HOOK );
	}

	/** Sends with the next run of WP-Cron, unless the last try failed just now. */
	public static function send_soon(): void {
		if ( Settings::is_connected() && self::state()['paused_until'] <= time() && ! wp_next_scheduled( self::AGAIN_HOOK ) ) {
			wp_schedule_single_event( time(), self::AGAIN_HOOK );
		}
	}

	/**
	 * For sites where WP-Cron does not run: called for a visitor event, and when
	 * sending is an hour late, sends after the answer to the browser has gone out.
	 */
	public static function send_if_late(): void {
		$due = array_filter( array( wp_next_scheduled( self::CRON_HOOK ), wp_next_scheduled( self::AGAIN_HOOK ) ) );
		if ( ! $due || min( $due ) > time() - HOUR_IN_SECONDS || self::state()['paused_until'] > time() ) {
			return;
		}
		add_action(
			'shutdown',
			static function (): void {
				ignore_user_abort( true );
				foreach ( array( 'fastcgi_finish_request', 'litespeed_finish_request' ) as $finish ) {
					if ( function_exists( $finish ) ) {
						$finish();
						break;
					}
				}
				self::run();
			}
		);
	}

	/** Sends everything that is waiting, a batch at a time. */
	public static function run(): void {
		if ( ! Settings::is_connected() ) {
			return;
		}
		// Not two at once. The one that comes second leaves the work to the first.
		Schema::locked(
			'nitrospark_send_',
			self::OPTION,
			static function (): bool {
				wp_clear_scheduled_hook( self::AGAIN_HOOK );
				self::move_to_next_time();

				$error = self::send_batches();
				$state = self::state();
				if ( '' === $error ) {
					$state = array(
						'failures'     => 0,
						'paused_until' => 0,
						'last_ok_at'   => time(),
						'last_error'   => '',
					);
				} else {
					$pause                 = self::PAUSES[ min( $state['failures'], count( self::PAUSES ) - 1 ) ];
					$state['failures']    += 1;
					$state['paused_until'] = time() + $pause + wp_rand( 0, MINUTE_IN_SECONDS );
					$state['last_error']   = $error;
					wp_schedule_single_event( $state['paused_until'], self::AGAIN_HOOK );
				}
				update_option( self::OPTION, $state, false );
				return true;
			},
			0
		);
	}

	/** WP-Cron does this itself before it calls run(). Needed when something else called it. */
	private static function move_to_next_time(): void {
		$due = wp_next_scheduled( self::CRON_HOOK );
		if ( $due && $due <= time() ) {
			$cycle = 12 * HOUR_IN_SECONDS;
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_schedule_event( $due + $cycle * ( 1 + intdiv( time() - $due, $cycle ) ), 'twicedaily', self::CRON_HOOK );
		}
	}

	/** @return string What went wrong, empty when nothing did. */
	private static function send_batches(): string {
		$until     = microtime( true ) + self::MAX_SECONDS;
		$batch     = self::BATCH;
		$confirmed = false;

		while ( true ) {
			$events = Settings::raw_events_active() ? Queue::oldest( $batch ) : array();
			$answer = self::send( $events );
			if ( 'http_413' === $answer && $batch > 1 ) {
				$batch = intdiv( $batch, 2 );
				continue;
			}
			if ( is_string( $answer ) ) {
				return $answer;
			}

			if ( $events && 0 === self::delete_stored( $events, $answer ) ) {
				return 'nothing_stored';
			}
			foreach ( is_array( $answer['told'] ?? null ) ? $answer['told'] : array() as $feature => $at ) {
				Features::told( array( (string) $feature ), (int) $at );
			}
			$changed = self::apply_changes( is_array( $answer['changes'] ?? null ) ? $answer['changes'] : array() );

			// A change is confirmed at once by sending the settings again.
			$go_on = count( $events ) === $batch;
			if ( $changed && ! $confirmed ) {
				$confirmed = true;
				$go_on     = true;
			}
			if ( ! $go_on ) {
				return '';
			}
			if ( microtime( true ) > $until ) {
				wp_schedule_single_event( time(), self::AGAIN_HOOK );
				return '';
			}
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $events
	 * @param array<string,mixed>            $answer
	 */
	private static function delete_stored( array $events, array $answer ): int {
		$done  = array_flip( array_filter( array_merge( (array) ( $answer['saved'] ?? array() ), (array) ( $answer['discarded'] ?? array() ) ), 'is_string' ) );
		$pairs = array();
		foreach ( $events as $event ) {
			if ( isset( $done[ $event['id'] ] ) ) {
				$pairs[] = array( $event['seq'], $event['id'] );
			}
		}
		Queue::delete( $pairs );
		return count( $pairs );
	}

	/**
	 * What the owner changed in an email or in the NitroSpark app. An older change
	 * never overrules a newer answer.
	 *
	 * @param array<int,mixed> $changes
	 */
	private static function apply_changes( array $changes ): bool {
		$applied = false;
		foreach ( $changes as $change ) {
			$feature = is_array( $change ) ? (string) ( $change['feature'] ?? '' ) : '';
			$on      = $change['on'] ?? null;
			$at      = (int) ( $change['at'] ?? 0 );
			if ( ! in_array( $feature, Settings::choices(), true ) || ! is_bool( $on ) || $at <= Features::last_answer( $feature )['at'] ) {
				continue;
			}
			if ( $on && ! OwnerApproval::is_valid( self::site_id(), $feature, $at, (string) ( $change['signature'] ?? '' ), time() ) ) {
				continue;
			}
			$by      = 'email' === ( $change['by'] ?? '' ) ? 'email' : 'app';
			$applied = ! is_wp_error( Settings::update( array( $feature => $on ), $by, $at ) ) || $applied;
		}
		return $applied;
	}

	/**
	 * @param array<int,array<string,mixed>> $events
	 * @return array<string,mixed>|string The answer, or what went wrong.
	 */
	private static function send( array $events, int $clock_error = 0 ) {
		$key  = (string) get_option( 'nitrospark_auth_key', '' );
		$body = (string) wp_json_encode( self::content( $events ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		$headers = array( 'Content-Type' => 'application/json' );
		if ( function_exists( 'gzencode' ) ) {
			$body                        = (string) gzencode( $body );
			$headers['Content-Encoding'] = 'gzip';
		}
		$time      = (string) ( time() + $clock_error );
		$signature = hash_hmac( 'sha256', "nitrospark-send-1\n{$time}\n" . hash( 'sha256', $body ), $key );

		$response = wp_remote_post(
			NITROSPARK_API_URL . '/site-events/receive',
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'user-agent'  => 'NitroSpark/' . NITROSPARK_VERSION . '; ' . home_url(),
				'headers'     => $headers + array(
					'X-NitroSpark-Site'      => self::site_id(),
					'X-NitroSpark-Time'      => $time,
					'X-NitroSpark-Signature' => $signature,
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'no_answer';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$text   = wp_remote_retrieve_body( $response );
		$answer = json_decode( $text, true );
		if ( 401 === $status && 0 === $clock_error && 'clock' === ( $answer['error'] ?? '' ) && is_int( $answer['time'] ?? null ) ) {
			return self::send( $events, $answer['time'] - time() );
		}
		if ( 200 !== $status ) {
			return 'http_' . $status;
		}
		$expected = hash_hmac( 'sha256', "nitrospark-answer-1\n{$signature}\n" . hash( 'sha256', $text ), $key );
		if ( ! is_array( $answer ) || ! hash_equals( $expected, (string) wp_remote_retrieve_header( $response, 'x-nitrospark-signature' ) ) ) {
			return 'answer_not_signed';
		}
		return $answer;
	}

	/** @return array<string,mixed> */
	private static function content( array $events ): array {
		return array(
			'schema'         => 1,
			'plugin_version' => NITROSPARK_VERSION,
			'timezone'       => wp_timezone_string(),
			'shop'           => Sales::woocommerce_active(),
			'settings'       => self::settings(),
			'pending'        => Schema::is_current() ? Queue::count() : 0,
			'dropped'        => Queue::dropped(),
			'events'         => $events,
		);
	}

	/** @return array<string,array{on:bool,chosen:?bool,changed_at:int,starts_at:?int,held:bool}> */
	private static function settings(): array {
		$now      = Settings::get();
		$chosen   = Settings::chosen();
		$starting = Features::announced();
		$settings = array();
		foreach ( Settings::choices() as $key ) {
			$settings[ $key ] = array(
				'on'         => $now[ $key ],
				'chosen'     => $chosen[ $key ] ?? null,
				'changed_at' => Features::last_answer( $key )['at'],
				'starts_at'  => $now[ $key ] ? null : ( $starting[ $key ] ?? null ),
				'held'       => ! isset( $chosen[ $key ] ) && Features::is_held( $key ),
			);
		}
		return $settings;
	}

	/** Names the connection without giving the key away. */
	public static function site_id(): string {
		return substr( hash( 'sha256', "nitrospark-site\n" . get_option( 'nitrospark_auth_key', '' ) ), 0, 32 );
	}

	/** @return array{failures:int,paused_until:int,last_ok_at:int,last_error:string} */
	private static function state(): array {
		$state = get_option( self::OPTION );
		$state = is_array( $state ) ? $state : array();
		return array(
			'failures'     => (int) ( $state['failures'] ?? 0 ),
			'paused_until' => (int) ( $state['paused_until'] ?? 0 ),
			'last_ok_at'   => (int) ( $state['last_ok_at'] ?? 0 ),
			'last_error'   => (string) ( $state['last_error'] ?? '' ),
		);
	}
}
