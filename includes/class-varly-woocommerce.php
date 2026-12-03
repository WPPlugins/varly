<?php
/**
 * WooCommerce: orders to Varly (server to server), visit linking and add-to-cart events.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only does something when WooCommerce is active.
 *
 * Orders: every paid order goes to Varly's order API in the background, with the site's order API
 * key, linked to the visit that led to it. Refunds, cancellations and failed payments send the order
 * again with the new total. Varly receives no names, addresses or email addresses.
 *
 * Linking: on the shop's pages and the cart a small script keeps the visitor and session ID in two
 * first-party cookies, but only while Varly.ids() gives them (so only with consent). At checkout
 * the plugin saves them with the order. This also works when the site leaves the checkout out of
 * Varly (setting "Leave the checkout out"), because the IDs were stored before the checkout.
 *
 * Privacy mode (a setting of the site in Varly, off by default): visitors who haven't accepted
 * cookies take part in A/B tests anonymously, with a random ID in the browser's local storage and
 * no cookie. For them a small script on the checkout puts that ID in the checkout request itself (a
 * hidden field in the classic checkout, extension data in the block checkout), so the order can
 * count in the test without any cookie. Never when the browser sends Do Not Track or Global
 * Privacy Control. Varly only keeps the ID when privacy mode is on for the site.
 *
 * Copies: plugins such as WooCommerce Subscriptions make new orders (renewals) by copying the
 * fields of an earlier order. Such an order has no visit of its own. So every order the plugin
 * writes its fields on is marked with its own order number (`_varly_order`), and the fields only
 * count on the order they were saved for.
 *
 * Other orders than the web shop's: every order carries where it was made (`channel`): the web
 * shop, an order an administrator made by hand, a point of sale, or a subscription renewal. Varly
 * counts only web shop orders as conversions.
 *
 * Trash: an order moved to the trash or deleted for good is sent again with revenue 0, like a
 * canceled order. Taken back out of the trash, it is sent again as it is.
 *
 * Changes after payment: a refund (also one deleted again), a cancellation, a failed payment and an
 * order edited after payment (totals recalculated) send the order again with the new total.
 *
 * Connected to another site in Varly: an order goes only to the Varly site it was first sent to
 * (`_varly_site`). A refund or status change of an order of the old site never reaches the new
 * one, where it would arrive as a new order.
 *
 * A copy of the site (see Varly_Settings::is_copy()) sends nothing.
 */
class Varly_WooCommerce {

	/**
	 * Action Scheduler group and hook.
	 */
	const GROUP = 'varly';
	const HOOK  = 'varly_send_order';
	const VOID  = 'varly_void_order';

	/**
	 * Retry after a failed send: minutes before attempt 2, 3, 4 and 5.
	 */
	const RETRY_MINUTES = array( 5, 30, 120, 720 );

	/**
	 * Name of the hidden field (classic checkout) and of the extension data (block checkout) with
	 * the anonymous ID of a visitor in privacy mode.
	 */
	const ANON_FIELD     = 'varly_anon';
	const ANON_NAMESPACE = 'varly';

	/**
	 * The anonymous ID that came with the block checkout's request, or null when this request is not
	 * a block checkout.
	 *
	 * @var string|null
	 */
	private static $block_anon = null;

	/**
	 * Orders queued in this request whose task has not run yet (by order ID).
	 *
	 * @var array<int, bool>
	 */
	private static $queued = array();

	/**
	 * Orders whose deletion was reported in this request (by order ID).
	 *
	 * @var array<int, bool>
	 */
	private static $voided = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// Declared early, before WooCommerce checks it.
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );

		// Saving the visit with the order: classic checkout and block checkout.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'attach_visit' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'attach_visit' ) );
		// Privacy mode: the anonymous ID travels in the block checkout's own request.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::extend_store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'extend_store_api' ) );
		}
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'read_block_request' ), 10, 2 );

		// Paid: send. Sending again is safe: Varly counts each order once.
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'queue' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'queue' ) );
		// Another status the shop counts as paid (a plugin's own status, see wc_get_is_paid_statuses()).
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'queue_paid_status' ), 10, 3 );
		// Refunded, canceled or failed: the same order with the new total (only if it was sent before).
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'queue_change' ) );
		// A refund deleted again: on the order page, or with the REST API.
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'queue_refund_deleted' ), 10, 2 );
		add_action( 'woocommerce_rest_delete_shop_order_refund_object', array( __CLASS__, 'queue_rest_refund_deleted' ) );
		// Edited after payment: items added or removed and the totals recalculated.
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'queue_recalculated' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'queue_change' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'queue_change' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'queue_change' ) );
		// Moved to the trash or back: the same order again (in the trash it counts as canceled).
		// WooCommerce's own hooks cover both ways orders are stored; the post hooks cover the
		// order list of a shop that still stores orders as posts.
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'queue_change' ) );
		add_action( 'woocommerce_untrash_order', array( __CLASS__, 'queue_change' ) );
		add_action( 'trashed_post', array( __CLASS__, 'queue_post_change' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'queue_post_change' ) );
		// Deleted for good: afterwards the order is gone, so what Varly needs is kept with the task.
		// WooCommerce's own hook, and WordPress's for orders stored as posts (deleted without
		// WooCommerce, for example from the trash list when the trash is switched off).
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'queue_void' ), 10, 2 );
		add_action( 'before_delete_post', array( __CLASS__, 'queue_post_void' ) );

		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 2 );
		add_action( self::VOID, array( __CLASS__, 'send_void' ), 10, 4 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'init', array( __CLASS__, 'mark_start' ) );
		// Order received page: a place for a survey and the order's size for survey rules.
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thank_you_spot' ), 20 );
	}

	/**
	 * Notes once from when orders are marked with their own order number (see owns_fields()): the
	 * first request with this version of the plugin.
	 *
	 * @return void
	 */
	public static function mark_start() {
		$changes = array();
		if ( '' === Varly_Settings::value( 'bound_since' ) ) {
			$changes['bound_since'] = (string) time();
		}
		// A site connected with a version before 1.2.1: this address is the connected one.
		if ( '' === Varly_Settings::value( 'home' ) && Varly_Settings::connected() ) {
			$changes['home'] = Varly_Settings::home_mark();
		}
		// Orders sent before 1.3.1 carry no site: they went to the site connected now.
		if ( '' === Varly_Settings::value( 'orders_site' ) && Varly_Settings::connected() ) {
			$changes['orders_site'] = Varly_Settings::site_key();
		}
		if ( $changes ) {
			Varly_Settings::update( $changes );
		}
	}

	/**
	 * Where an order was made, in Varly's words: 'web' (the shop's own checkout), 'draft' (made by
	 * hand in the WordPress admin, for example a phone order), 'pos' (a point of sale) or
	 * 'subscription' (a renewal that a subscriptions plugin made). Varly counts only 'web' orders as
	 * conversions of the web shop.
	 *
	 * @param mixed $order The order.
	 * @return string
	 */
	public static function channel_of( $order ) {
		$channel = 'web';
		if ( $order instanceof WC_Order ) {
			$via = strtolower( (string) $order->get_created_via() );
			if ( 'subscription' === $via || ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) ) {
				$channel = 'subscription';
			} elseif ( 'admin' === $via ) {
				$channel = 'draft';
			} elseif ( false !== strpos( $via, 'pos' ) ) {
				$channel = 'pos';
			}
		}
		/**
		 * Filters where Varly thinks an order was made: 'web', 'draft', 'pos' or 'subscription'.
		 *
		 * @param string $channel The channel.
		 * @param mixed  $order   The order.
		 */
		$channel = (string) apply_filters( 'varly_order_channel', $channel, $order );
		return in_array( $channel, array( 'web', 'draft', 'pos', 'subscription' ), true ) ? $channel : 'web';
	}

	/**
	 * Do the Varly fields on this order (visit, "sent") belong to this order? Not when another plugin
	 * copied them from an earlier order, as WooCommerce Subscriptions does for a renewal.
	 *
	 * Orders saved by a version before 1.2.0 have no mark. Their fields count only when the order was
	 * placed before this version started marking: a newer order with unmarked fields is a copy.
	 *
	 * @param mixed $order The order.
	 * @return bool
	 */
	public static function owns_fields( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$marked = (string) $order->get_meta( '_varly_order' );
		if ( '' !== $marked ) {
			return (string) $order->get_id() === $marked;
		}
		$since   = (int) Varly_Settings::value( 'bound_since' );
		$created = $order->get_date_created();
		return $since > 0 && $created && $created->getTimestamp() < $since;
	}

	/**
	 * The order received page (classic template, and the block template through its "Additional
	 * information" block): an empty element where a Varly survey set to "Inside the page" with the
	 * selector #varly-survey-thank-you appears, and the order's total and number of items for the
	 * survey rule "Your own data". The values stay in the page; this sends nothing.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function thank_you_spot( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		$data = array(
			'orderValue' => (float) $order->get_total(),
			'orderItems' => (int) $order->get_item_count(),
		);
		echo '<div id="varly-survey-thank-you"></div>';
		wp_print_inline_script_tag( 'window.varlyData=Object.assign(window.varlyData||{},' . wp_json_encode( $data ) . ');' );
	}

	/**
	 * Is WooCommerce active?
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * HPOS (orders in their own tables) and the cart and checkout blocks.
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', VARLY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', VARLY_FILE, true );
		}
	}

	/**
	 * The script for visit linking and add-to-cart events, on the pages where the snippet runs (the
	 * cart too). On the checkout form a small script that hands the visit over with the order.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! self::active() || ! Varly_Settings::connected() || ! Varly_Snippet::is_site_page() ) {
			return;
		}
		if ( self::is_checkout_form() ) {
			wp_enqueue_script(
				'varly-checkout',
				plugins_url( 'assets/js/varly-checkout.js', VARLY_FILE ),
				array(),
				VARLY_VERSION,
				array( 'in_footer' => true )
			);
			return;
		}
		if ( Varly_Snippet::is_left_out() ) {
			return;
		}
		wp_enqueue_script(
			'varly-woocommerce',
			plugins_url( 'assets/js/varly-woocommerce.js', VARLY_FILE ),
			array(),
			VARLY_VERSION,
			array( 'in_footer' => true )
		);
	}

	/**
	 * The checkout page with the form where an order is placed: not the "thank you" page and not the
	 * page where a customer pays for an existing order.
	 *
	 * @return bool
	 */
	public static function is_checkout_form() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return false;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return false;
		}
		return ! ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() );
	}

	/**
	 * Block checkout: lets the checkout request carry the anonymous ID as extension data
	 * (`extensions.varly.anon`). Without this, WooCommerce refuses data it doesn't know.
	 *
	 * @return void
	 */
	public static function extend_store_api() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'checkout',
				'namespace'       => self::ANON_NAMESPACE,
				'schema_callback' => array( __CLASS__, 'store_api_schema' ),
			)
		);
	}

	/**
	 * What the block checkout may send: one optional text.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function store_api_schema() {
		return array(
			'anon' => array(
				'description' => __( 'Anonymous Varly ID of a visitor in privacy mode.', 'varly' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array(),
				'arg_options' => array(
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		);
	}

	/**
	 * Block checkout: remembers the anonymous ID of this request for attach_visit().
	 *
	 * @param mixed $order   The order.
	 * @param mixed $request The checkout request (WP_REST_Request).
	 * @return void
	 */
	public static function read_block_request( $order, $request ) {
		self::$block_anon = '';
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) ) {
			return;
		}
		$extensions = $request->get_param( 'extensions' );
		if ( is_array( $extensions ) && isset( $extensions[ self::ANON_NAMESPACE ] ) && is_array( $extensions[ self::ANON_NAMESPACE ] ) && isset( $extensions[ self::ANON_NAMESPACE ]['anon'] ) && is_string( $extensions[ self::ANON_NAMESPACE ]['anon'] ) ) {
			self::$block_anon = sanitize_text_field( $extensions[ self::ANON_NAMESPACE ]['anon'] );
		}
	}

	/**
	 * Does the browser ask not to be tracked (Do Not Track or Global Privacy Control)? Then a visitor
	 * never takes part anonymously, and an anonymous ID is never saved with the order.
	 *
	 * @return bool
	 */
	public static function opted_out() {
		$dnt = isset( $_SERVER['HTTP_DNT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_DNT'] ) ) : '';
		$gpc = isset( $_SERVER['HTTP_SEC_GPC'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_GPC'] ) ) : '';
		return '1' === $dnt || '1' === $gpc;
	}

	/**
	 * A valid anonymous ID as the snippet makes them, or ''.
	 *
	 * @param mixed $value Input.
	 * @return string
	 */
	public static function clean_anon_id( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $value ) ? $value : '';
	}

	/**
	 * The anonymous ID that came with this checkout (privacy mode), or ''. Never with Do Not Track or
	 * Global Privacy Control, and never for a user whose visits are left out.
	 *
	 * @return string
	 */
	public static function anonymous_id() {
		if ( self::opted_out() || Varly_Snippet::exclude_current_user() ) {
			return '';
		}
		if ( null !== self::$block_anon ) {
			return self::clean_anon_id( self::$block_anon );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- runs inside WooCommerce's checkout, which has verified its own nonce (woocommerce-process-checkout-nonce) before it creates the order.
		$posted = isset( $_POST[ self::ANON_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::ANON_FIELD ] ) ) : '';
		return self::clean_anon_id( $posted );
	}

	/**
	 * May the plugin's visit cookies link this checkout's order to the visit? The cookies exist only
	 * after consent (they follow Varly.ids()), but a visitor can say no in the cookie banner on the
	 * checkout itself, where the snippet may not run to remove them (the site can leave the checkout
	 * out, or the snippet may load after the choice). So with a cookie banner this
	 * plugin can read (see Varly_Keep::consent_choice()), only a stored yes counts: a no, or no
	 * choice at all, links nothing. Without such a banner, the snippet read the banner itself before
	 * it gave the IDs, and the cookies count.
	 *
	 * @return bool
	 */
	public static function visit_consented() {
		$choice = Varly_Keep::consent_choice();
		return true === $choice || ( null === $choice && ! Varly_Keep::banner_readable() );
	}

	/**
	 * At checkout: save the visitor and session ID with the order.
	 *
	 * With consent, only the plugin's own cookies count: they follow Varly.ids() and disappear without
	 * consent. Without them, the anonymous ID of privacy mode counts, if the checkout sent one: then
	 * the order is marked anonymous and gets no session ID. When there is neither, the IDs are removed
	 * from the order too (the block checkout reuses a draft order of an earlier attempt).
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public static function attach_visit( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$ids = array(
			'_varly_vid'  => Varly_Settings::clean_id( isset( $_COOKIE['_varly_vid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_varly_vid'] ) ) : '' ),
			'_varly_sid'  => Varly_Settings::clean_id( isset( $_COOKIE['_varly_sid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_varly_sid'] ) ) : '' ),
			'_varly_anon' => '',
		);
		if ( ! self::visit_consented() ) {
			$ids['_varly_vid'] = '';
			$ids['_varly_sid'] = '';
		}
		if ( '' === $ids['_varly_vid'] ) {
			$anon = self::anonymous_id();
			if ( '' !== $anon ) {
				$ids = array(
					'_varly_vid'  => $anon,
					'_varly_sid'  => '',
					'_varly_anon' => '1',
				);
			}
		}
		foreach ( $ids as $key => $value ) {
			if ( '' !== $value ) {
				$order->update_meta_data( $key, $value );
			} else {
				$order->delete_meta_data( $key );
			}
		}
		// These fields are this order's own (see owns_fields()).
		$order->update_meta_data( '_varly_order', (string) $order->get_id() );
		$order->save();
	}

	/**
	 * What Varly receives about an order. Canceled or failed: revenue 0. Refunded: total minus refunds.
	 *
	 * @param WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	public static function payload( $order ) {
		$created = $order->get_date_created();
		$revenue = (float) $order->get_total() - (float) $order->get_total_refunded();
		$gone    = $order->has_status( array( 'cancelled', 'refunded', 'failed', 'trash' ) );
		if ( $gone ) {
			$revenue = 0.0;
		}
		$payload = array(
			'order_id'   => (string) $order->get_id(),
			'revenue'    => round( max( 0.0, $revenue ), 2 ),
			'currency'   => strtoupper( (string) $order->get_currency() ),
			'items'      => (int) $order->get_item_count(),
			'created_at' => $created ? $created->format( DATE_ATOM ) : gmdate( DATE_ATOM ),
			'channel'    => self::channel_of( $order ),
		);
		if ( $gone ) {
			// Says it in so many words too: an order with revenue 0 can also be a free order.
			$payload['status'] = $order->has_status( 'refunded' ) ? 'refunded' : 'cancelled';
		}
		if ( ! self::owns_fields( $order ) ) {
			// A copy of another order (a subscription renewal): no visit of its own.
			return $payload;
		}
		$vid = Varly_Settings::clean_id( (string) $order->get_meta( '_varly_vid' ) );
		$sid = Varly_Settings::clean_id( (string) $order->get_meta( '_varly_sid' ) );
		if ( '' !== $vid ) {
			$payload['visitor_id'] = $vid;
		}
		if ( $order->get_meta( '_varly_anon' ) ) {
			// Privacy mode: the visitor ID is the anonymous one. Varly keeps it only when privacy mode
			// is on for the site.
			if ( '' !== $vid ) {
				$payload['anonymous'] = true;
			}
		} elseif ( '' !== $sid ) {
			$payload['session_id'] = $sid;
		}
		return $payload;
	}

	/**
	 * Was this order sent to the Varly site the plugin is connected to now, or never sent at all?
	 * After Connect to Varly with another site, an order of the old site must not go to the new one:
	 * there a refund or a status change would arrive as a new order, with revenue. Orders sent by a
	 * version before 1.3.1 carry no site; they belong to the site the plugin was connected to when
	 * this version started (`orders_site`). Fields copied from another order (a subscription
	 * renewal) don't count: such an order was never sent itself.
	 *
	 * @param mixed $order The order.
	 * @return bool
	 */
	public static function for_this_site( $order ) {
		if ( ! $order instanceof WC_Order || ! self::owns_fields( $order ) || ! $order->get_meta( '_varly_sent' ) ) {
			return true;
		}
		$site = Varly_Settings::clean_site_key( (string) $order->get_meta( '_varly_site' ) );
		if ( '' === $site ) {
			$site = Varly_Settings::value( 'orders_site' );
		}
		return '' === $site || Varly_Settings::site_key() === $site;
	}

	/**
	 * Sends in the background, so checking out never gets slower. With Action Scheduler (part of
	 * WooCommerce) when available, otherwise WP-Cron.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Attempt number (1 = first).
	 * @param int $delay    Seconds from now.
	 * @return void
	 */
	public static function schedule( $order_id, $attempt = 1, $delay = 0 ) {
		$args = array( (int) $order_id, (int) $attempt );
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_enqueue_async_action' ) ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
			} else {
				as_enqueue_async_action( self::HOOK, $args, self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + $delay, self::HOOK, $args );
	}

	/**
	 * A paid order: send it.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function queue( $order_id ) {
		$order_id = (int) $order_id;
		// Once until the task runs: WooCommerce often raises two hooks for one change (the trash, a
		// status change with a refund), and the task sends the order as it is when it runs. When the
		// task ran in this same request (the Action Scheduler runs several in one), a later change is
		// queued again (see send()).
		if ( $order_id <= 0 || ! empty( self::$queued[ $order_id ] ) || '' === Varly_Settings::api_key() || Varly_Settings::is_copy() ) {
			return;
		}
		if ( function_exists( 'wc_get_order' ) && ! self::for_this_site( wc_get_order( $order_id ) ) ) {
			return;
		}
		self::$queued[ $order_id ] = true;
		self::schedule( $order_id );
	}

	/**
	 * A status change: send the order when the new status is one the shop counts as paid. Processing
	 * and Completed have their own hooks; this covers the paid statuses that plugins add.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 * @return void
	 */
	public static function queue_paid_status( $order_id, $from, $to ) {
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		if ( in_array( (string) $to, $paid, true ) ) {
			self::queue( $order_id );
		}
	}

	/**
	 * A refund was deleted on the order page: the order counts more again.
	 *
	 * @param int $refund_id Refund ID.
	 * @param int $order_id  Order ID.
	 * @return void
	 */
	public static function queue_refund_deleted( $refund_id, $order_id ) {
		self::forget_refunds( (int) $order_id );
		self::queue_change( $order_id );
	}

	/**
	 * WooCommerce keeps an order's refunded total in its object cache and empties that cache when a
	 * refund is made, not when one is deleted. With a persistent object cache (Redis, Memcached) the
	 * task would send the old total. So the cache is emptied here, as WooCommerce does for a new refund.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private static function forget_refunds( $order_id ) {
		if ( $order_id > 0 && function_exists( 'wc_delete_shop_order_transients' ) ) {
			wc_delete_shop_order_transients( $order_id );
		}
	}

	/**
	 * A refund was deleted with the REST API.
	 *
	 * @param mixed $refund The deleted refund.
	 * @return void
	 */
	public static function queue_rest_refund_deleted( $refund ) {
		if ( is_object( $refund ) && method_exists( $refund, 'get_parent_id' ) ) {
			self::forget_refunds( (int) $refund->get_parent_id() );
			self::queue_change( (int) $refund->get_parent_id() );
		}
	}

	/**
	 * An order's totals were recalculated, for example after an item was added or removed on the
	 * order page: send it again with the new total, only if it was sent before.
	 *
	 * @param bool  $and_taxes Whether taxes were recalculated.
	 * @param mixed $order     The order.
	 * @return void
	 */
	public static function queue_recalculated( $and_taxes, $order ) {
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() && $order->get_id() > 0 ) {
			self::queue_change( $order->get_id() );
		}
	}

	/**
	 * A refund, cancellation or failed payment: send the order again, only if it was sent before.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function queue_change( $order_id ) {
		$order = wc_get_order( $order_id );
		// A "sent" mark copied from another order (a subscription renewal) doesn't count.
		if ( $order && $order->get_meta( '_varly_sent' ) && self::owns_fields( $order ) ) {
			self::queue( $order_id );
		}
	}

	/**
	 * An order list row of a shop that stores orders as posts: moved to the trash or back.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function queue_post_change( $post_id ) {
		if ( function_exists( 'wc_get_order' ) && 'shop_order' === get_post_type( $post_id ) ) {
			self::queue_change( $post_id );
		}
	}

	/**
	 * An order is about to be deleted for good: tell Varly it no longer counts, only if it was sent
	 * before. The task keeps the order's number, time and currency, because the order itself is gone
	 * when the task runs.
	 *
	 * @param int   $order_id Order ID.
	 * @param mixed $order    The order.
	 * @return void
	 */
	public static function queue_void( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : ( function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_meta( '_varly_sent' ) || ! self::owns_fields( $order ) || ! self::for_this_site( $order ) || '' === Varly_Settings::api_key() ) {
			return;
		}
		// Once: WooCommerce's delete of an order stored as a post raises both hooks.
		if ( ! empty( self::$voided[ $order->get_id() ] ) ) {
			return;
		}
		self::$voided[ $order->get_id() ] = true;
		$created                          = $order->get_date_created();
		$args                             = array( (int) $order->get_id(), $created ? $created->format( DATE_ATOM ) : gmdate( DATE_ATOM ), strtoupper( (string) $order->get_currency() ), 1 );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::VOID, $args, self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::VOID, $args );
	}

	/**
	 * An order stored as a post is about to be deleted for good by WordPress itself.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function queue_post_void( $post_id ) {
		if ( function_exists( 'wc_get_order' ) && 'shop_order' === get_post_type( $post_id ) ) {
			self::queue_void( $post_id );
		}
	}

	/**
	 * Tells Varly that a deleted order no longer counts (revenue 0, canceled). Tries again later on
	 * a network error or a server error at Varly, up to 5 attempts.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $created_at When the order was placed (ISO 8601).
	 * @param string $currency   Currency code.
	 * @param int    $attempt    Attempt number.
	 * @return bool True when Varly accepted it.
	 */
	public static function send_void( $order_id, $created_at, $currency, $attempt = 1 ) {
		$key     = Varly_Settings::site_key();
		$api_key = Varly_Settings::api_key();
		if ( '' === $key || '' === $api_key || Varly_Settings::is_copy() ) {
			return false;
		}
		$response = wp_remote_post(
			Varly_Settings::app_url() . '/api/orders/' . rawurlencode( $key ),
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'order_id'   => (string) (int) $order_id,
						'revenue'    => 0,
						'currency'   => (string) $currency,
						'created_at' => (string) $created_at,
						'status'     => 'cancelled',
					)
				),
			)
		);
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return true;
		}
		$attempt = (int) $attempt;
		if ( ( 0 === $code || 429 === $code || $code >= 500 ) && $attempt <= count( self::RETRY_MINUTES ) ) {
			$args  = array( (int) $order_id, (string) $created_at, (string) $currency, $attempt + 1 );
			$delay = self::RETRY_MINUTES[ $attempt - 1 ] * MINUTE_IN_SECONDS;
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + $delay, self::VOID, $args, self::GROUP );
			} else {
				wp_schedule_single_event( time() + $delay, self::VOID, $args );
			}
		}
		return false;
	}

	/**
	 * Sends one order to Varly. On a network error or a server error at Varly, it tries again later
	 * (up to 5 attempts); the reason is noted in the order.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Attempt number.
	 * @return bool True when Varly accepted it.
	 */
	public static function send( $order_id, $attempt = 1 ) {
		// The task runs: a change from now on queues the order again (see queue()).
		unset( self::$queued[ (int) $order_id ] );
		$order   = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		$key     = Varly_Settings::site_key();
		$api_key = Varly_Settings::api_key();
		if ( ! $order || '' === $key || '' === $api_key || Varly_Settings::is_copy() || ! self::for_this_site( $order ) ) {
			return false;
		}
		$response = wp_remote_post(
			Varly_Settings::app_url() . '/api/orders/' . rawurlencode( $key ),
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( self::payload( $order ) ),
			)
		);
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			if ( ! self::owns_fields( $order ) ) {
				// Copied fields of another order: what stays on this order is its own from now on.
				foreach ( array( '_varly_vid', '_varly_sid', '_varly_anon' ) as $copied ) {
					$order->delete_meta_data( $copied );
				}
			}
			$order->update_meta_data( '_varly_order', (string) $order->get_id() );
			$order->update_meta_data( '_varly_sent', gmdate( DATE_ATOM ) );
			$order->update_meta_data( '_varly_site', $key );
			$order->save();
			Varly_Settings::note(
				array(
					'last_sent'  => time(),
					'last_order' => $order->get_order_number(),
					'last_error' => null,
				)
			);
			return true;
		}

		if ( is_wp_error( $response ) ) {
			$why = $response->get_error_message();
		} else {
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$why  = 'HTTP ' . $code . ( is_array( $body ) && isset( $body['error'] ) && is_string( $body['error'] ) ? ': ' . $body['error'] : '' );
		}
		$why   = mb_substr( sanitize_text_field( $why ), 0, 200 );
		$retry = ( 0 === $code || 429 === $code || $code >= 500 ) && $attempt <= count( self::RETRY_MINUTES );
		if ( $retry ) {
			$minutes = self::RETRY_MINUTES[ $attempt - 1 ];
			self::schedule( (int) $order_id, $attempt + 1, $minutes * MINUTE_IN_SECONDS );
			/* translators: 1: reason, 2: minutes. */
			$order->add_order_note( sprintf( __( 'Varly: sending the order failed (%1$s). It will be tried again in %2$d minutes.', 'varly' ), $why, $minutes ) );
		} elseif ( 401 === $code ) {
			$order->add_order_note( __( 'Varly: the order API key was not accepted. Open Settings → Varly and click Connect to Varly again.', 'varly' ) );
		} else {
			/* translators: %s: reason. */
			$order->add_order_note( sprintf( __( 'Varly: sending the order failed (%s).', 'varly' ), $why ) );
		}
		Varly_Settings::note(
			array(
				'last_error' => array(
					'time'    => time(),
					'order'   => $order->get_order_number(),
					'message' => 401 === $code ? 'invalid_key' : $why,
				),
			)
		);
		return false;
	}
}
