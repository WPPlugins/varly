<?php
/**
 * Cookie consent: the site's cookie banner tells the snippet what the visitor chose.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Varly never shows its own cookie banner. The snippet reads the visitor's choice from the site's
 * banner, following the consent setting of the site in Varly. Until a visitor accepts, it sets no
 * cookies and sends nothing.
 *
 * The snippet reads Cookiebot, CookieScript, OneTrust, Usercentrics and TrustArc itself, and any
 * banner that sends Google Consent Mode. For banners that are WordPress plugins this class adds a
 * small script in the <head>, before the snippet, that reads the choice the banner stored and
 * passes it on (Varly.consent): Complianz (category "statistics"), CookieYes (category
 * "analytics", also with its older banner from before version 3), Borlabs Cookie (a service with the ID "varly") and every banner that works through
 * the WP Consent API (category "statistics"). So a returning visitor's choice is known the moment
 * the snippet starts, and a "no" makes the snippet remove its cookies. The script only reads.
 *
 * The snippet uses this when the site's consent banner setting in Varly is "Detect automatically"
 * (and the banner gives no Google Consent Mode choice) or "Other (custom code)".
 *
 * This class also tells the WP Consent API which cookies Varly uses.
 */
class Varly_Consent {

	/**
	 * The cookie banners the bridge script can read.
	 */
	const TOOLS = array( 'complianz', 'cookieyes', 'cookielawinfo', 'borlabs', 'wpconsent' );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_consent_api_registered_' . plugin_basename( VARLY_FILE ), '__return_true' );
		add_action( 'plugins_loaded', array( __CLASS__, 'register_cookies' ) );
		// Before the snippet (wp_head, priority 1).
		add_action( 'wp_head', array( __CLASS__, 'print_bridge' ), 0 );
	}

	/**
	 * Is the WP Consent API active?
	 *
	 * @return bool
	 */
	public static function api_active() {
		return function_exists( 'wp_has_consent' );
	}

	/**
	 * Tells the WP Consent API which cookies Varly sets (shown in cookie policies of banners that read it).
	 *
	 * @return void
	 */
	public static function register_cookies() {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		$cookies = array(
			'_varly_id'   => array( __( '1 year', 'varly' ), __( 'A random visitor ID, so Varly can recognize a returning visitor and keep them in the same version of an A/B test.', 'varly' ) ),
			'_varly_s'    => array( __( '30 minutes', 'varly' ), __( 'The current visit: a random visit ID, the number of pages viewed and how the visit started, so pages opened in several tabs count as one visit.', 'varly' ) ),
			'_varly_keep' => array( __( '1 year', 'varly' ), __( 'A copy of the visitor ID, set by this website itself, so a returning visitor is still recognized after the browser deleted the other cookie (Safari does that after 7 days).', 'varly' ) ),
			'_varly_vid'  => array( __( '1 year', 'varly' ), __( 'A copy of the visitor ID, so an order is linked to the visit that led to it.', 'varly' ) ),
			'_varly_sid'  => array( __( 'Session', 'varly' ), __( 'The ID of the current visit, so an order is linked to the visit that led to it.', 'varly' ) ),
		);
		foreach ( $cookies as $name => $info ) {
			wp_add_cookie_info( $name, 'Varly', 'statistics', $info[0], $info[1], __( 'No. A random ID, not linked to a name or email address.', 'varly' ) );
		}
	}

	/**
	 * The cookie banners that are active on this site and that the bridge script can read.
	 *
	 * @return string[]
	 */
	public static function tools() {
		$tools = array();
		if ( class_exists( 'COMPLIANZ' ) ) {
			$tools[] = 'complianz';
		}
		if ( function_exists( 'cky_is_legacy' ) ? cky_is_legacy() : ( defined( 'CLI_VERSION' ) && ! defined( 'CKY_APP_URL' ) ) ) {
			// The same plugin with its older banner ("GDPR Cookie Consent", before version 3): it
			// stores the choice in other cookies.
			$tools[] = 'cookielawinfo';
		} elseif ( defined( 'CLI_VERSION' ) || defined( 'CKY_APP_URL' ) ) {
			$tools[] = 'cookieyes';
		}
		if ( defined( 'BORLABS_COOKIE_VERSION' ) ) {
			$tools[] = 'borlabs';
		}
		if ( self::api_active() ) {
			$tools[] = 'wpconsent';
		}
		/**
		 * Filters which cookie banners the plugin reads the visitor's choice from, in order: the
		 * first one with a choice counts. Possible values: 'complianz', 'cookieyes', 'cookielawinfo'
		 * (CookieYes with its older banner), 'borlabs', 'wpconsent'. For example, add 'cookieyes' when the CookieYes banner is on the site without
		 * its WordPress plugin.
		 *
		 * @param string[] $tools Banners found on this site.
		 */
		$tools = apply_filters( 'varly_consent_tools', $tools );
		return array_values( array_unique( array_intersect( is_array( $tools ) ? array_map( 'strval', $tools ) : array(), self::TOOLS ) ) );
	}

	/**
	 * What the bridge script needs to know: the banners, and the cookie names that can differ per site.
	 *
	 * @return array<string, mixed>
	 */
	public static function bridge_config() {
		$tools  = self::tools();
		$config = array( 'tools' => $tools );
		if ( in_array( 'complianz', $tools, true ) && class_exists( 'COMPLIANZ' ) && isset( COMPLIANZ::$banner_loader ) && is_object( COMPLIANZ::$banner_loader ) && method_exists( COMPLIANZ::$banner_loader, 'get_cookie_prefix' ) ) {
			$config['complianz'] = (string) COMPLIANZ::$banner_loader->get_cookie_prefix();
		}
		if ( in_array( 'wpconsent', $tools, true ) ) {
			/** This filter is documented in the WP Consent API plugin. */
			$config['wpconsent'] = (string) apply_filters( 'wp_consent_cookie_prefix', 'wp_consent' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the WP Consent API's own filter.
		}
		return $config;
	}

	/**
	 * Prints the bridge script in the <head>, before the snippet, on the pages where the snippet
	 * runs. Inline, because it has to run before the snippet starts and a separate file would hold up
	 * the page. Nothing is printed when no supported banner is active.
	 *
	 * @return void
	 */
	public static function print_bridge() {
		if ( ! Varly_Settings::connected() || ! Varly_Snippet::is_site_page() || Varly_Snippet::is_left_out() ) {
			return;
		}
		$config = self::bridge_config();
		if ( empty( $config['tools'] ) ) {
			return;
		}
		$path   = plugin_dir_path( VARLY_FILE ) . 'assets/js/varly-consent.js';
		$script = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin, not a remote address.
		if ( ! is_string( $script ) || '' === $script ) {
			return;
		}
		// Without the explanation at the top of the file: this is printed on every page.
		$script = (string) preg_replace( '#\A\s*/\*\*.*?\*/\s*#s', '', $script );
		wp_print_inline_script_tag(
			'window.varlyConsentBridge=' . wp_json_encode( $config ) . ";\n" . $script,
			array_merge( array( 'id' => 'varly-consent-js' ), Varly_Snippet::no_optimize_attributes() )
		);
	}
}
