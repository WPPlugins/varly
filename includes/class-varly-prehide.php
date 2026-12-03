<?php
/**
 * "Hide before the page is drawn": an optional choice in Varly (Settings → A/B testing).
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints a short list and a small script in the <head>, before the snippet, only when the site
 * owner chose this in Varly and a test is running.
 *
 * Without it (the default) the snippet loads beside the page and hides the parts a test changes
 * once it is there. On a slow connection the snippet can arrive after the page is drawn, and the
 * visitor then sees the original for a moment. With this choice, the parts of the page that a
 * running test changes stay invisible from the very first moment, only on the pages where that
 * test runs, until the snippet has loaded: at most 1.5 seconds, also when the snippet never loads
 * (the limit is in the CSS itself). With the other choice in Varly ("hide the whole page") the same
 * script hides the page instead. It sets no cookie, stores nothing and sends nothing.
 *
 * The list comes from Varly (the same public address that serves the snippet) and is kept in an
 * option, refreshed every five minutes by WP-Cron. Pages in a page cache carry the list they were
 * made with, so the cache is emptied when the list changes. An outdated list does no harm: the
 * snippet removes the rule the moment it starts.
 */
class Varly_Prehide {

	/**
	 * The option with the list: array( 'json' => string, 'at' => int ).
	 */
	const OPTION = 'varly_prehide';

	/**
	 * The task that fetches the list.
	 */
	const REFRESH = 'varly_refresh_prehide';

	/**
	 * Name of the five-minute schedule.
	 */
	const SCHEDULE = 'varly_five_minutes';

	/**
	 * A list larger than this is not put in every page.
	 */
	const MAX_BYTES = 16000;

	/**
	 * A list older than this is no longer printed (Varly could not be reached for a day).
	 */
	const MAX_AGE = DAY_IN_SECONDS;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- five minutes, one small request, only while connected.
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::REFRESH, array( __CLASS__, 'refresh' ) );
		// After the consent bridge (same priority, added earlier) and before the snippet (priority 1).
		add_action( 'wp_head', array( __CLASS__, 'print_script' ), 0 );
	}

	/**
	 * Adds the five-minute schedule.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function schedules( $schedules ) {
		if ( is_array( $schedules ) && ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every five minutes (Varly)', 'varly' ),
			);
		}
		return $schedules;
	}

	/**
	 * Keeps the task in place while the site is connected.
	 *
	 * @return void
	 */
	public static function schedule() {
		$next = wp_next_scheduled( self::REFRESH );
		if ( Varly_Settings::connected() && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::REFRESH );
		} elseif ( ! Varly_Settings::connected() && $next ) {
			wp_clear_scheduled_hook( self::REFRESH );
			delete_option( self::OPTION );
		}
	}

	/**
	 * Checks a selector list: text that is safe inside a style rule.
	 *
	 * @param mixed $value Input.
	 * @return bool
	 */
	private static function is_selectors( $value ) {
		return is_string( $value ) && strlen( $value ) <= 4000 && ! preg_match( '/[{}<;@\\\\]/', $value );
	}

	/**
	 * Checks what Varly sent and turns it into the JSON that goes in the page: only the fields the
	 * script reads, each of the expected kind. '' when there is nothing to hide.
	 *
	 * @param mixed $data Decoded answer.
	 * @return string
	 */
	public static function clean( $data ) {
		if ( ! is_array( $data ) || empty( $data['t'] ) || ! is_array( $data['t'] ) ) {
			return '';
		}
		$rows = array();
		foreach ( array_slice( $data['t'], 0, 200 ) as $row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 0, $row ) || ! isset( $row[1] ) || ! self::is_selectors( $row[1] ) ) {
				continue;
			}
			$key = is_string( $row[0] ) && strlen( $row[0] ) <= 500 ? $row[0] : null;
			$out = array( $key, $row[1] );
			if ( isset( $row[2] ) && is_array( $row[2] ) ) {
				$out[] = array_values( array_intersect( array_map( 'strval', $row[2] ), array( 'desktop', 'mobile', 'tablet' ) ) );
			}
			$rows[] = $out;
		}
		if ( empty( $rows ) ) {
			return '';
		}
		$clean = array(
			'v' => isset( $data['v'] ) && is_string( $data['v'] ) ? substr( preg_replace( '/[^a-z0-9]/', '', $data['v'] ), 0, 20 ) : '',
			't' => $rows,
		);
		if ( isset( $data['r'] ) && is_array( $data['r'] ) ) {
			$rules = array();
			foreach ( array_slice( $data['r'], 0, 50 ) as $rule ) {
				if ( is_array( $rule ) && isset( $rule['pattern'], $rule['replace'] ) && is_string( $rule['pattern'] ) && is_string( $rule['replace'] ) ) {
					$rules[] = array(
						'pattern' => $rule['pattern'],
						'replace' => $rule['replace'],
					);
				}
			}
			if ( ! empty( $rules ) ) {
				$clean['r'] = $rules;
			}
		}
		if ( isset( $data['l'] ) && is_array( $data['l'] ) ) {
			$literal = array_values( array_filter( array_slice( $data['l'], 0, 50 ), 'is_string' ) );
			if ( ! empty( $literal ) ) {
				$clean['l'] = $literal;
			}
		}
		foreach ( array( 'a', 'p' ) as $flag ) {
			if ( isset( $data[ $flag ] ) && 1 === $data[ $flag ] ) {
				$clean[ $flag ] = 1;
			}
		}
		if ( isset( $data['ms'] ) && is_int( $data['ms'] ) ) {
			$clean['ms'] = max( 200, min( 4000, $data['ms'] ) );
		}
		// JSON_HEX_TAG: a "<" can never close the script tag it is printed in.
		$json = wp_json_encode( $clean, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
		return is_string( $json ) && strlen( $json ) <= self::MAX_BYTES ? $json : '';
	}

	/**
	 * The saved list as JSON, or '' when there is none, it is too old, or the site is not connected.
	 *
	 * @return string
	 */
	public static function json() {
		$saved = get_option( self::OPTION );
		if ( ! Varly_Settings::connected() || ! is_array( $saved ) || empty( $saved['json'] ) || ! is_string( $saved['json'] ) ) {
			return '';
		}
		$at = isset( $saved['at'] ) ? (int) $saved['at'] : 0;
		return time() - $at <= self::MAX_AGE ? $saved['json'] : '';
	}

	/**
	 * Fetches the list from Varly and saves it. When it changed, pages in a page cache are emptied:
	 * they carry the old list.
	 *
	 * @return bool True when Varly answered.
	 */
	public static function refresh() {
		$key = Varly_Settings::site_key();
		if ( '' === $key ) {
			return false;
		}
		$response = wp_remote_get(
			Varly_Settings::cdn_url() . '/p/' . rawurlencode( $key ) . '.json',
			array(
				'timeout' => 5,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$json  = self::clean( json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
		$saved = get_option( self::OPTION );
		$old   = is_array( $saved ) && isset( $saved['json'] ) && is_string( $saved['json'] ) ? $saved['json'] : '';
		update_option(
			self::OPTION,
			array(
				'json' => $json,
				'at'   => time(),
			)
		);
		if ( $old !== $json ) {
			Varly_Compat::purge_page_cache();
		}
		return true;
	}

	/**
	 * The script as printed: the minified copy of the same source the Shopify app and Varly's
	 * install page use (assets/js/varly-prehide.js is the readable version).
	 *
	 * @return string
	 */
	public static function code() {
		$path   = plugin_dir_path( VARLY_FILE ) . 'assets/js/varly-prehide.min.js';
		$script = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin, not a remote address.
		return is_string( $script ) ? trim( $script ) : '';
	}

	/**
	 * Prints the list and the script in the <head>, on the pages where the snippet is printed and
	 * only when there is a list.
	 *
	 * @return void
	 */
	public static function print_script() {
		if ( ! Varly_Snippet::should_print() ) {
			return;
		}
		$json = self::json();
		$code = '' !== $json ? self::code() : '';
		if ( '' === $code ) {
			return;
		}
		wp_print_inline_script_tag(
			'window.__varlyPH=' . $json . ';' . $code,
			array_merge( array( 'id' => 'varly-prehide-js' ), Varly_Snippet::no_optimize_attributes() )
		);
	}
}
