<?php

declare( strict_types=1 );

namespace NitroSpark\Admin;

use NitroSpark\Insights\Features;
use NitroSpark\Insights\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells administrators of a connected site about new data features before they
 * start, with a button that switches them off. Showing it is what starts the
 * waiting time (see Insights\Features). Each administrator can dismiss it once.
 */
class FeatureNotice {

	private const ACTION    = 'nitrospark_features';
	private const SEEN_META = 'nitrospark_notice_seen';
	private const SCREENS   = array( 'dashboard', 'plugins', 'update-core', 'toplevel_page_nitrospark' );

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'show' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'answer' ) );
	}

	public function show(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( 'manage_options' ) || ! Settings::is_connected() ) {
			return;
		}
		$waiting = array_keys( Features::announced() );
		if ( ! $waiting || get_user_meta( get_current_user_id(), self::SEEN_META, true ) === self::mark( $waiting ) ) {
			return;
		}
		$starts = Features::told( $waiting );
		$all    = Features::all();
		$date   = wp_date( get_option( 'date_format' ), $starts );
		?>
		<div class="notice notice-info is-dismissible" id="nitrospark-features">
			<p><strong>
				<?php
				echo esc_html(
					$starts > time()
						/* translators: %s: date. */
						? sprintf( __( 'NitroSpark: new from %s', 'nitrospark' ), $date )
						/* translators: %s: date. */
						: sprintf( __( 'NitroSpark: on since %s', 'nitrospark' ), $date )
				);
				?>
			</strong></p>
			<ul class="ul-disc">
				<?php foreach ( $waiting as $key ) : ?>
					<li><strong><?php echo esc_html( $all[ $key ]['name'] ); ?>.</strong> <?php echo esc_html( $all[ $key ]['text'] ); ?></li>
				<?php endforeach; ?>
			</ul>
			<p>
				<?php esc_html_e( 'NitroSpark uses this to measure and improve your content. It starts by itself unless you switch it off. Mention it in your privacy policy.', 'nitrospark' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=nitrospark' ) ); ?>"><?php esc_html_e( 'All settings', 'nitrospark' ); ?></a> |
				<a href="<?php echo esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ); ?>"><?php esc_html_e( 'Text for your privacy policy', 'nitrospark' ); ?></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="features" value="<?php echo esc_attr( implode( ',', $waiting ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<p>
					<button class="button" name="answer" value="off"><?php echo esc_html( _n( 'Switch it off', 'Switch them off', count( $waiting ), 'nitrospark' ) ); ?></button>
					<button class="button-link" name="answer" value="seen"><?php esc_html_e( 'Got it', 'nitrospark' ); ?></button>
				</p>
			</form>
		</div>
		<?php
		// WordPress' own cross only hides a notice until the next page, so it also sends "Got it".
		wp_print_inline_script_tag(
			"document.addEventListener( 'click', function ( e ) {"
			. " if ( ! e.target.matches( '#nitrospark-features .notice-dismiss' ) ) { return; }"
			. " var form = document.querySelector( '#nitrospark-features form' ), data = new FormData( form );"
			. " data.append( 'answer', 'seen' );"
			. " fetch( form.getAttribute( 'action' ), { method: 'POST', body: data, credentials: 'same-origin', redirect: 'manual' } );"
			. ' } );'
		);
	}

	public function answer(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only administrators can view or change the NitroSpark settings.', 'nitrospark' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		$sent  = isset( $_POST['features'] ) ? sanitize_text_field( wp_unslash( $_POST['features'] ) ) : '';
		$shown = array_values( array_intersect( Settings::choices(), explode( ',', $sent ) ) );
		if ( 'off' === ( $_POST['answer'] ?? '' ) ) {
			$saved = Settings::update( array_fill_keys( $shown, false ) );
			if ( is_wp_error( $saved ) ) {
				wp_die( esc_html( $saved->get_error_message() ), '', array( 'back_link' => true ) );
			}
		} else {
			update_user_meta( get_current_user_id(), self::SEEN_META, self::mark( $shown ) );
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}

	/** Changes when another feature is announced, so that one is shown again. */
	private static function mark( array $keys ): string {
		sort( $keys );
		return implode( ',', $keys );
	}
}
