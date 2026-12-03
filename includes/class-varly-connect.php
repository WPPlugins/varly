<?php
/**
 * Connect to Varly: pick the site in Varly and get its keys back, without copying anything.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "Connect to Varly" flow, like signing in with another service:
 *
 * 1. An administrator clicks Connect to Varly. The plugin makes a random state and a secret
 *    (the verifier), keeps both for this user for 30 minutes, and sends the browser to Varly with
 *    the state and a hash of the secret (the challenge).
 * 2. In Varly, the user logs in, picks the site and confirms. Varly only offers sites whose domains
 *    include this WordPress site's address.
 * 3. Varly sends the browser back here with a one-time code and the same state. The plugin checks
 *    the WordPress nonce, the user's rights and the state, then trades the code plus the secret for
 *    the keys in a direct, server-to-server request. Keys never travel through the browser, and a
 *    code is useless without the secret, which never left this server.
 */
class Varly_Connect {

	/**
	 * Transient with the status from Varly.
	 */
	const STATUS_TRANSIENT = 'varly_status';

	/**
	 * User meta with the pending connection (state, verifier, expiry).
	 */
	const PENDING_META = 'varly_connect';

	/**
	 * User meta with a message for the next view of the settings page.
	 */
	const NOTICE_META = 'varly_notice';

	/**
	 * How long a started connection stays valid (seconds).
	 */
	const PENDING_TTL = 1800;

	/**
	 * The daily task that looks up the site's consent setting in Varly.
	 */
	const REFRESH = 'varly_refresh_consent';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_varly_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_varly_connect_return', array( __CLASS__, 'finish' ) );
		add_action( 'admin_post_varly_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_varly_refresh_status', array( __CLASS__, 'refresh_status' ) );
		add_action( 'init', array( __CLASS__, 'schedule_refresh' ), 20 );
		add_action( self::REFRESH, array( __CLASS__, 'refresh_consent_gate' ) );
	}

	/**
	 * Keeps a daily task in place while the site is connected: it asks Varly whether the snippet
	 * still waits for consent on this site (see Varly_Settings::consent_gated()). Without it that
	 * was only looked up when an administrator opened Settings → Varly.
	 *
	 * @return void
	 */
	public static function schedule_refresh() {
		$next = wp_next_scheduled( self::REFRESH );
		if ( Varly_Settings::connected() && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::REFRESH );
		} elseif ( ! Varly_Settings::connected() && $next ) {
			wp_clear_scheduled_hook( self::REFRESH );
		}
	}

	/**
	 * The daily task: looks the status up again; status() saves a changed consent setting.
	 *
	 * @return void
	 */
	public static function refresh_consent_gate() {
		delete_transient( self::STATUS_TRANSIENT );
		self::status();
	}

	/**
	 * Lets wp_safe_redirect() send the browser to Varly's own address. Only added for the redirect in
	 * start(), never site-wide.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_varly_host( $hosts ) {
		$host = wp_parse_url( Varly_Settings::app_url(), PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * The settings page.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'options-general.php?page=varly' );
	}

	/**
	 * Random URL-safe text.
	 *
	 * @param int $bytes Number of random bytes.
	 * @return string
	 */
	public static function random( $bytes = 32 ) {
		return self::base64url( random_bytes( $bytes ) );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $data Bytes.
	 * @return string
	 */
	public static function base64url( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encodes random bytes and a hash for the URL, nothing is hidden.
	}

	/**
	 * The challenge Varly receives: base64url(sha256(verifier)), as in OAuth PKCE.
	 *
	 * @param string $verifier The secret.
	 * @return string
	 */
	public static function challenge( $verifier ) {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Address in Varly where the user picks the site.
	 *
	 * @param string $state     Random state.
	 * @param string $challenge Hash of the secret.
	 * @return string
	 */
	public static function connect_url( $state, $challenge ) {
		$return = add_query_arg(
			array(
				'action'   => 'varly_connect_return',
				'_wpnonce' => wp_create_nonce( 'varly_connect_return' ),
			),
			admin_url( 'admin-post.php' )
		);
		$query  = array(
			'return'    => $return,
			'state'     => $state,
			'challenge' => $challenge,
			'site'      => home_url( '/' ),
			'name'      => wp_strip_all_tags( get_bloginfo( 'name' ) ),
			'woo'       => Varly_WooCommerce::active() ? '1' : '0',
			'v'         => VARLY_VERSION,
		);
		return Varly_Settings::app_url() . '/connect/wordpress?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Only administrators of this site.
	 *
	 * @return void
	 */
	private static function require_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You need to be an administrator of this site to do this.', 'varly' ), 403 );
		}
	}

	/**
	 * A message for the next view of the settings page.
	 *
	 * @param string $type    'success', 'error', 'warning' or 'info'.
	 * @param string $message The message (plain text).
	 * @return void
	 */
	public static function notice( $type, $message ) {
		update_user_meta( get_current_user_id(), self::NOTICE_META, array( $type, $message ) );
	}

	/**
	 * Takes the message for this view (it shows once).
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public static function take_notice() {
		$user   = get_current_user_id();
		$notice = get_user_meta( $user, self::NOTICE_META, true );
		if ( '' === $notice ) {
			return null;
		}
		delete_user_meta( $user, self::NOTICE_META );
		return is_array( $notice ) && 2 === count( $notice ) ? array( (string) $notice[0], (string) $notice[1] ) : null;
	}

	/**
	 * Back to the settings page.
	 *
	 * @return void
	 */
	private static function back() {
		wp_safe_redirect( self::settings_url() );
		exit;
	}

	/**
	 * Step 1: the administrator clicked Connect to Varly.
	 *
	 * @return void
	 */
	public static function start() {
		self::require_admin();
		check_admin_referer( 'varly_connect' );
		$state    = self::random( 24 );
		$verifier = self::random( 48 );
		update_user_meta(
			get_current_user_id(),
			self::PENDING_META,
			array(
				'state'    => $state,
				'verifier' => $verifier,
				'expires'  => time() + self::PENDING_TTL,
			)
		);
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_varly_host' ) );
		wp_safe_redirect( self::connect_url( $state, self::challenge( $verifier ) ) );
		exit;
	}

	/**
	 * Step 3: Varly sent the browser back with a code (or with error=access_denied after Cancel).
	 *
	 * @return void
	 */
	public static function finish() {
		self::require_admin();
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'varly_connect_return' ) ) {
			self::notice( 'error', __( 'This link to finish connecting has expired. Click Connect to Varly again.', 'varly' ) );
			self::back();
		}
		$user    = get_current_user_id();
		$pending = get_user_meta( $user, self::PENDING_META, true );
		delete_user_meta( $user, self::PENDING_META );

		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( ! is_array( $pending ) || empty( $pending['state'] ) || empty( $pending['verifier'] ) || (int) $pending['expires'] < time() || ! hash_equals( (string) $pending['state'], $state ) ) {
			self::notice( 'error', __( 'Connecting took too long or was started in another window. Click Connect to Varly again.', 'varly' ) );
			self::back();
		}
		if ( isset( $_GET['error'] ) ) {
			self::notice( 'info', __( 'Connecting was canceled. Nothing was changed.', 'varly' ) );
			self::back();
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{20,200}$/', $code ) ) {
			self::notice( 'error', __( 'Varly did not send a valid code back. Click Connect to Varly again.', 'varly' ) );
			self::back();
		}

		$result = self::exchange( $code, (string) $pending['verifier'] );
		if ( is_wp_error( $result ) ) {
			self::notice( 'error', $result->get_error_message() );
			self::back();
		}
		self::save( $result );
		self::notice(
			'success',
			'' !== $result['site_name']
				/* translators: %s: name of the site in Varly. */
				? sprintf( __( 'Connected to %s in Varly.', 'varly' ), $result['site_name'] )
				: __( 'Connected to Varly.', 'varly' )
		);
		self::back();
	}

	/**
	 * Trades the code and the secret for the keys (server to server).
	 *
	 * @param string $code     One-time code from Varly.
	 * @param string $verifier The secret from step 1.
	 * @return array{site_key: string, site_name: string, api_key: string, cdn_url: string, consent_gate: string}|WP_Error
	 */
	public static function exchange( $code, $verifier ) {
		$response = wp_remote_post(
			Varly_Settings::app_url() . '/api/wordpress/connect',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'           => $code,
						'verifier'       => $verifier,
						'site_url'       => home_url( '/' ),
						'plugin_version' => VARLY_VERSION,
						'thank_you_path' => self::thank_you_path(),
						'keep_path'      => Varly_Keep::path(),
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			$why = $response->get_error_message();
			if ( false !== stripos( $why, 'timed out' ) || false !== stripos( $why, 'timeout' ) ) {
				return new WP_Error( 'varly_timeout', __( 'Connecting didn’t finish: Varly took too long to answer. Click Connect to Varly again.', 'varly' ) );
			}
			return new WP_Error(
				'varly_unreachable',
				/* translators: %s: error message from WordPress. */
				sprintf( __( 'Connecting didn’t finish: this site could not reach Varly (%s). Check that your host allows outgoing connections, then click Connect to Varly again.', 'varly' ), $why )
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();
		if ( 200 !== $status ) {
			$why = isset( $body['error'] ) && is_string( $body['error'] ) ? sanitize_text_field( $body['error'] ) : 'HTTP ' . $status;
			if ( false === stripos( $why, 'Connect to Varly again' ) ) {
				$why .= ' ' . __( 'Click Connect to Varly again.', 'varly' );
			}
			/* translators: %s: reason given by Varly. */
			return new WP_Error( 'varly_refused', sprintf( __( 'Varly could not finish connecting: %s', 'varly' ), $why ) );
		}
		$site_key = Varly_Settings::clean_site_key( isset( $body['site_key'] ) ? $body['site_key'] : '' );
		if ( '' === $site_key ) {
			return new WP_Error( 'varly_invalid', __( 'Varly sent an answer this plugin does not understand. Update the Varly plugin and try again.', 'varly' ) );
		}
		return array(
			'site_key'     => $site_key,
			'site_name'    => isset( $body['site_name'] ) && is_string( $body['site_name'] ) ? mb_substr( sanitize_text_field( $body['site_name'] ), 0, 200 ) : '',
			'api_key'      => Varly_Settings::clean_api_key( isset( $body['api_key'] ) ? $body['api_key'] : '' ),
			'cdn_url'      => isset( $body['cdn_url'] ) && is_string( $body['cdn_url'] ) ? Varly_Settings::clean_url( $body['cdn_url'], Varly_Settings::CDN_URL ) : Varly_Settings::CDN_URL,
			'consent_gate' => self::consent_gate_of( $body ),
			'keep'         => ! empty( $body['keep'] ) ? '1' : '0',
		);
	}

	/**
	 * The path of WooCommerce's "order received" page on this shop, for example
	 * /checkout/order-received or /afrekenen/bestelling-ontvangen. Varly needs it to show a survey
	 * there, also when the site leaves the checkout out: the page is under the checkout. '' when the shop
	 * has no such path (no WooCommerce, or plain permalinks).
	 *
	 * @return string
	 */
	public static function thank_you_path() {
		if ( ! Varly_WooCommerce::active() || ! function_exists( 'wc_get_endpoint_url' ) || ! function_exists( 'wc_get_checkout_url' ) ) {
			return '';
		}
		$url  = wc_get_endpoint_url( 'order-received', '', wc_get_checkout_url() );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		// Without pretty permalinks the page is ?order-received=…: no path of its own.
		if ( wp_parse_url( $url, PHP_URL_QUERY ) || '' === $path || untrailingslashit( $path ) === $home ) {
			return '';
		}
		$path = untrailingslashit( $path );
		return preg_match( '#^/[A-Za-z0-9/_.~%-]{1,200}$#', $path ) ? $path : '';
	}

	/**
	 * From an answer of Varly: '1' when the snippet does nothing at all before consent, '0' when it
	 * may, '' when Varly didn't say.
	 *
	 * @param array<string, mixed> $body Decoded answer.
	 * @return string
	 */
	public static function consent_gate_of( array $body ) {
		if ( ! isset( $body['consent_gate'] ) || ! is_bool( $body['consent_gate'] ) ) {
			return '';
		}
		return $body['consent_gate'] ? '1' : '0';
	}

	/**
	 * Saves what Varly sent. A new order API key replaces the old one; without one, the old key stays
	 * only when it is still the same site (a key works for one site only).
	 *
	 * @param array{site_key: string, site_name: string, api_key: string, cdn_url: string, consent_gate?: string} $result Keys from Varly.
	 * @return void
	 */
	public static function save( array $result ) {
		$same_site = Varly_Settings::site_key() === $result['site_key'];
		$api_key   = '' !== $result['api_key'] ? $result['api_key'] : ( $same_site ? Varly_Settings::api_key() : '' );
		Varly_Settings::update(
			array(
				'site_key'     => $result['site_key'],
				'site_name'    => $result['site_name'],
				'api_key'      => $api_key,
				'cdn_url'      => $result['cdn_url'],
				'consent_gate' => isset( $result['consent_gate'] ) ? $result['consent_gate'] : '',
				'keep'         => isset( $result['keep'] ) && '1' === $result['keep'] ? '1' : '0',
				// Connected on this address: orders are sent from here (see Varly_Settings::is_copy()).
				'home'         => Varly_Settings::home_mark(),
			)
		);
		if ( ! $same_site ) {
			// What Settings → Varly says about orders belongs to the old site; the new site gets its
			// first full order list now, not with the next daily one.
			Varly_Settings::forget_site_state();
			if ( Varly_Order_List::enabled() ) {
				Varly_Order_List::start();
			}
		}
		// Pages in a page cache still carry the old snippet tag.
		Varly_Compat::purge_page_cache();
		// The cookie domains for Varly_Keep and the list for Varly_Prehide, right away.
		delete_transient( self::STATUS_TRANSIENT );
		self::status();
		Varly_Prehide::refresh();
	}

	/**
	 * Disconnect: forget the keys. The snippet disappears from the site; orders are no longer sent.
	 *
	 * @return void
	 */
	public static function disconnect() {
		self::require_admin();
		check_admin_referer( 'varly_disconnect' );
		$had_key = '' !== Varly_Settings::api_key();
		// A copy of the site (see Varly_Settings::is_copy()) has the order API key of the site it was
		// copied from, which still uses it: a copy never stops it.
		$copy    = Varly_Settings::is_copy();
		$revoked = $had_key && self::revoke_remote();
		Varly_Settings::update(
			array(
				'site_key'     => '',
				'site_name'    => '',
				'api_key'      => '',
				'consent_gate' => '',
				'home'         => '',
			)
		);
		Varly_Compat::purge_page_cache();
		if ( $had_key && $copy ) {
			self::notice( 'success', __( 'Disconnected. The Varly snippet is no longer on this site, and it sends no orders. This site looked like a copy, so the order API key keeps working for the site it was first connected on.', 'varly' ) );
		} elseif ( $had_key && ! $revoked ) {
			self::notice( 'warning', __( 'Disconnected. The Varly snippet is no longer on your site, and orders are no longer sent. Varly could not be reached to stop the order API key: it keeps working in Varly until you create a new one under Install → Connect your orders.', 'varly' ) );
		} else {
			self::notice( 'success', __( 'Disconnected. The Varly snippet is no longer on your site, and orders are no longer sent to Varly.', 'varly' ) );
		}
		self::back();
	}

	/**
	 * Asks Varly to stop the saved order API key (server to server, with that key itself). Never from
	 * a copy of the site (see Varly_Settings::is_copy()): the site it was copied from still uses the key.
	 *
	 * @return bool True when Varly confirmed.
	 */
	public static function revoke_remote() {
		$key     = Varly_Settings::site_key();
		$api_key = Varly_Settings::api_key();
		if ( '' === $key || '' === $api_key || Varly_Settings::is_copy() ) {
			return false;
		}
		$response = wp_remote_post(
			Varly_Settings::app_url() . '/api/wordpress/disconnect',
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'site_key' => $key ) ),
			)
		);
		return ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * "Check again": fetch the status from Varly now.
	 *
	 * @return void
	 */
	public static function refresh_status() {
		self::require_admin();
		check_admin_referer( 'varly_refresh_status' );
		delete_transient( self::STATUS_TRANSIENT );
		self::back();
	}

	/**
	 * What Varly knows about this site: tracking on or off, the last visit it received and, with the
	 * order API key, whether that key works. Cached for two minutes; only fetched for the settings page.
	 *
	 * @return array<string, mixed>|null Null without a site key.
	 */
	public static function status() {
		$key = Varly_Settings::site_key();
		if ( '' === $key ) {
			return null;
		}
		$cached = get_transient( self::STATUS_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['key'] ) && $cached['key'] === $key ) {
			return $cached;
		}
		$headers = array( 'Accept' => 'application/json' );
		$api_key = Varly_Settings::api_key();
		if ( '' !== $api_key ) {
			$headers['Authorization'] = 'Bearer ' . $api_key;
		}
		$response = wp_remote_get(
			// keep: the address for longer recognition in Safari (see Varly_Keep). Varly only uses it
			// together with the order API key; whether the feature is on comes back in the answer.
			add_query_arg( 'keep', rawurlencode( Varly_Keep::path() ), Varly_Settings::app_url() . '/api/wordpress/status/' . rawurlencode( $key ) ),
			array(
				'timeout' => 5,
				'headers' => $headers,
			)
		);
		$status = array(
			'key'     => $key,
			'reached' => false,
			'known'   => false,
		);
		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$body = is_array( $body ) ? $body : array();
			if ( 200 === $code ) {
				$status = array(
					'key'           => $key,
					'reached'       => true,
					'known'         => true,
					'tracking'      => ! empty( $body['tracking'] ),
					// Exact time only with the order API key; otherwise only "visits in the last 24 hours".
					'last_event_at' => isset( $body['last_event_at'] ) && is_string( $body['last_event_at'] ) ? strtotime( $body['last_event_at'] ) : false,
					'recent'        => ! empty( $body['recent'] ),
					'site_name'     => isset( $body['site_name'] ) && is_string( $body['site_name'] ) ? sanitize_text_field( $body['site_name'] ) : '',
					'orders_key'    => isset( $body['orders_key'] ) && is_string( $body['orders_key'] ) ? $body['orders_key'] : 'none',
				);
				// The domains the snippet sets its cookies on; Varly_Keep uses the same one.
				$domains = isset( $body['cookie_domains'] ) && is_array( $body['cookie_domains'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', array_filter( $body['cookie_domains'], 'is_string' ) ) ) ) : array();
				$state   = Varly_Settings::state();
				if ( ( isset( $state['cookie_domains'] ) ? $state['cookie_domains'] : array() ) !== $domains ) {
					Varly_Settings::note( array( 'cookie_domains' => $domains ) );
				}
				// Longer recognition in Safari: on or off as the owner set it in Varly.
				$keep = ! empty( $body['keep'] ) ? '1' : '0';
				if ( Varly_Settings::value( 'keep' ) !== $keep ) {
					Varly_Settings::update( array( 'keep' => $keep ) );
				}
				$gate = self::consent_gate_of( $body );
				if ( '' !== $gate && Varly_Settings::value( 'consent_gate' ) !== $gate ) {
					Varly_Settings::update( array( 'consent_gate' => $gate ) );
					// The snippet tag differs with this setting (see no_optimize_attributes()), and
					// pages in a page cache still carry the old tag.
					Varly_Compat::purge_page_cache();
				}
			} elseif ( 404 === $code ) {
				$status['reached'] = true;
			}
		}
		set_transient( self::STATUS_TRANSIENT, $status, 2 * MINUTE_IN_SECONDS );
		return $status;
	}
}
