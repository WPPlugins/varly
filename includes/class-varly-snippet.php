<?php
/**
 * The Varly snippet, as early as possible in the <head>.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the snippet on the front end of the site.
 *
 * The snippet loads async, so it never blocks the page, and starts before the page is on screen.
 * It prevents flicker itself: until an A/B test's change is made, it hides only the parts of the
 * page the test changes (at most a moment), never the whole page. What matters is that the snippet
 * is high in the <head> and that speed plugins don't delay it (see Varly_Compat). For a snippet that
 * arrives after the page is drawn, the site owner can choose in Varly to hide those parts before the
 * page is drawn (see Varly_Prehide); off by default.
 */
class Varly_Snippet {

	/**
	 * Printed on this page already?
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'print_snippet' ), 1 );
	}

	/**
	 * Address of the snippet for this site, or '' without a site key.
	 *
	 * @return string
	 */
	public static function src() {
		$key = Varly_Settings::site_key();
		return '' === $key ? '' : Varly_Settings::cdn_url() . '/s/' . $key . '.js';
	}

	/**
	 * Attributes that keep caching and speed plugins from delaying or combining the snippet, and, only
	 * when the snippet waits for consent itself, cookie banners from blocking it. data-cfasync comes
	 * before src: Cloudflare Rocket Loader looks for it there.
	 *
	 * @return array<string, string|bool>
	 */
	public static function no_optimize_attributes() {
		$attributes = array(
			'data-cfasync'            => 'false', // Cloudflare Rocket Loader.
			'data-no-optimize'        => '1', // LiteSpeed Cache.
			'data-no-defer'           => '1', // LiteSpeed Cache.
			'data-noptimize'          => '1', // Autoptimize, Breeze.
			'data-no-minify'          => '1', // WP Fastest Cache.
			'nowprocket'              => true, // WP Rocket.
			'data-jetpack-boost'      => 'ignore', // Jetpack Boost.
			'data-pagespeed-no-defer' => true, // PageSpeed module.
			'data-no-delay-js'        => true, // WP-Optimize (Delay JavaScript).
			'nitro-exclude'           => true, // NitroPack.
		);
		if ( Varly_Settings::consent_gated() ) {
			// Cookiebot's automatic blocking leaves the snippet alone, only when Varly told us that on
			// this site the snippet does nothing at all before consent (see Varly_Settings::consent_gated()).
			// Otherwise the banner keeps blocking it, as it did before.
			$attributes['data-cookieconsent'] = 'ignore';
		}
		return $attributes;
	}

	/**
	 * Should the snippet be on this page?
	 *
	 * @return bool
	 */
	public static function should_print() {
		if ( '1' !== Varly_Settings::value( 'snippet' ) || '' === Varly_Settings::site_key() ) {
			return false;
		}
		$show = self::is_site_page() && ! self::is_left_out();
		/**
		 * Filters whether the Varly snippet is added to this page.
		 *
		 * @param bool $show True to add the snippet.
		 */
		return (bool) apply_filters( 'varly_print_snippet', $show );
	}

	/**
	 * A normal page of the site, as a visitor sees it: not the admin, the customizer, a feed, an
	 * embed, a REST or AJAX request, an AMP page, a post preview, or a page builder's editor.
	 *
	 * @return bool
	 */
	public static function is_site_page() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || wp_is_json_request() ) {
			return false;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		if ( is_feed() || is_embed() || is_robots() || is_trackback() || is_favicon() || is_customize_preview() || is_preview() ) {
			return false;
		}
		if ( function_exists( 'amp_is_request' ) && amp_is_request() ) {
			return false;
		}
		return ! self::is_builder_preview();
	}

	/**
	 * The editing view of a page builder (Elementor, Beaver Builder, Divi, Bricks, Oxygen and others).
	 * Only for logged-in users: visitors never see these.
	 *
	 * @return bool
	 */
	public static function is_builder_preview() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$keys = array( 'elementor-preview', 'fl_builder', 'et_fb', 'bricks', 'ct_builder', 'brizy-edit-iframe', 'vcv-editable', 'vc_editable', 'tve', 'breakdance_iframe', 'uxb_iframe' );
		foreach ( $keys as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether a builder's own parameter is present; nothing is read or saved.
			if ( isset( $_GET[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * WooCommerce's checkout, whatever its address, without the order confirmation ("thank you")
	 * page. Varly runs here too, unless the site owner leaves the checkout out (see is_left_out()).
	 *
	 * @return bool
	 */
	public static function is_checkout_page() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return false;
		}
		return ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() );
	}

	/**
	 * Did the site owner leave this page out of Varly? Only the checkout, when "Leave the checkout
	 * out" is on. The cart and the "thank you" page always keep the snippet. Developers can leave out
	 * any other page with the varly_print_snippet filter.
	 *
	 * @return bool
	 */
	public static function is_left_out() {
		return '1' === Varly_Settings::value( 'skip_checkout' ) && self::is_checkout_page();
	}

	/**
	 * Is the visitor someone whose visits the site owner chose not to measure?
	 *
	 * @return bool
	 */
	public static function exclude_current_user() {
		$exclude = '1' === Varly_Settings::value( 'exclude_admins' )
			&& is_user_logged_in()
			&& ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );
		/**
		 * Filters whether Varly leaves out the visits of the current user. The snippet still loads
		 * (so Varly's visual editor and previews keep working), but measures nothing.
		 *
		 * @param bool $exclude True to leave this user's visits out.
		 */
		return (bool) apply_filters( 'varly_exclude_current_user', $exclude );
	}

	/**
	 * Prints the snippet (wp_head, priority 1).
	 *
	 * @return void
	 */
	public static function print_snippet() {
		if ( self::$printed || ! self::should_print() ) {
			return;
		}
		self::$printed = true;
		$attributes    = array_merge(
			array( 'data-cfasync' => 'false' ),
			array(
				'src'   => esc_url_raw( self::src() ),
				'async' => true,
			),
			self::no_optimize_attributes()
		);
		if ( self::exclude_current_user() ) {
			$attributes['data-varly-exclude'] = '1';
		}
		echo "<!-- Varly -->\n";
		wp_print_script_tag( $attributes );
	}
}
