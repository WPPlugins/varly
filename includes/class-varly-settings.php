<?php
/**
 * Settings: reading, validating and saving the plugin's options.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's settings, stored in one option (`varly_settings`), plus a small non-autoloaded
 * option (`varly_state`) with the last order sent and the last error, for the settings page.
 */
class Varly_Settings {

	/**
	 * Option with the settings.
	 */
	const OPTION = 'varly_settings';

	/**
	 * Option with what happened last (orders sent, errors). Not autoloaded.
	 */
	const STATE = 'varly_state';

	/**
	 * Default Varly address (the app: connecting, orders, status).
	 */
	const APP_URL = 'https://varly.ai';

	/**
	 * Default snippet address.
	 */
	const CDN_URL = 'https://cdn.varly.ai';

	/**
	 * All settings with their defaults.
	 *
	 * @return array<string, string>
	 */
	public static function defaults() {
		return array(
			'site_key'       => '',
			'site_name'      => '',
			'api_key'        => '',
			'app_url'        => self::APP_URL,
			'cdn_url'        => self::CDN_URL,
			'snippet'        => '1',
			'exclude_admins' => '0',
			// '1': leave the checkout out (no snippet on WooCommerce's checkout; the cart and the
			// "thank you" page still have it). Off by default: Varly also runs on the checkout.
			'skip_checkout'  => '0',
			// From Varly: '1' when the owner turned on "Recognize returning Safari visitors for longer
			// than 7 days" for this site (Settings → A/B testing in Varly). Only then this server keeps
			// a copy of the visitor ID in a cookie it sets itself (see Varly_Keep). Off until then.
			'keep'           => '0',
			// From Varly: '1' when the snippet does nothing at all before consent, '0' when it may
			// (consent not required, or an option for visitors without consent is on), '' unknown.
			'consent_gate'   => '',
			// Time (Unix) since when the plugin marks each order's Varly fields with the order's own
			// number; see Varly_WooCommerce::owns_fields(). Set once by the plugin.
			'bound_since'    => '',
			// The address of this site when it was connected to Varly (host and path, see
			// home_mark()). A copy of the site on another address, such as a staging site, sends
			// no orders. Set by the plugin.
			'home'           => '',
			// The site key that orders sent before version 1.3.1 went to (those orders don't carry
			// it themselves; see Varly_WooCommerce::for_this_site()). Set once by the plugin.
			'orders_site'    => '',
		);
	}

	/**
	 * The saved settings, completed with the defaults.
	 *
	 * @return array<string, string>
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		return array_map( 'strval', array_intersect_key( $all, self::defaults() ) );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return string
	 */
	public static function value( $key ) {
		$all = self::get();
		return isset( $all[ $key ] ) ? $all[ $key ] : '';
	}

	/**
	 * The site key, or '' when none is saved (or it is not valid).
	 *
	 * @return string
	 */
	public static function site_key() {
		return self::clean_site_key( self::value( 'site_key' ) );
	}

	/**
	 * The order API key, or ''.
	 *
	 * @return string
	 */
	public static function api_key() {
		return self::clean_api_key( self::value( 'api_key' ) );
	}

	/**
	 * Varly's address. A developer can set VARLY_APP_URL in wp-config.php (for example for a test setup).
	 *
	 * @return string
	 */
	public static function app_url() {
		if ( defined( 'VARLY_APP_URL' ) ) {
			return self::clean_url( constant( 'VARLY_APP_URL' ), self::APP_URL );
		}
		return self::clean_url( self::value( 'app_url' ), self::APP_URL );
	}

	/**
	 * Address the snippet loads from. A developer can set VARLY_CDN_URL in wp-config.php.
	 *
	 * @return string
	 */
	public static function cdn_url() {
		if ( defined( 'VARLY_CDN_URL' ) ) {
			return self::clean_url( constant( 'VARLY_CDN_URL' ), self::CDN_URL );
		}
		return self::clean_url( self::value( 'cdn_url' ), self::CDN_URL );
	}

	/**
	 * A mark of this site's own address: a hash of the host (without www), the port and the path.
	 * The scheme is left out, so a move from http to https changes nothing.
	 *
	 * By default the address in WordPress's settings (the option `home`, which WP_HOME and a copy of
	 * the database change), not home_url(): language plugins filter that one per page, for example
	 * TranslatePress gives /nl/ on Dutch pages.
	 *
	 * @param string|null $url An address, or null for the site's address in its settings.
	 * @return string
	 */
	public static function home_mark( $url = null ) {
		$url  = null === $url ? (string) get_option( 'home' ) : (string) $url;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$port = (string) wp_parse_url( $url, PHP_URL_PORT );
		$path = untrailingslashit( strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return hash( 'sha256', $host . ( '' !== $port ? ':' . $port : '' ) . $path );
	}

	/**
	 * Is this site a copy of the site that was connected to Varly, on another address? A staging
	 * site made by copying the database has the same keys as the live shop. Such a copy sends no
	 * orders and no order list, until someone clicks Connect to Varly on the copy itself.
	 *
	 * @return bool
	 */
	public static function is_copy() {
		$saved = self::value( 'home' );
		if ( '' === $saved ) {
			return false;
		}
		// The address in the settings, or the address as plugins filter it: a site connected with a
		// version before 1.3.1 noted the second one (a filter that changes it on every page then
		// changed the mark too). A copy has another address in both.
		return ! hash_equals( $saved, self::home_mark() ) && ! hash_equals( $saved, self::home_mark( home_url( '/' ) ) );
	}

	/**
	 * Is the site connected (a valid site key is saved)?
	 *
	 * @return bool
	 */
	public static function connected() {
		return '' !== self::site_key();
	}

	/**
	 * Does Varly do nothing at all before consent on this site? Only then may the snippet be marked so
	 * that a cookie banner's automatic blocking leaves it alone. Unknown counts as no.
	 *
	 * @return bool
	 */
	public static function consent_gated() {
		return '1' === self::value( 'consent_gate' );
	}

	/**
	 * Saves some settings; the others stay as they are.
	 *
	 * @param array<string, string> $changes Settings to change.
	 * @return void
	 */
	public static function update( array $changes ) {
		update_option( self::OPTION, array_merge( self::get(), $changes ) );
		delete_transient( Varly_Connect::STATUS_TRANSIENT );
	}

	/**
	 * A site key (`pk_…`). Also accepts the whole snippet or its address and takes the key out of it.
	 *
	 * @param mixed $value Input.
	 * @return string The key, or '' when it is not valid.
	 */
	public static function clean_site_key( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( preg_match( '#/s/(pk_[A-Za-z0-9_]{6,64})\.js#', $value, $m ) ) {
			$value = $m[1];
		}
		return preg_match( '/^pk_[A-Za-z0-9_]{6,64}$/', $value ) ? $value : '';
	}

	/**
	 * An order API key (`sk_…`).
	 *
	 * @param mixed $value Input.
	 * @return string The key, or '' when it is not valid.
	 */
	public static function clean_api_key( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^sk_[A-Za-z0-9_-]{16,200}$/', $value ) ? $value : '';
	}

	/**
	 * A visitor or session ID from Varly: letters, digits, - and _.
	 *
	 * @param mixed $value Input.
	 * @return string The ID, or ''.
	 */
	public static function clean_id( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $value ) ? $value : '';
	}

	/**
	 * An http(s) address without a trailing slash, or the fallback.
	 *
	 * @param mixed  $value    Input.
	 * @param string $fallback Address when the input is not valid.
	 * @return string
	 */
	public static function clean_url( $value, $fallback ) {
		$url = esc_url_raw( is_string( $value ) ? trim( $value ) : '', array( 'https', 'http' ) );
		return '' !== $url ? untrailingslashit( $url ) : $fallback;
	}

	/**
	 * Sanitize callback of the option (register_setting). Runs for the settings form, and for every
	 * update_option() call.
	 *
	 * From the settings form (marked with `_form`): an empty order API key keeps the saved one,
	 * and a key that is not valid keeps the saved one with an error message. From code: every field
	 * is checked and kept as given.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, string>
	 */
	public static function sanitize( $input ) {
		$in  = is_array( $input ) ? $input : array();
		$old = self::get();

		if ( empty( $in['_form'] ) ) {
			$out = self::defaults();
			foreach ( $out as $key => $default ) {
				if ( ! isset( $in[ $key ] ) ) {
					$out[ $key ] = isset( $old[ $key ] ) ? $old[ $key ] : $default;
				}
			}
			if ( isset( $in['site_key'] ) ) {
				$out['site_key'] = self::clean_site_key( $in['site_key'] );
			}
			if ( isset( $in['api_key'] ) ) {
				$out['api_key'] = self::clean_api_key( $in['api_key'] );
			}
			if ( isset( $in['site_name'] ) ) {
				$out['site_name'] = mb_substr( sanitize_text_field( (string) $in['site_name'] ), 0, 200 );
			}
			if ( isset( $in['app_url'] ) ) {
				$out['app_url'] = self::clean_url( $in['app_url'], self::APP_URL );
			}
			if ( isset( $in['cdn_url'] ) ) {
				$out['cdn_url'] = self::clean_url( $in['cdn_url'], self::CDN_URL );
			}
			foreach ( array( 'snippet', 'exclude_admins', 'skip_checkout', 'keep' ) as $flag ) {
				$value        = isset( $in[ $flag ] ) ? $in[ $flag ] : $out[ $flag ];
				$out[ $flag ] = '1' === (string) $value ? '1' : '0';
			}
			if ( isset( $in['consent_gate'] ) ) {
				$out['consent_gate'] = in_array( (string) $in['consent_gate'], array( '1', '0' ), true ) ? (string) $in['consent_gate'] : '';
			}
			if ( isset( $in['bound_since'] ) ) {
				$out['bound_since'] = preg_match( '/^[1-9][0-9]{0,11}$/', (string) $in['bound_since'] ) ? (string) $in['bound_since'] : '';
			}
			if ( isset( $in['home'] ) ) {
				$out['home'] = preg_match( '/^[a-f0-9]{64}$/', (string) $in['home'] ) ? (string) $in['home'] : '';
			}
			if ( isset( $in['orders_site'] ) ) {
				$out['orders_site'] = self::clean_site_key( $in['orders_site'] );
			}
			return $out;
		}

		// The settings form.
		$out = $old;

		$raw_site = isset( $in['site_key'] ) ? trim( (string) $in['site_key'] ) : $old['site_key'];
		if ( '' === $raw_site ) {
			$out['site_key'] = '';
		} else {
			$site = self::clean_site_key( $raw_site );
			if ( '' === $site ) {
				add_settings_error( self::OPTION, 'varly_site_key', __( 'That site key is not valid. It starts with pk_, as in the Varly snippet. Your saved site key was kept.', 'varly' ) );
			} else {
				$out['site_key'] = $site;
			}
		}
		if ( $out['site_key'] !== $old['site_key'] ) {
			// Another site: the name and the settings from Varly we had belong to the old one.
			$out['site_name']    = '';
			$out['consent_gate'] = '';
			$out['keep']         = '0';
			self::forget_site_state();
		}

		$raw_api = isset( $in['api_key'] ) ? trim( (string) $in['api_key'] ) : '';
		if ( '' !== $raw_api ) {
			$api = self::clean_api_key( $raw_api );
			if ( '' === $api ) {
				add_settings_error( self::OPTION, 'varly_api_key', __( 'That order API key is not valid. It starts with sk_. Your saved key was kept.', 'varly' ) );
			} else {
				$out['api_key'] = $api;
			}
		}
		if ( $out['site_key'] !== $old['site_key'] && $out['api_key'] === $old['api_key'] ) {
			// An order API key works for one site only: the saved one belongs to the old site.
			$out['api_key'] = '';
		}

		$out['snippet']        = empty( $in['snippet'] ) ? '0' : '1';
		$out['exclude_admins'] = empty( $in['exclude_admins'] ) ? '0' : '1';
		$out['skip_checkout']  = empty( $in['skip_checkout'] ) ? '0' : '1';

		delete_transient( Varly_Connect::STATUS_TRANSIENT );
		return $out;
	}

	/**
	 * What happened last: the last order sent and the last error.
	 *
	 * @return array<string, mixed>
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Connected to another Varly site: the last order sent, the last error and the last order list
	 * in the state belong to the old site. Settings → Varly would show them for the new one, and the
	 * next order list would only hold the orders that changed.
	 *
	 * @return void
	 */
	public static function forget_site_state() {
		$state = self::state();
		foreach ( array( 'last_sent', 'last_order', 'last_error', 'list_started', 'list_done', 'list_ok', 'list_from', 'list_error' ) as $key ) {
			unset( $state[ $key ] );
		}
		update_option( self::STATE, $state, false );
	}

	/**
	 * Notes something in the state.
	 *
	 * @param array<string, mixed> $changes Fields to set.
	 * @return void
	 */
	public static function note( array $changes ) {
		update_option( self::STATE, array_merge( self::state(), $changes ), false );
	}
}
