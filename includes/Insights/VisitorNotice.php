<?php
/**
 * What visitors are told, and how they say no.
 *
 * @package NitroSpark\Insights
 */

namespace NitroSpark\Insights;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The [nitrospark_visitor_choice] shortcode: what is recorded and a button to
 * object, for the site's privacy page. Also suggests text for the privacy
 * policy, the way WordPress offers it under Settings > Privacy.
 */
class VisitorNotice {

	public const SHORTCODE = 'nitrospark_visitor_choice';

	public static function register_hooks(): void {
		add_action( 'init', static fn() => add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) ) );
		add_action( 'admin_init', array( self::class, 'suggest_policy_text' ) );
	}

	/** Empty while nothing is recorded, so the page never promises something untrue. */
	public static function shortcode(): string {
		if ( ! Settings::raw_events_active() ) {
			return '';
		}
		// Nothing is stored in the browser, not even the objection, so the site
		// can only remember it until its daily secret changes at midnight UTC.
		return sprintf(
			'<p>%s</p><p><button type="button" data-nitrospark-object="%s">%s</button></p>',
			esc_html( self::visitor_text() ),
			esc_attr__( 'You are not recorded for the rest of today.', 'nitrospark' ),
			esc_html__( 'Do not record my visits today', 'nitrospark' )
		);
	}

	private static function visitor_text(): string {
		return __( 'To improve this website we record which pages are opened, for how long and how far they are scrolled, which links are clicked, the type of device, browser, language, time zone and window size, the website you came from, and a shortened IP address. We do this without cookies and cannot recognise you on your next visit. To never be recorded, switch on Global Privacy Control or Do Not Track in your browser.', 'nitrospark' );
	}

	public static function suggest_policy_text(): void {
		if ( ! Settings::raw_events_active() && ! Features::announced() ) {
			return;
		}
		$shop = Sales::woocommerce_active()
			? __( 'We also record products added to the basket and orders (products, quantities and total, without your name or contact details).', 'nitrospark' )
			: '';
		$text = array(
			self::visitor_text(),
			$shop,
			__( 'This data is sent to NitroSpark, which processes it for us to measure and improve our content, and is then deleted from this website, normally within 12 hours. NitroSpark works out the country, region and city, deletes the shortened IP address, and keeps single events for 30 days. After that only totals remain.', 'nitrospark' ),
		);
		$html = '<p class="privacy-policy-tutorial">' . esc_html__( 'Place this on your privacy page while NitroSpark records visitor events. The shortcode shows a button with which a visitor can object.', 'nitrospark' ) . '</p>';
		foreach ( array_filter( $text ) as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		wp_add_privacy_policy_content( 'NitroSpark', wp_kses_post( $html . '<p>[' . self::SHORTCODE . ']</p>' ) );
	}
}
