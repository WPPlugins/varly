<?php
/**
 * Plugin Name:       Varly
 * Plugin URI:        https://varly.ai/help/install-woocommerce-wordpress
 * Description:       Heatmaps, recordings, surveys and A/B tests by Varly. Adds the Varly snippet to your site and, with WooCommerce, sends your orders to Varly.
 * Version:           1.4.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Varly
 * Author URI:        https://varly.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       varly
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package Varly
 */

/*
 * Varly for WordPress is free software: you can redistribute it and/or modify it under the terms
 * of the GNU General Public License as published by the Free Software Foundation, either version 2
 * of the License, or (at your option) any later version.
 *
 * Varly for WordPress is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
 * without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this plugin. If not,
 * see https://www.gnu.org/licenses/gpl-2.0.html.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VARLY_VERSION', '1.4.1' );
define( 'VARLY_FILE', __FILE__ );
define( 'VARLY_DIR', plugin_dir_path( __FILE__ ) );

require_once VARLY_DIR . 'includes/class-varly-settings.php';
require_once VARLY_DIR . 'includes/class-varly-snippet.php';
require_once VARLY_DIR . 'includes/class-varly-compat.php';
require_once VARLY_DIR . 'includes/class-varly-consent.php';
require_once VARLY_DIR . 'includes/class-varly-prehide.php';
require_once VARLY_DIR . 'includes/class-varly-keep.php';
require_once VARLY_DIR . 'includes/class-varly-connect.php';
require_once VARLY_DIR . 'includes/class-varly-admin.php';
require_once VARLY_DIR . 'includes/class-varly-woocommerce.php';
require_once VARLY_DIR . 'includes/class-varly-order-list.php';

register_deactivation_hook( __FILE__, 'varly_deactivate' );

/**
 * Deactivated: no background tasks stay behind. Without the plugin they would run for nothing every
 * five minutes, or fail every day in WooCommerce's list of scheduled actions. Orders that were still
 * waiting to be sent are not sent. Activated again, the plugin plans its tasks again by itself.
 *
 * @return void
 */
function varly_deactivate() {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'varly' );
	}
	foreach ( array( 'varly_send_order', 'varly_void_order', 'varly_send_order_list', 'varly_order_list_daily', 'varly_refresh_consent', 'varly_refresh_prehide' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}
}

Varly_Snippet::init();
Varly_Compat::init();
Varly_Consent::init();
Varly_Prehide::init();
Varly_Keep::init();
Varly_Connect::init();
Varly_Admin::init();
Varly_WooCommerce::init();
Varly_Order_List::init();
