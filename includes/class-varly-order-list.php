<?php
/**
 * WooCommerce: the daily order list for Varly's revenue check ("Is your revenue right?").
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Once a day the plugin tells Varly what the shop itself recorded: per order the number, the time,
 * the total, tax, shipping, refunded amount, currency and status. Varly compares that with the
 * orders it received and names the cause of every difference. No names, addresses, email addresses,
 * products or payment details.
 *
 * The first list covers the last 90 days; after that only orders that changed since the last list
 * that Varly received in full. It is sent in the background in pages, so a busy shop never waits on
 * it. Orders in the trash are in the list as canceled. A copy of the site on another address (see
 * Varly_Settings::is_copy()) sends no list.
 */
class Varly_Order_List {

	/**
	 * Hooks: the daily start and one page of a list.
	 */
	const DAILY = 'varly_order_list_daily';
	const PAGE  = 'varly_send_order_list';

	/**
	 * How far back the first list goes, and how many orders go in one request.
	 */
	const DAYS     = 90;
	const PER_PAGE = 200;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::DAILY, array( __CLASS__, 'start' ) );
		add_action( self::PAGE, array( __CLASS__, 'send_page' ), 10, 5 );
		add_action( 'admin_post_varly_send_order_list', array( __CLASS__, 'send_now' ) );
	}

	/**
	 * Does this site send a list? Only with WooCommerce and an order API key.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Varly_WooCommerce::active() && '' !== Varly_Settings::site_key() && '' !== Varly_Settings::api_key() && ! Varly_Settings::is_copy();
	}

	/**
	 * Keeps the daily task in place while the site sends orders, and removes it otherwise. With Action
	 * Scheduler (part of WooCommerce) when available, otherwise WP-Cron.
	 *
	 * @return void
	 */
	public static function schedule() {
		$with_as = function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' );
		if ( ! self::enabled() ) {
			if ( $with_as && as_has_scheduled_action( self::DAILY, array(), Varly_WooCommerce::GROUP ) ) {
				as_unschedule_all_actions( self::DAILY, array(), Varly_WooCommerce::GROUP );
			}
			if ( wp_next_scheduled( self::DAILY ) ) {
				wp_clear_scheduled_hook( self::DAILY );
			}
			return;
		}
		if ( $with_as ) {
			if ( ! as_has_scheduled_action( self::DAILY, array(), Varly_WooCommerce::GROUP ) ) {
				// The first one a few minutes after connecting, then once a day.
				as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, DAY_IN_SECONDS, self::DAILY, array(), Varly_WooCommerce::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', self::DAILY );
		}
	}

	/**
	 * Schedules one page of a list.
	 *
	 * @param int $page    Page number (1 = first).
	 * @param int $since   Unix time: orders placed (full list) or changed (update) since then.
	 * @param int $full    1 for a full list, 0 for an update.
	 * @param int $attempt Attempt number (1 = first).
	 * @param int $delay   Seconds from now.
	 * @param int $started Unix time this list began.
	 * @return void
	 */
	private static function queue_page( $page, $since, $full, $attempt = 1, $delay = 0, $started = 0 ) {
		$args = array( (int) $page, (int) $since, (int) $full, (int) $attempt, (int) $started );
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_enqueue_async_action' ) ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, self::PAGE, $args, Varly_WooCommerce::GROUP );
			} else {
				as_enqueue_async_action( self::PAGE, $args, Varly_WooCommerce::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + $delay, self::PAGE, $args );
	}

	/**
	 * From when an update must list changed orders: the moment the last list that Varly received in
	 * full began, with a day of overlap. A list that failed doesn't count, so the changes of that
	 * day are in the next one. 0: no list arrived in full yet (send the full list).
	 *
	 * Lists sent by a version before 1.2.1 only noted when they finished ('list_done'), and that a
	 * list began ('list_started', also for a list that then failed): the earlier of the two is safe.
	 *
	 * @param array<string, mixed> $state The plugin's saved state.
	 * @return int Unix time, or 0.
	 */
	public static function update_since( array $state ) {
		if ( empty( $state['list_done'] ) ) {
			return 0;
		}
		if ( ! empty( $state['list_ok'] ) ) {
			$from = (int) $state['list_ok'];
		} else {
			$from = min( (int) $state['list_done'], isset( $state['list_started'] ) ? (int) $state['list_started'] : (int) $state['list_done'] );
		}
		return $from > 0 ? $from - DAY_IN_SECONDS : 0;
	}

	/**
	 * Starts a list: the first time (or with $full) every order of the last 90 days, after that the
	 * orders that changed since the last list that arrived in full began, with a day of overlap.
	 *
	 * @param bool $full Send the full list again.
	 * @return void
	 */
	public static function start( $full = false ) {
		if ( ! self::enabled() ) {
			return;
		}
		$state = Varly_Settings::state();
		$since = self::update_since( $state );
		$key   = isset( $state['list_key'] ) ? (string) $state['list_key'] : '';
		// Another Varly site or a first list: start over with the full list.
		$full = $full || 0 === $since || Varly_Settings::site_key() !== $key;
		$now  = time();
		Varly_Settings::note(
			array(
				'list_started' => $now,
				'list_key'     => Varly_Settings::site_key(),
				'list_error'   => null,
			)
		);
		self::queue_page( 1, $full ? $now - self::DAYS * DAY_IN_SECONDS : $since, $full ? 1 : 0, 1, 0, $now );
	}

	/**
	 * "Send order list to Varly now" on Settings → Varly.
	 *
	 * @return void
	 */
	public static function send_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'varly' ), 403 );
		}
		check_admin_referer( 'varly_send_order_list' );
		if ( self::enabled() ) {
			self::start( true );
			Varly_Connect::notice( 'success', __( 'Your order list is being sent to Varly in the background. Varly shows the comparison within a few minutes.', 'varly' ) );
		}
		wp_safe_redirect( Varly_Connect::settings_url() );
		exit;
	}

	/**
	 * How Varly should read the status of an order: paid, unpaid, cancelled or refunded.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public static function status_of( $order ) {
		if ( $order->has_status( array( 'cancelled', 'failed', 'trash' ) ) ) {
			return 'cancelled';
		}
		if ( $order->has_status( 'refunded' ) ) {
			return 'refunded';
		}
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		return ( $order->has_status( $paid ) || $order->get_date_paid() ) ? 'paid' : 'unpaid';
	}

	/**
	 * What Varly receives about an order in the list.
	 *
	 * @param WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	public static function row( $order ) {
		$created = $order->get_date_created();
		return array(
			'order_id'   => (string) $order->get_id(),
			'number'     => (string) $order->get_order_number(),
			'created_at' => $created ? $created->format( DATE_ATOM ) : gmdate( DATE_ATOM ),
			'total'      => round( (float) $order->get_total(), 2 ),
			'tax'        => round( (float) $order->get_total_tax(), 2 ),
			'shipping'   => round( (float) $order->get_shipping_total(), 2 ),
			'refunded'   => round( (float) $order->get_total_refunded(), 2 ),
			'currency'   => strtoupper( (string) $order->get_currency() ),
			'status'     => self::status_of( $order ),
			'channel'    => Varly_WooCommerce::channel_of( $order ),
		);
	}

	/**
	 * The orders of one page, with the orders in the trash (Varly reads those as canceled). Drafts of
	 * an unfinished checkout are left out.
	 *
	 * @param int $page  Page number.
	 * @param int $since Unix time.
	 * @param int $full  1: placed since; 0: changed since.
	 * @return array{orders: WC_Order[], pages: int}
	 */
	public static function page_of( $page, $since, $full ) {
		$statuses = array_diff( array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ), array( 'wc-checkout-draft' ) );
		$result   = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'status'   => array_values( $statuses ),
				'limit'    => self::PER_PAGE,
				'paged'    => max( 1, (int) $page ),
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				( $full ? 'date_created' : 'date_modified' ) => '>=' . (int) $since,
			)
		);
		return array(
			'orders' => is_object( $result ) && isset( $result->orders ) ? $result->orders : array(),
			'pages'  => is_object( $result ) && isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1,
		);
	}

	/**
	 * Sends one page and schedules the next. The last page tells Varly from when the list is complete.
	 * On a network error or a server error at Varly it tries the same page again, up to 3 times.
	 *
	 * @param int $page    Page number.
	 * @param int $since   Unix time.
	 * @param int $full    1 for a full list, 0 for an update.
	 * @param int $attempt Attempt number.
	 * @param int $started Unix time this list began (0: a task queued by a version before 1.2.1).
	 * @return bool True when Varly accepted the page.
	 */
	public static function send_page( $page, $since, $full, $attempt = 1, $started = 0 ) {
		if ( ! self::enabled() || ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$found = self::page_of( $page, $since, $full );
		$last  = (int) $page >= $found['pages'];
		$body  = array( 'orders' => array_map( array( __CLASS__, 'row' ), $found['orders'] ) );
		if ( $last ) {
			$state = Varly_Settings::state();
			// An update keeps the start of the last full list; Varly itself looks back 90 days at most.
			$from                   = $full ? (int) $since : ( isset( $state['list_from'] ) ? (int) $state['list_from'] : (int) $since );
			$body['complete_since'] = gmdate( DATE_ATOM, $from );
		}
		$response = wp_remote_post(
			Varly_Settings::app_url() . '/api/orders/' . rawurlencode( Varly_Settings::site_key() ) . '/shop-totals',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . Varly_Settings::api_key(),
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			if ( $last ) {
				$done = array(
					'list_done'  => time(),
					'list_error' => null,
				);
				// The next update starts from here. Only now: a list that failed changes nothing.
				if ( (int) $started > 0 ) {
					$done['list_ok'] = (int) $started;
				}
				if ( $full ) {
					$done['list_from'] = (int) $since;
				}
				Varly_Settings::note( $done );
			} else {
				self::queue_page( (int) $page + 1, $since, $full, 1, 0, $started );
			}
			return true;
		}
		if ( ( 0 === $code || 429 === $code || $code >= 500 ) && $attempt < 3 ) {
			self::queue_page( $page, $since, $full, $attempt + 1, 10 * MINUTE_IN_SECONDS, $started );
			return false;
		}
		if ( is_wp_error( $response ) ) {
			$why = $response->get_error_message();
		} else {
			$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$why  = 'HTTP ' . $code . ( is_array( $json ) && isset( $json['error'] ) && is_string( $json['error'] ) ? ': ' . $json['error'] : '' );
		}
		Varly_Settings::note(
			array(
				'list_error' => array(
					'time'    => time(),
					'message' => 401 === $code ? 'invalid_key' : mb_substr( sanitize_text_field( $why ), 0, 200 ),
				),
			)
		);
		return false;
	}
}
