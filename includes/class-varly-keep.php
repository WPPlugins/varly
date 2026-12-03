<?php
/**
 * Longer recognition of returning visitors in Safari.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Safari deletes cookies and storage written by scripts after 7 days. A visitor who comes back
 * later would then be a new visitor to Varly, and could get the other version of a running A/B
 * test. A cookie that the site's own server sets is not deleted that way.
 *
 * So this class keeps a copy of the visitor ID in a cookie set by WordPress itself: _varly_keep,
 * the same value as _varly_id, one year, on the same domain, readable by the snippet (not
 * HttpOnly), Secure on https, SameSite=Lax. When the snippet's own cookie is gone, it takes the ID
 * from this copy, after consent, and the visitor stays in the same version of each test.
 *
 * Pages are often served from a page cache, and a cached page can't set a cookie per visitor. So
 * the cookie is set by a small address of its own that is never cached: POST /wp-json/varly/v1/keep.
 * The snippet calls it after consent, at most once a day per visitor (once a month when the cookie
 * is already there). Nothing is saved on the server.
 *
 * Off until the site owner turns it on in Varly (Settings → A/B testing): it sets one more cookie
 * after consent, and that cookie belongs in the site's cookie list first.
 *
 * Only with consent. The cookie is set only when the request carries the snippet's own _varly_id
 * cookie (the snippet sets that one only after consent) and the site's cookie banner does not say
 * otherwise: when a banner this plugin can read (Complianz, CookieYes, Borlabs Cookie, the WP
 * Consent API) is active, the visitor's stored choice for statistics must be yes; a no, or no
 * choice yet, sets nothing. When the choice is no, the copy is removed: by the snippet in the
 * browser, by this address, and on every page WordPress itself answers.
 */
class Varly_Keep {

	/**
	 * The cookie with the copy of the visitor ID.
	 */
	const COOKIE = '_varly_keep';

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'varly/v1';

	/**
	 * The route within the namespace.
	 */
	const ROUTE = '/keep';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
		add_action( 'init', array( __CLASS__, 'forget_without_consent' ), 30 );
	}

	/**
	 * Is this on? Only while connected, and only when the owner turned it on for this site in Varly
	 * (Settings → A/B testing there; Varly tells the plugin with the status, see Varly_Connect).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Varly_Settings::connected() && '1' === Varly_Settings::value( 'keep' );
	}

	/**
	 * The address the snippet calls, as a path on this site: /wp-json/varly/v1/keep, or with plain
	 * permalinks /?rest_route=/varly/v1/keep. '' when the site is not connected. Varly is told this
	 * address whether the feature is on or not, so turning it on in Varly is all the owner does.
	 *
	 * @return string
	 */
	public static function path() {
		if ( ! Varly_Settings::connected() ) {
			return '';
		}
		$parts = wp_parse_url( rest_url( self::REST_NAMESPACE . self::ROUTE ) );
		if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
			return '';
		}
		$path = $parts['path'] . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
		return preg_match( '#^/[^/\\\\][^\s<>"\'`]{0,198}$#', $path ) ? $path : '';
	}

	/**
	 * Registers the address.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'keep' ),
					// Public on purpose: it only copies the visitor's own cookie, and only with consent.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'hello' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * GET: tells Varly's install check that the address exists. Sets nothing.
	 *
	 * @return WP_REST_Response
	 */
	public static function hello() {
		return new WP_REST_Response(
			array(
				'varly_keep' => self::enabled() ? 1 : 0,
				'version'    => VARLY_VERSION,
			)
		);
	}

	/**
	 * The visitor ID in the snippet's own cookie, or ''. The same form the snippet accepts.
	 *
	 * @return string
	 */
	public static function visitor_id() {
		$id = isset( $_COOKIE['_varly_id'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_varly_id'] ) ) : '';
		return preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $id ) ? $id : '';
	}

	/**
	 * One cookie of this request, or null.
	 *
	 * @param string $name Cookie name.
	 * @return string|null
	 */
	private static function cookie( $name ) {
		return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : null;
	}

	/**
	 * The visitor's stored choice for statistics in the site's cookie banner, read from the cookies
	 * of this request: true, false, or null when no banner this plugin can read has a choice. The
	 * same banners, in the same order, as the script in assets/js/varly-consent.js.
	 *
	 * @return bool|null
	 */
	public static function consent_choice() {
		$config = Varly_Consent::bridge_config();
		foreach ( $config['tools'] as $tool ) {
			$choice = null;
			if ( 'complianz' === $tool ) {
				$value = self::cookie( ( isset( $config['complianz'] ) ? $config['complianz'] : 'cmplz_' ) . 'statistics' );
				if ( 'allow' === $value || 'deny' === $value ) {
					$choice = 'allow' === $value;
				}
			} elseif ( 'cookieyes' === $tool ) {
				$value = self::cookie( 'cookieyes-consent' );
				if ( is_string( $value ) && preg_match( '/(^|,)analytics:yes(,|$)/', $value ) ) {
					$choice = true;
				} elseif ( is_string( $value ) && preg_match( '/(^|,)action:yes(,|$)/', $value ) ) {
					$choice = false;
				}
			} elseif ( 'cookielawinfo' === $tool ) {
				$viewed = self::cookie( 'viewed_cookie_policy' );
				if ( 'yes' === $viewed || 'no' === $viewed ) {
					$choice = 'yes' === $viewed && 'no' !== self::cookie( 'cookielawinfo-checkbox-analytics' );
				}
			} elseif ( 'borlabs' === $tool ) {
				$stored = json_decode( (string) self::cookie( 'borlabs-cookie' ), true );
				if ( is_array( $stored ) && isset( $stored['consents'] ) && is_array( $stored['consents'] ) ) {
					$choice = false;
					foreach ( $stored['consents'] as $services ) {
						if ( is_array( $services ) && in_array( 'varly', $services, true ) ) {
							$choice = true;
						}
					}
				}
			} elseif ( 'wpconsent' === $tool ) {
				$value = self::cookie( ( isset( $config['wpconsent'] ) ? $config['wpconsent'] : 'wp_consent' ) . '_statistics' );
				if ( 'allow' === $value || 'deny' === $value ) {
					$choice = 'allow' === $value;
				}
			}
			if ( null !== $choice ) {
				return $choice;
			}
		}
		return null;
	}

	/**
	 * Is a cookie banner active whose stored choice this class can read on the server? The WP Consent
	 * API alone does not count: without a banner that works through it (one that sets a consent
	 * type), it stores no choice, and the snippet reads the site's banner another way.
	 *
	 * @return bool
	 */
	public static function banner_readable() {
		foreach ( Varly_Consent::tools() as $tool ) {
			if ( 'wpconsent' !== $tool ) {
				return true;
			}
			if ( function_exists( 'wp_get_consent_type' ) && wp_get_consent_type() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * May the copy be set for this request?
	 *
	 * @return bool
	 */
	public static function allowed() {
		if ( ! self::enabled() || '' === self::visitor_id() ) {
			return false;
		}
		$choice = self::consent_choice();
		// A banner this plugin can read is active: only a stored yes counts. No such banner: the
		// snippet reads the banner itself, and its own cookie (checked above) exists only after consent.
		$allowed = true === $choice || ( null === $choice && ! self::banner_readable() );
		/**
		 * Filters whether the plugin may keep a copy of the visitor ID in a cookie set by the server
		 * for this request. Return false to never set it, for example when your site reads consent in
		 * a way this plugin does not know.
		 *
		 * @param bool      $allowed Whether the copy may be set.
		 * @param bool|null $choice  The stored choice for statistics: true, false, or null when unknown.
		 */
		return (bool) apply_filters( 'varly_keep_allowed', $allowed, $choice );
	}

	/**
	 * The domain for the cookie: the same one the snippet uses (Varly sends the list with the
	 * status), so the copy is found on every subdomain of the site. '' = this host only.
	 *
	 * @return string
	 */
	public static function cookie_domain() {
		$host    = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		$host    = (string) preg_replace( '/:\d+$/', '', $host );
		$state   = Varly_Settings::state();
		$domains = isset( $state['cookie_domains'] ) && is_array( $state['cookie_domains'] ) ? $state['cookie_domains'] : array();
		$match   = '';
		foreach ( $domains as $domain ) {
			if ( ! is_string( $domain ) || ! preg_match( '/^[a-z0-9.-]+\.[a-z][a-z0-9-]*$/', $domain ) ) {
				continue;
			}
			$fits = $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain;
			// Two that fit (shop.com and eu.shop.com): the widest, as the snippet does.
			if ( $fits && ( '' === $match || strlen( $domain ) < strlen( $match ) ) ) {
				$match = $domain;
			}
		}
		return $match;
	}

	/**
	 * Sets or removes the cookie.
	 *
	 * @param string $value   The visitor ID, or '' to remove the cookie.
	 * @param int    $expires Unix time.
	 * @param string $domain  Cookie domain, '' = this host only.
	 * @return void
	 */
	private static function send_cookie( $value, $expires, $domain ) {
		if ( headers_sent() ) {
			return;
		}
		$options = array(
			'expires'  => $expires,
			'path'     => '/',
			'secure'   => is_ssl(),
			// The snippet reads it.
			'httponly' => false,
			'samesite' => 'Lax',
		);
		if ( '' !== $domain ) {
			$options['domain'] = $domain;
		}
		setcookie( self::COOKIE, $value, $options );
	}

	/**
	 * What removing the copy takes: on this host and on the site's cookie domain.
	 *
	 * @return array<int, array{0: string, 1: int, 2: string}> Per cookie: value, expiry, domain.
	 */
	public static function forget_plan() {
		$plan   = array( array( '', 1, '' ) );
		$domain = self::cookie_domain();
		if ( '' !== $domain ) {
			$plan[] = array( '', 1, $domain );
		}
		return $plan;
	}

	/**
	 * Removes the copy.
	 *
	 * @return void
	 */
	public static function forget() {
		foreach ( self::forget_plan() as $cookie ) {
			self::send_cookie( $cookie[0], $cookie[1], $cookie[2] );
		}
		unset( $_COOKIE[ self::COOKIE ] );
	}

	/**
	 * What this request leads to: is the copy kept, and which cookies are sent (to set it, or to
	 * remove an earlier one). Nothing is sent here.
	 *
	 * @return array{kept: bool, cookies: array<int, array{0: string, 1: int, 2: string}>}
	 */
	public static function plan() {
		if ( self::allowed() ) {
			return array(
				'kept'    => true,
				'cookies' => array( array( self::visitor_id(), time() + YEAR_IN_SECONDS, self::cookie_domain() ) ),
			);
		}
		return array(
			'kept'    => false,
			'cookies' => isset( $_COOKIE[ self::COOKIE ] ) ? self::forget_plan() : array(),
		);
	}

	/**
	 * POST: sets the copy when it is allowed, removes it when it is not.
	 *
	 * @return WP_REST_Response
	 */
	public static function keep() {
		nocache_headers();
		// The snippet only calls this address when the feature is on in Varly. If this plugin still
		// thinks it is off, the owner just turned it on: ask Varly again, at most every ten minutes.
		if ( Varly_Settings::connected() && ! self::enabled() && false === get_transient( 'varly_keep_checked' ) ) {
			set_transient( 'varly_keep_checked', 1, 10 * MINUTE_IN_SECONDS );
			delete_transient( Varly_Connect::STATUS_TRANSIENT );
			Varly_Connect::status();
		}
		$plan = self::plan();
		foreach ( $plan['cookies'] as $cookie ) {
			self::send_cookie( $cookie[0], $cookie[1], $cookie[2] );
		}
		$response = new WP_REST_Response( array( 'kept' => $plan['kept'] ) );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * On every page WordPress itself answers (not a cached one): the visitor said no in the cookie
	 * banner and the copy is still there. Remove it.
	 *
	 * @return void
	 */
	public static function forget_without_consent() {
		if ( isset( $_COOKIE[ self::COOKIE ] ) && ! wp_doing_cron() && false === self::consent_choice() ) {
			self::forget();
		}
	}
}
