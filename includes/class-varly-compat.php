<?php
/**
 * Caching, speed and cookie-banner plugins: keep them from delaying, combining or blocking Varly.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Speed plugins can delay scripts until the first click, defer them or combine them into one file.
 * For Varly that means missing visitors who leave quickly, and flicker: the original page shows
 * before an A/B test changes it. The snippet tag carries attributes these plugins read (see
 * Varly_Snippet::no_optimize_attributes()); this class adds Varly to their exclusion lists as well,
 * through each plugin's own filter, for the settings those attributes don't cover.
 *
 * Each filter below exists in the plugin named next to it. A filter of a plugin that is not
 * installed is simply never called.
 */
class Varly_Compat {

	/**
	 * Handles of the plugin's own scripts.
	 */
	const HANDLES = array( 'varly-woocommerce', 'varly-checkout' );

	/**
	 * A word that only occurs in the plugin's inline script (the consent bridge), for exclusion lists
	 * that also look inside inline scripts.
	 */
	const INLINE_MARK = 'varlyConsentBridge';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		$lists = array(
			// WP Rocket: Delay JavaScript execution, Load JavaScript deferred, Minify/Combine JavaScript.
			'rocket_delay_js_exclusions',
			'rocket_exclude_defer_js',
			'rocket_exclude_js',
			'rocket_minify_excluded_external_js',
			// LiteSpeed Cache: JS minify/combine/defer excludes, and the same in Guest Mode.
			'litespeed_optimize_js_excludes',
			'litespeed_optm_js_defer_exc',
			'litespeed_optm_gm_js_exc',
			// Autoptimize: one comma-separated list for aggregate and defer.
			'autoptimize_filter_js_exclude',
			// SiteGround Speed Optimizer: combine (external and own files, and inline scripts).
			'sgo_javascript_combine_excluded_external_paths',
			'sgo_javascript_combine_excluded_internal_paths',
			'sgo_javascript_combine_excluded_inline_content',
			// Perfmatters: Delay JavaScript, Defer JavaScript, Minify JavaScript.
			'perfmatters_delay_js_exclusions',
			'perfmatters_defer_js_exclusions',
			'perfmatters_minify_js_exclusions',
			// Hummingbird: Delay JavaScript execution.
			'wphb_delay_js_exclusions',
			// WP-Optimize: Minify (files that are never minified or combined).
			'wp-optimize-minify-default-exclusions',
			// FlyingPress: Delay JavaScript, Defer JavaScript, Minify JavaScript.
			'flying_press_exclude_from_delay:js',
			'flying_press_exclude_from_defer:js',
			'flying_press_exclude_from_minify:js',
			// Breeze: Minify and Group JavaScript (one comma-separated list). Its Delay JavaScript
			// leaves scripts with data-noptimize alone, which the snippet has.
			'breeze_filter_js_exclude',
		);
		foreach ( $lists as $hook ) {
			add_filter( $hook, array( __CLASS__, 'exclude' ) );
		}

		// Complianz: scripts it never blocks. Only when the snippet waits for consent itself.
		add_filter( 'cmplz_whitelisted_script_tags', array( __CLASS__, 'complianz_whitelist' ) );

		// SiteGround Speed Optimizer: by script handle (minify, defer) and by script id (combine).
		add_filter( 'sgo_js_minify_exclude', array( __CLASS__, 'exclude_handles' ) );
		add_filter( 'sgo_js_async_exclude', array( __CLASS__, 'exclude_handles' ) );
		add_filter( 'sgo_javascript_combine_exclude_ids', array( __CLASS__, 'exclude_ids' ) );
		// W3 Total Cache: Minify, per script tag.
		add_filter( 'w3tc_minify_js_do_tag_minification', array( __CLASS__, 'w3tc_tag' ), 10, 2 );
		// Hummingbird: Asset Optimization, per handle.
		add_filter( 'wphb_minify_resource', array( __CLASS__, 'hummingbird_resource' ), 10, 3 );
		add_filter( 'wphb_combine_resource', array( __CLASS__, 'hummingbird_resource' ), 10, 3 );

		// The plugin's own scripts get the same attributes as the snippet.
		add_filter( 'script_loader_tag', array( __CLASS__, 'tag_attributes' ), 10, 2 );
	}

	/**
	 * What identifies Varly's scripts: the snippet's address, the plugin's own script folder, and the
	 * plugin's inline script.
	 *
	 * @return string[]
	 */
	public static function patterns() {
		$patterns = array();
		$host     = wp_parse_url( Varly_Settings::cdn_url(), PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$port       = wp_parse_url( Varly_Settings::cdn_url(), PHP_URL_PORT );
			$patterns[] = $host . ( $port ? ':' . $port : '' ) . '/s/';
			// Some lists (WP Rocket's external files) compare the host name only.
			$patterns[] = $host;
		}
		$patterns[] = '/varly/assets/js/';
		$patterns[] = self::INLINE_MARK;
		return $patterns;
	}

	/**
	 * Adds Varly to an exclusion list: an array, or a comma-separated string (Autoptimize).
	 *
	 * @param mixed $items The list.
	 * @return mixed
	 */
	public static function exclude( $items ) {
		$add = self::patterns();
		if ( is_string( $items ) ) {
			$current = array_filter( array_map( 'trim', explode( ',', $items ) ) );
			return implode( ', ', array_unique( array_merge( $current, $add ) ) );
		}
		if ( ! is_array( $items ) ) {
			$items = array();
		}
		return array_values( array_unique( array_merge( $items, $add ) ) );
	}

	/**
	 * Empties the page cache of the caching plugins the plugin knows, after something changed that
	 * is printed in every page (the snippet tag). Each call is that plugin's own public way to clear
	 * its cache; nothing happens when the plugin is not active.
	 *
	 * @return void
	 */
	public static function purge_page_cache() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the caching plugins' own hooks.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain(); // WP Rocket.
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' ); // LiteSpeed Cache.
		}
		if ( function_exists( 'w3tc_flush_posts' ) ) {
			w3tc_flush_posts(); // W3 Total Cache.
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache(); // WP Super Cache.
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache(); // SiteGround Speed Optimizer.
		}
		if ( function_exists( 'wpo_cache_flush' ) ) {
			wpo_cache_flush(); // WP-Optimize.
		}
		if ( has_action( 'breeze_clear_all_cache' ) ) {
			do_action( 'breeze_clear_all_cache' ); // Breeze.
		}
		if ( has_action( 'wphb_clear_page_cache' ) ) {
			do_action( 'wphb_clear_page_cache' ); // Hummingbird.
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true ); // WP Fastest Cache.
		}
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall(); // Autoptimize.
		}
		// phpcs:enable
		/**
		 * Fires when the Varly snippet tag changed, so another page cache can be emptied too.
		 */
		do_action( 'varly_purge_page_cache' );
	}

	/**
	 * Complianz: never block Varly, but only when Varly does nothing at all before consent on this
	 * site. Otherwise Complianz keeps blocking it until consent, as before.
	 *
	 * @param mixed $items Script tags Complianz never blocks.
	 * @return mixed
	 */
	public static function complianz_whitelist( $items ) {
		return Varly_Settings::consent_gated() ? self::exclude( $items ) : $items;
	}

	/**
	 * Adds the plugin's script handles to a list of handles.
	 *
	 * @param mixed $handles The list.
	 * @return array
	 */
	public static function exclude_handles( $handles ) {
		return array_values( array_unique( array_merge( is_array( $handles ) ? $handles : array(), self::HANDLES ) ) );
	}

	/**
	 * Adds the id attributes of the plugin's script tags (WordPress adds "-js" to the handle).
	 *
	 * @param mixed $ids The list.
	 * @return array
	 */
	public static function exclude_ids( $ids ) {
		// The consent bridge is printed inline, with this id.
		$own = array( 'varly-consent-js' );
		foreach ( self::HANDLES as $handle ) {
			$own[] = $handle . '-js';
		}
		return array_values( array_unique( array_merge( is_array( $ids ) ? $ids : array(), $own ) ) );
	}

	/**
	 * Is this a script tag or address of Varly?
	 *
	 * @param string $text Tag or address.
	 * @return bool
	 */
	public static function is_varly( $text ) {
		foreach ( self::patterns() as $pattern ) {
			if ( false !== strpos( (string) $text, $pattern ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * W3 Total Cache: don't minify or combine Varly's scripts.
	 *
	 * @param bool   $minify     Minify this tag.
	 * @param string $script_tag The script tag.
	 * @return bool
	 */
	public static function w3tc_tag( $minify, $script_tag ) {
		return self::is_varly( $script_tag ) ? false : $minify;
	}

	/**
	 * Hummingbird: don't minify or combine the plugin's scripts.
	 *
	 * @param bool   $action Minify or combine.
	 * @param string $handle Script handle.
	 * @param string $type   'scripts' or 'styles'.
	 * @return bool
	 */
	public static function hummingbird_resource( $action, $handle, $type ) {
		return 'scripts' === $type && in_array( $handle, self::HANDLES, true ) ? false : $action;
	}

	/**
	 * The plugin's own script tags get the same "leave me alone" attributes as the snippet.
	 *
	 * @param string $tag    The script tag.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public static function tag_attributes( $tag, $handle ) {
		if ( ! in_array( $handle, self::HANDLES, true ) ) {
			return $tag;
		}
		$attributes = '';
		foreach ( Varly_Snippet::no_optimize_attributes() as $name => $value ) {
			$attributes .= true === $value ? ' ' . $name : sprintf( ' %s="%s"', $name, esc_attr( $value ) );
		}
		return preg_replace( '/<script(?=[\s>])/', '<script' . $attributes, $tag );
	}
}
