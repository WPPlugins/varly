<?php
/**
 * The settings page: Settings → Varly.
 *
 * @package Varly
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings → Varly: connect to Varly, see whether data and orders arrive, and the options.
 */
class Varly_Admin {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'plugins_screen_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( VARLY_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu item under Settings.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page( 'Varly', 'Varly', 'manage_options', 'varly', array( __CLASS__, 'page' ) );
	}

	/**
	 * The option and its sanitizing.
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			'varly',
			Varly_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Varly_Settings', 'sanitize' ),
				'default'           => Varly_Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Styles for the settings page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function assets( $hook_suffix ) {
		if ( 'settings_page_varly' === $hook_suffix ) {
			wp_enqueue_style( 'varly-admin', plugins_url( 'assets/css/admin.css', VARLY_FILE ), array(), VARLY_VERSION );
		}
	}

	/**
	 * "Settings" next to Deactivate on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( Varly_Connect::settings_url() ) . '">' . esc_html__( 'Settings', 'varly' ) . '</a>' );
		return $links;
	}

	/**
	 * On the Plugins screen only, while the site isn't connected: where to go next.
	 *
	 * @return void
	 */
	public static function plugins_screen_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) || Varly_Settings::connected() ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Varly is installed. Connect it to your Varly account to add the snippet to your site.', 'varly' ),
			esc_url( Varly_Connect::settings_url() ),
			esc_html__( 'Go to Settings → Varly', 'varly' )
		);
	}

	/**
	 * A button that posts to admin-post.php with a nonce.
	 *
	 * @param string $action  Action name (also the nonce action).
	 * @param string $label   Button text.
	 * @param string $classes Button classes.
	 * @param string $confirm Question to confirm first, or ''.
	 * @return void
	 */
	private static function action_button( $action, $label, $classes = 'button', $confirm = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="varly-inline-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="<?php echo esc_attr( $classes ); ?>"<?php echo '' !== $confirm ? ' onclick="return window.confirm(\'' . esc_js( $confirm ) . '\');"' : ''; ?>><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * "5 minutes ago".
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function ago( $time ) {
		/* translators: %s: a time span such as "5 minutes". */
		return sprintf( __( '%s ago', 'varly' ), human_time_diff( (int) $time, time() ) );
	}

	/**
	 * One line in the status list.
	 *
	 * @param string $label Label.
	 * @param string $state 'ok', 'warning', 'error' or 'info'.
	 * @param string $text  Plain text.
	 * @return void
	 */
	private static function status_row( $label, $state, $text ) {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td><span class="varly-status varly-status-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $text ); ?></span></td>
		</tr>
		<?php
	}

	/**
	 * The status text when Varly received no visits in the last 24 hours. When Varly waits for
	 * consent and this plugin finds no cookie banner it can read, it says that a site without a
	 * banner never sends a visit: nobody can accept. Banners the plugin can't see (for example one
	 * loaded with Google Tag Manager) keep the usual advice in the same text.
	 *
	 * @return string
	 */
	public static function no_visits_text() {
		if ( Varly_Settings::consent_gated() && array() === Varly_Consent::tools() ) {
			return __( 'No visits in the last 24 hours. Varly only measures visitors who accept cookies, and this plugin found no cookie banner on your site. Without a banner, nobody can accept, so nothing is measured. Add a cookie banner, for example Complianz or CookieYes. Using another banner? Open your site in a private window and accept cookies; the visit shows up here within a few minutes (click Check again).', 'varly' );
		}
		return __( 'No visits in the last 24 hours. Open your site in a private window and accept cookies; the visit shows up here within a few minutes (click Check again).', 'varly' );
	}

	/**
	 * The status lines for a connected site.
	 *
	 * @return void
	 */
	private static function status_rows() {
		$settings = Varly_Settings::get();
		$status   = Varly_Connect::status();
		$name     = '' !== $settings['site_name'] ? $settings['site_name'] : ( is_array( $status ) && ! empty( $status['site_name'] ) ? $status['site_name'] : '' );

		self::status_row(
			__( 'Varly site', 'varly' ),
			'info',
			'' !== $name
				/* translators: 1: site name in Varly, 2: site key. */
				? sprintf( __( '%1$s (site key %2$s)', 'varly' ), $name, Varly_Settings::site_key() )
				/* translators: %s: site key. */
				: sprintf( __( 'Site key %s', 'varly' ), Varly_Settings::site_key() )
		);

		if ( '1' === $settings['snippet'] ) {
			self::status_row( __( 'Snippet', 'varly' ), 'ok', ( '1' === Varly_Settings::value( 'skip_checkout' ) && Varly_WooCommerce::active() ? __( 'Added to the top of every page, except the checkout (you left it out below).', 'varly' ) : __( 'Added to the top of every page, including the cart and checkout.', 'varly' ) ) );
		} else {
			self::status_row( __( 'Snippet', 'varly' ), 'warning', __( 'Not added by this plugin. Make sure you added it another way, for example with Google Tag Manager.', 'varly' ) );
		}

		if ( ! is_array( $status ) || ! $status['reached'] ) {
			self::status_row( __( 'Data in Varly', 'varly' ), 'info', __( 'Could not reach Varly to check right now. This does not affect your site.', 'varly' ) );
		} elseif ( ! $status['known'] ) {
			self::status_row( __( 'Data in Varly', 'varly' ), 'error', __( 'Varly does not know this site key. Click Connect to Varly again.', 'varly' ) );
		} elseif ( ! $status['tracking'] ) {
			self::status_row( __( 'Data in Varly', 'varly' ), 'warning', __( 'Tracking is off in Varly, so nothing is measured yet. In Varly, open your site and click Turn tracking on under Install.', 'varly' ) );
		} elseif ( $status['last_event_at'] && time() - (int) $status['last_event_at'] < DAY_IN_SECONDS ) {
			/* translators: %s: "5 minutes ago". */
			self::status_row( __( 'Data in Varly', 'varly' ), 'ok', sprintf( __( 'Receiving visits. The last one arrived %s.', 'varly' ), self::ago( (int) $status['last_event_at'] ) ) );
		} elseif ( ! empty( $status['recent'] ) ) {
			self::status_row( __( 'Data in Varly', 'varly' ), 'ok', __( 'Receiving visits: Varly received visits in the last 24 hours.', 'varly' ) );
		} else {
			self::status_row( __( 'Data in Varly', 'varly' ), 'warning', self::no_visits_text() );
		}

		if ( Varly_WooCommerce::active() ) {
			$state = Varly_Settings::state();
			$error = isset( $state['last_error'] ) && is_array( $state['last_error'] ) ? $state['last_error'] : null;
			if ( Varly_Settings::is_copy() && '' !== Varly_Settings::api_key() ) {
				self::status_row( __( 'Orders', 'varly' ), 'warning', __( 'Not sent. This site was connected to Varly on another address, so it looks like a copy, such as a staging site. Orders from a copy would mix with your real orders. Is this your real shop on a new address? Click Connect to Varly again.', 'varly' ) );
			} elseif ( '' === Varly_Settings::api_key() ) {
				self::status_row( __( 'Orders', 'varly' ), 'warning', __( 'Not sent to Varly yet. Click Connect to Varly again and choose to send orders, or paste an order API key under Enter keys yourself.', 'varly' ) );
			} elseif ( is_array( $status ) && isset( $status['orders_key'] ) && 'invalid' === $status['orders_key'] ) {
				self::status_row( __( 'Orders', 'varly' ), 'error', __( 'Varly does not accept the saved order API key. Click Connect to Varly again to get a new one.', 'varly' ) );
			} elseif ( $error && ( empty( $state['last_sent'] ) || (int) $error['time'] > (int) $state['last_sent'] ) ) {
				$why = 'invalid_key' === $error['message'] ? __( 'the order API key was not accepted', 'varly' ) : (string) $error['message'];
				/* translators: 1: order number, 2: reason, 3: "5 minutes ago". */
				self::status_row( __( 'Orders', 'varly' ), 'error', sprintf( __( 'Sending order %1$s failed (%2$s), %3$s. See the notes on that order.', 'varly' ), $error['order'], $why, self::ago( (int) $error['time'] ) ) );
			} elseif ( ! empty( $state['last_sent'] ) ) {
				/* translators: 1: order number, 2: "5 minutes ago". */
				self::status_row( __( 'Orders', 'varly' ), 'ok', sprintf( __( 'Sent to Varly in the background. The last one, order %1$s, went %2$s.', 'varly' ), $state['last_order'], self::ago( (int) $state['last_sent'] ) ) );
			} else {
				self::status_row( __( 'Orders', 'varly' ), 'ok', __( 'Ready. Every paid order is sent to Varly in the background; refunds and cancellations update it.', 'varly' ) );
			}
			if ( Varly_Order_List::enabled() ) {
				$list_error = isset( $state['list_error'] ) && is_array( $state['list_error'] ) ? $state['list_error'] : null;
				if ( $list_error ) {
					$why = 'invalid_key' === $list_error['message'] ? __( 'the order API key was not accepted', 'varly' ) : (string) $list_error['message'];
					/* translators: 1: reason, 2: "5 minutes ago". */
					self::status_row( __( 'Revenue check', 'varly' ), 'error', sprintf( __( 'Sending your order list failed (%1$s), %2$s. It is tried again tomorrow, or send it now.', 'varly' ), $why, self::ago( (int) $list_error['time'] ) ) );
				} elseif ( ! empty( $state['list_done'] ) ) {
					/* translators: %s: "5 minutes ago". */
					self::status_row( __( 'Revenue check', 'varly' ), 'ok', sprintf( __( 'Varly compares its orders with your shop’s own order list. The list was last sent %s; a new one goes once a day.', 'varly' ), self::ago( (int) $state['list_done'] ) ) );
				} else {
					self::status_row( __( 'Revenue check', 'varly' ), 'info', __( 'Once a day your order list (number, time, amounts and status per order) goes to Varly, so it can compare its revenue with your shop. The first one is on its way.', 'varly' ) );
				}
			}
		}
	}

	/**
	 * The page.
	 *
	 * @return void
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings  = Varly_Settings::get();
		$connected = Varly_Settings::connected();
		$woo       = Varly_WooCommerce::active();
		$notice    = Varly_Connect::take_notice();
		$option    = Varly_Settings::OPTION;
		?>
		<div class="wrap varly-wrap">
			<h1><?php esc_html_e( 'Varly', 'varly' ); ?></h1>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<div class="varly-card">
				<h2><?php esc_html_e( 'Connection', 'varly' ); ?></h2>
				<?php if ( ! $connected ) : ?>
					<p>
						<?php
						echo esc_html(
							$woo
								? __( 'Connect this site to Varly to add the Varly snippet and send your WooCommerce orders. You pick the site in Varly; there is nothing to copy.', 'varly' )
								: __( 'Connect this site to Varly to add the Varly snippet. You pick the site in Varly; there is nothing to copy.', 'varly' )
						);
						?>
					</p>
					<?php self::action_button( 'varly_connect', __( 'Connect to Varly', 'varly' ), 'button button-primary button-hero' ); ?>
					<p class="description">
						<?php
						printf(
							/* translators: %s: link to varly.ai. */
							esc_html__( 'No Varly account yet? Create one at %s and add your site, then come back here.', 'varly' ),
							'<a href="' . esc_url( Varly_Settings::app_url() . '/signup' ) . '" target="_blank" rel="noopener">varly.ai</a>'
						);
						?>
					</p>
				<?php else : ?>
					<table class="form-table varly-status-table" role="presentation">
						<?php self::status_rows(); ?>
					</table>
					<div class="varly-actions">
						<?php self::action_button( 'varly_refresh_status', __( 'Check again', 'varly' ) ); ?>
						<?php self::action_button( 'varly_connect', __( 'Connect to Varly again', 'varly' ) ); ?>
						<?php if ( Varly_Order_List::enabled() ) : ?>
							<?php self::action_button( 'varly_send_order_list', __( 'Send order list to Varly now', 'varly' ) ); ?>
						<?php endif; ?>
						<?php self::action_button( 'varly_disconnect', __( 'Disconnect', 'varly' ), 'button button-link-delete', ( '' !== Varly_Settings::api_key() ? __( 'Disconnect from Varly? The snippet is removed from your site, orders are no longer sent, and the order API key stops working in Varly. If Varly can’t be reached, that key keeps working until you create a new one in Varly.', 'varly' ) : __( 'Disconnect from Varly? The snippet is removed from your site.', 'varly' ) ) ); ?>
					</div>
				<?php endif; ?>
			</div>

			<form method="post" action="options.php" class="varly-card">
				<h2><?php esc_html_e( 'Settings', 'varly' ); ?></h2>
				<?php settings_fields( 'varly' ); ?>
				<input type="hidden" name="<?php echo esc_attr( $option ); ?>[_form]" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Snippet', 'varly' ); ?></th>
						<td>
							<label><input name="<?php echo esc_attr( $option ); ?>[snippet]" type="checkbox" value="1" <?php checked( $settings['snippet'], '1' ); ?> /> <?php esc_html_e( 'Add the Varly snippet to every page', 'varly' ); ?></label>
							<p class="description"><?php esc_html_e( 'It goes at the top of each page, so A/B tests show without flicker. Turn this off only if you add the snippet another way, for example with Google Tag Manager.', 'varly' ); ?></p>
						</td>
					</tr>
					<?php if ( $woo ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cart and checkout', 'varly' ); ?></th>
						<td>
							<label><input name="<?php echo esc_attr( $option ); ?>[skip_checkout]" type="checkbox" value="1" <?php checked( $settings['skip_checkout'], '1' ); ?> /> <?php esc_html_e( 'Leave the checkout out', 'varly' ); ?></label>
							<p class="description"><?php esc_html_e( 'Varly also runs on your cart and checkout, so you can test, record and survey there. It always hides what visitors type, hides all text in checkout recordings and never records payment fields. You decide what runs on these pages, and you are responsible for it. With this on, the snippet is not added to the checkout at all; your cart and the order confirmation page still have it.', 'varly' ); ?></p>
							<p class="description"><?php esc_html_e( 'Is your payment form on your own checkout page? Then PCI DSS asks you to keep a list of every script on that page and check it for changes. Add Varly to that list, or leave the checkout out.', 'varly' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Your own visits', 'varly' ); ?></th>
						<td>
							<label><input name="<?php echo esc_attr( $option ); ?>[exclude_admins]" type="checkbox" value="1" <?php checked( $settings['exclude_admins'], '1' ); ?> /> <?php echo esc_html( $woo ? __( 'Don’t measure visits by logged-in administrators and shop managers', 'varly' ) : __( 'Don’t measure visits by logged-in administrators', 'varly' ) ); ?></label>
							<p class="description"><?php esc_html_e( 'Their visits stay out of your heatmaps, recordings and test results. Varly’s visual editor and previews still work for them. Leave this off while you check that Varly receives your visits.', 'varly' ); ?></p>
							<p class="description"><?php esc_html_e( 'This works only if your caching plugin doesn’t serve cached pages to logged-in users. Most don’t; check that setting if your own visits still show up.', 'varly' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Returning visitors in Safari', 'varly' ); ?></th>
						<td>
							<p><strong><?php echo esc_html( '1' === $settings['keep'] ? __( 'On: recognized for up to a year', 'varly' ) : __( 'Off: recognized for 7 days', 'varly' ) ); ?></strong></p>
							<p class="description"><?php esc_html_e( 'Safari deletes cookies set by scripts after 7 days, so a visitor who comes back later can get the other version of a running test. You turn this on or off in Varly, under Settings → A/B testing. When it is on, your site keeps a copy of Varly’s visitor ID in a cookie it sets itself (_varly_keep, one year), only for visitors who accepted cookies, and removes it when they decline. Add _varly_keep to your cookie list before you turn it on.', 'varly' ); ?></p>
						</td>
					</tr>
				</table>

				<details class="varly-manual"<?php echo $connected ? '' : ' open'; ?>>
					<summary><?php esc_html_e( 'Enter keys yourself', 'varly' ); ?></summary>
					<p><?php esc_html_e( 'Instead of Connect to Varly, you can paste the keys. In Varly, open your site and go to Install.', 'varly' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="varly_site_key"><?php esc_html_e( 'Site key', 'varly' ); ?></label></th>
							<td>
								<input id="varly_site_key" name="<?php echo esc_attr( $option ); ?>[site_key]" type="text" class="regular-text code" value="<?php echo esc_attr( $settings['site_key'] ); ?>" placeholder="pk_…" autocomplete="off" spellcheck="false" />
								<p class="description"><?php esc_html_e( 'Starts with pk_. Varly shows it next to the plugin download. You can also paste the whole snippet.', 'varly' ); ?></p>
							</td>
						</tr>
						<?php if ( $woo ) : ?>
							<tr>
								<th scope="row"><label for="varly_api_key"><?php esc_html_e( 'Order API key', 'varly' ); ?></label></th>
								<td>
									<input id="varly_api_key" name="<?php echo esc_attr( $option ); ?>[api_key]" type="password" class="regular-text code" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $settings['api_key'] ? __( 'Saved. Leave empty to keep it.', 'varly' ) : 'sk_…' ); ?>" />
									<p class="description"><?php esc_html_e( 'Starts with sk_. In Varly under Install → Connect your orders, an owner clicks Create API key. With it, the plugin sends every paid order to Varly.', 'varly' ); ?></p>
								</td>
							</tr>
						<?php endif; ?>
					</table>
				</details>

				<?php submit_button( __( 'Save changes', 'varly' ) ); ?>
			</form>

			<p class="varly-help">
				<?php
				printf(
					/* translators: %s: link to the help article. */
					esc_html__( 'Using a caching or speed plugin, or a cookie banner? Varly works with them; see %s.', 'varly' ),
					'<a href="' . esc_url( 'https://varly.ai/help/install-woocommerce-wordpress' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Install Varly on WordPress', 'varly' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}
}
