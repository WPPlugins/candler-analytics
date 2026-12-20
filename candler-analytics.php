<?php
/**
 * Plugin Name: Candler Analytics – Session Replay for WooCommerce
 * Description: Connect WordPress to Candler for session replay and heatmaps. WooCommerce stores can also send cart changes and paid orders from the server.
 * Version:     1.1.2
 * Author:      Candler Analytics
 * Author URI:  https://candleranalytics.com/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: candler-analytics
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 11.4
 *
 * @package Candler_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How events reach Candler
 *
 *   Browser (tracker.js)        page views, product views, cart views, checkout starts,
 *                               clicks, scrolling and session recordings
 *   This plugin, server side    add to cart, remove from cart, purchase
 *
 * Server events are tied to the shopper's analytics session through the
 * first-party candler_vid / candler_sid cookies that tracker.js sets on this domain.
 * At checkout the IDs are saved on the order, so a purchase confirmed later
 * (for example by a Stripe webhook, with no shopper cookies) is still
 * attributed to the right visit. Purchases are sent once per order and the
 * analytics server also deduplicates by order ID.
 */
class Candler_Analytics {

	const VERSION      = '1.1.2';
	const OPTION       = 'candler_analytics';
	const ACTION_HOOK  = 'candler_analytics_send_purchase';
	const AS_GROUP     = 'candler-analytics';
	const DEFAULT_URL  = 'https://app.candleranalytics.com';
	// Tagged so signups from the plugin can be told apart in the server's access logs.
	const SIGNUP_URL   = 'https://app.candleranalytics.com/signup?ref=wordpress-plugin';
	// Order meta. Its own keys, so it can run next to another analytics plugin.
	const META_VID     = '_candler_visitor_id';
	const META_SID     = '_candler_session_id';
	const META_SENT    = '_candler_purchase_sent';
	const MAX_ATTEMPTS = 6;

	/**
	 * Server events collected during this request, sent at shutdown.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_scripts' ) );
		add_action( 'wp_ajax_candler_analytics_test', array( __CLASS__, 'ajax_test_connection' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );

		if ( ! self::configured() ) {
			return;
		}

		add_action( 'wp_head', array( __CLASS__, 'print_snippet' ), 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_page_data' ), 20 );

		// Cart changes (classic, AJAX, cart drawers and the block/Store API cart all fire these).
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 20, 6 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'on_remove_cart_item' ), 20, 2 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'on_quantity_update' ), 20, 4 );

		// Remember the analytics visit on the order.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'remember_visit_classic' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'remember_visit' ), 20, 1 );

		// Confirmed purchases only: paid, processing or completed. Never pending or on-hold.
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'schedule_purchase' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'schedule_purchase' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'schedule_purchase' ), 20, 1 );
		add_action( self::ACTION_HOOK, array( __CLASS__, 'send_purchase' ), 10, 2 );

		add_action( 'shutdown', array( __CLASS__, 'flush_queue' ), 5 );
	}

	// ---------------------------------------------------------------------
	// Settings
	// ---------------------------------------------------------------------

	/**
	 * Saved settings merged with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		$defaults = array(
			'api_url'         => self::DEFAULT_URL,
			'site_id'         => '',
			'server_key'      => '',
			'exclude_admins'  => 1,
			'require_consent' => 0,
			'anonymous_orders' => 1,
		);
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * Is there enough configuration to run?
	 *
	 * @return bool
	 */
	private static function configured() {
		$s = self::settings();
		return '' !== $s['api_url'] && '' !== $s['site_id'];
	}

	/**
	 * Settings > Candler.
	 */
	public static function admin_menu() {
		add_options_page( 'Candler', 'Candler', 'manage_options', 'candler-analytics', array( __CLASS__, 'render_settings_page' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=candler-analytics' ) ) . '">' . esc_html__( 'Settings', 'candler-analytics' ) . '</a>' );
		return $links;
	}

	/**
	 * Register the option with a sanitizer.
	 */
	public static function register_settings() {
		register_setting(
			'candler_analytics',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Validate settings. A blank server key field keeps the saved key.
	 *
	 * @param array $input Raw form input.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$old = self::settings();
		$out = array();
		$url = isset( $input['api_url'] ) ? esc_url_raw( trim( (string) $input['api_url'] ), array( 'https', 'http' ) ) : '';
		// Blank means the hosted service.
		$out['api_url'] = '' === $url ? self::DEFAULT_URL : untrailingslashit( $url );
		$site = isset( $input['site_id'] ) ? trim( (string) $input['site_id'] ) : '';
		$out['site_id'] = preg_match( '/^[a-z0-9_]{3,64}$/', $site ) ? $site : '';
		$key = isset( $input['server_key'] ) ? trim( (string) $input['server_key'] ) : '';
		$out['server_key'] = '' === $key ? $old['server_key'] : ( preg_match( '/^cdlk_[A-Za-z0-9_-]{20,100}$/', $key ) ? $key : $old['server_key'] );
		$out['exclude_admins'] = empty( $input['exclude_admins'] ) ? 0 : 1;
		$out['require_consent'] = empty( $input['require_consent'] ) ? 0 : 1;
		$out['anonymous_orders'] = empty( $input['anonymous_orders'] ) ? 0 : 1;
		if ( '' !== $out['api_url'] && 0 !== strpos( $out['api_url'], 'https://' ) && ! preg_match( '#^http://(localhost|127\.0\.0\.1)#', $out['api_url'] ) ) {
			add_settings_error( self::OPTION, 'https', __( 'The analytics URL must start with https://.', 'candler-analytics' ) );
			$out['api_url'] = $old['api_url'];
		}
		return $out;
	}

	/**
	 * Settings page.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = self::settings();
		$name = self::OPTION;
		$key_placeholder = $s['server_key']
			/* translators: %s: last four characters of the saved server key. */
			? sprintf( __( 'Saved (…%s). Leave blank to keep it.', 'candler-analytics' ), substr( $s['server_key'], -4 ) )
			: 'cdlk_…';
		?>
		<div class="wrap">
			<h1>Candler</h1>
			<?php if ( '' === $s['site_id'] && self::DEFAULT_URL === $s['api_url'] ) : ?>
				<div class="notice notice-info inline">
					<p><strong><?php esc_html_e( 'No Candler account yet?', 'candler-analytics' ); ?></strong> <?php esc_html_e( "There's a free plan. Sign up, add this store as a website, then come back here with the tracking ID and server key.", 'candler-analytics' ); ?></p>
					<p><a class="button button-primary" href="<?php echo esc_url( self::SIGNUP_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Start free', 'candler-analytics' ); ?></a></p>
				</div>
			<?php endif; ?>
			<p><?php esc_html_e( 'Copy the tracking ID and server key from your Candler dashboard: Settings, Installation.', 'candler-analytics' ); ?></p>
			<p><a href="https://candleranalytics.com/videos/install-wordpress-plugin/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Watch the setup video', 'candler-analytics' ); ?></a> · <a href="https://candleranalytics.com/woocommerce/#setup" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the setup steps', 'candler-analytics' ); ?></a></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'candler_analytics' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="candler-url"><?php esc_html_e( 'Analytics URL', 'candler-analytics' ); ?></label></th>
						<td><input id="candler-url" class="regular-text" type="url" name="<?php echo esc_attr( $name ); ?>[api_url]" value="<?php echo esc_attr( $s['api_url'] ); ?>" placeholder="<?php echo esc_attr( self::DEFAULT_URL ); ?>">
							<p class="description"><?php esc_html_e( 'Leave this as it is unless you run your own Candler server.', 'candler-analytics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="candler-site"><?php esc_html_e( 'Tracking ID', 'candler-analytics' ); ?></label></th>
						<td><input id="candler-site" class="regular-text" type="text" name="<?php echo esc_attr( $name ); ?>[site_id]" value="<?php echo esc_attr( $s['site_id'] ); ?>" placeholder="cdl_live_…"></td>
					</tr>
					<tr>
						<th scope="row"><label for="candler-key"><?php esc_html_e( 'Server key', 'candler-analytics' ); ?></label></th>
						<td>
							<input id="candler-key" class="regular-text" type="password" autocomplete="new-password" name="<?php echo esc_attr( $name ); ?>[server_key]" value="" placeholder="<?php echo esc_attr( $key_placeholder ); ?>">
							<p class="description"><?php esc_html_e( 'Used only on the server to send cart and order events. It is never printed on your pages.', 'candler-analytics' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Options', 'candler-analytics' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[exclude_admins]" value="1" <?php checked( $s['exclude_admins'] ); ?>> <?php esc_html_e( "Don't track logged-in shop managers and admins", 'candler-analytics' ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[require_consent]" value="1" <?php checked( $s['require_consent'] ); ?>> <?php echo wp_kses( __( 'Wait for cookie consent before tracking (your banner must call <code>candler.consent(true)</code>; the WP Consent API is supported automatically)', 'candler-analytics' ), array( 'code' => array() ) ); ?></label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[anonymous_orders]" value="1" <?php checked( $s['anonymous_orders'] ); ?>> <?php esc_html_e( 'Count paid orders without a tracked visit. These orders are sent without a visitor link.', 'candler-analytics' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<h2><?php esc_html_e( 'Check your setup', 'candler-analytics' ); ?></h2>
			<p><?php esc_html_e( 'Save your settings first. This test checks the tracking ID and server key. Verify a visit separately.', 'candler-analytics' ); ?></p>
			<p><button type="button" class="button" id="candler-test"><?php esc_html_e( 'Test connection', 'candler-analytics' ); ?></button> <span id="candler-test-result" role="status"></span></p>
			<p class="description"><?php echo wp_kses( __( 'After saving, clear your page cache (a caching plugin first, then any host or CDN cache) so the tracking script appears on cached pages. If a performance plugin delays or combines scripts, exclude <code>tracker.js</code>.', 'candler-analytics' ), array( 'code' => array() ) ); ?></p>
			<ol>
				<li><?php esc_html_e( 'Open your site in a logged-out window. Allow tracking if prompted and interact with a page. Check Live in Candler, then look for the visit in Recordings after you leave.', 'candler-analytics' ); ?></li>
				<?php if ( class_exists( 'WooCommerce' ) ) : ?>
					<li><?php esc_html_e( 'On a test store, add a product to the cart and complete a test payment. Check Sales for one paid order. A payment can count without a matching recording.', 'candler-analytics' ); ?></li>
				<?php endif; ?>
			</ol>
		</div>
		<?php
	}

	/**
	 * The Test connection button, on the settings page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function admin_scripts( $hook ) {
		if ( 'settings_page_candler-analytics' !== $hook ) {
			return;
		}
		$config = array(
			'url'         => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( 'candler_analytics_test' ),
			'checking'    => __( 'Checking…', 'candler-analytics' ),
			'unexpected'  => __( 'Unexpected response', 'candler-analytics' ),
			'unreachable' => __( 'Could not reach WordPress.', 'candler-analytics' ),
		);
		$js = 'var candlerTest=' . wp_json_encode( $config ) . ";\n" . <<<'JS'
document.getElementById('candler-test').addEventListener('click', function () {
	var out = document.getElementById('candler-test-result');
	out.textContent = candlerTest.checking;
	var body = new FormData();
	body.append('action', 'candler_analytics_test');
	body.append('_ajax_nonce', candlerTest.nonce);
	fetch(candlerTest.url, { method: 'POST', body: body, credentials: 'same-origin' })
		.then(function (r) { return r.json(); })
		.then(function (r) { out.textContent = r.data && r.data.message ? r.data.message : candlerTest.unexpected; out.style.color = r.success ? '#00a32a' : '#d63638'; })
		.catch(function () { out.textContent = candlerTest.unreachable; });
});
JS;
		wp_register_script( 'candler-analytics-admin', false, array(), self::VERSION, true );
		wp_enqueue_script( 'candler-analytics-admin' );
		wp_add_inline_script( 'candler-analytics-admin', $js );
	}

	/**
	 * Admin AJAX: check the analytics URL, tracking ID and server key.
	 */
	public static function ajax_test_connection() {
		check_ajax_referer( 'candler_analytics_test' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'candler-analytics' ) ), 403 );
		}
		$s = self::settings();
		if ( ! self::configured() || '' === $s['server_key'] ) {
			wp_send_json_error( array( 'message' => __( 'Save the analytics URL, tracking ID and server key first.', 'candler-analytics' ) ) );
		}
		$res = wp_remote_get(
			$s['api_url'] . '/api/server/v1/ping?site=' . rawurlencode( $s['site_id'] ),
			array(
				'timeout' => 8,
				'headers' => array( 'Authorization' => 'Bearer ' . $s['server_key'] ),
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: the connection error. */
			wp_send_json_error( array( 'message' => sprintf( __( 'Could not connect: %s', 'candler-analytics' ), $res->get_error_message() ) ) );
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 === $code && ! empty( $data['ok'] ) ) {
			$website     = isset( $data['website'] ) ? sanitize_text_field( $data['website'] ) : '';
			$environment = isset( $data['environment'] ) ? sanitize_text_field( $data['environment'] ) : '';
			/* translators: 1: website name in Candler, 2: environment, such as production. */
			wp_send_json_success( array( 'message' => sprintf( __( 'Connected to "%1$s" (%2$s).', 'candler-analytics' ), $website, $environment ) ) );
		}
		if ( 401 === $code ) {
			wp_send_json_error( array( 'message' => __( 'The tracking ID or server key is wrong.', 'candler-analytics' ) ) );
		}
		/* translators: %d: HTTP status code. */
		wp_send_json_error( array( 'message' => sprintf( __( 'Unexpected response (%d).', 'candler-analytics' ), (int) $code ) ) );
	}

	// ---------------------------------------------------------------------
	// Front end
	// ---------------------------------------------------------------------

	/**
	 * Should this request be tracked at all?
	 *
	 * @return bool
	 */
	private static function should_track() {
		$s = self::settings();
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( $s['exclude_admins'] && is_user_logged_in() && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) ) {
			return false;
		}
		return true;
	}

	/**
	 * The tracking snippet, as early as possible in <head>. It is static, so
	 * it is safe on cached pages.
	 */
	public static function print_snippet() {
		if ( ! self::should_track() ) {
			return;
		}
		$s = self::settings();
		wp_print_inline_script_tag( 'window._candlerq=window._candlerq||[];' );
		$attributes = array(
			'src'               => esc_url( $s['api_url'] . '/tracker.js' ),
			'data-site'         => $s['site_id'],
			'async'             => true,
			// Keep caching and performance plugins from delaying or combining it.
			'data-no-optimize'  => '1',
			'data-no-defer'     => '1',
			'data-cfasync'      => 'false',
		);
		if ( $s['require_consent'] ) {
			$attributes['data-consent'] = 'required';
		}
		wp_print_script_tag( $attributes );
		if ( $s['require_consent'] ) {
			// WP Consent API: follow the "statistics" category when a compatible banner is installed.
			wp_print_inline_script_tag( "document.addEventListener('wp_listen_for_consent_change',function(e){var c=e.detail||{};if(c.statistics){window._candlerq.push(['consent',c.statistics==='allow']);}});" );
		}
	}

	/**
	 * Push structured page data for the tracker: product, cart and checkout.
	 * Product pages are cacheable; cart and checkout are never cached by WooCommerce.
	 */
	public static function print_page_data() {
		if ( ! self::should_track() || ! function_exists( 'WC' ) ) {
			return;
		}
		$push = array();
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$push[] = array( 'track', 'product_view', self::product_props( $product ) );
			}
		} elseif ( function_exists( 'is_cart' ) && is_cart() && WC()->cart ) {
			$push[] = array( 'track', 'view_cart', self::cart_props() );
		} elseif ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() && WC()->cart && ! WC()->cart->is_empty() ) {
			$props              = self::cart_props();
			$props['cart_hash'] = WC()->cart->get_cart_hash();
			$push[]             = array( 'track', 'checkout_started', $props );
		}
		foreach ( $push as $item ) {
			wp_print_inline_script_tag( 'window._candlerq=window._candlerq||[];window._candlerq.push(' . wp_json_encode( $item ) . ');' );
		}
	}

	/**
	 * Product properties in the analytics format.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private static function product_props( $product ) {
		$terms    = get_the_terms( $product->get_id(), 'product_cat' );
		$category = ( $terms && ! is_wp_error( $terms ) ) ? $terms[0]->name : '';
		$price    = $product->is_type( 'variable' ) ? (float) $product->get_variation_price( 'min' ) : (float) $product->get_price();
		return array(
			'product_id'   => (string) $product->get_id(),
			'product_name' => wp_strip_all_tags( $product->get_name() ),
			'product_url'  => get_permalink( $product->get_id() ),
			'category'     => wp_strip_all_tags( $category ),
			'price'        => $price,
			'currency'     => get_woocommerce_currency(),
		);
	}

	/**
	 * Current cart as analytics items.
	 *
	 * @return array
	 */
	private static function cart_props() {
		$items = array();
		$count = 0;
		$total = 0.0;
		foreach ( WC()->cart->get_cart() as $line ) {
			$item   = self::line_item( $line );
			$items[] = $item;
			$count  += $item['qty'];
			$total  += $item['price'] * $item['qty'];
		}
		return array(
			'items'      => array_slice( $items, 0, 100 ),
			'item_count' => $count,
			'cart_total' => round( $total, 2 ),
			'currency'   => get_woocommerce_currency(),
		);
	}

	/**
	 * One cart line in the analytics format. Variations report the parent
	 * product ID (so product analytics group them) and the chosen options as the variant.
	 *
	 * @param array $line Cart line.
	 * @return array
	 */
	private static function line_item( $line ) {
		$product = isset( $line['data'] ) ? $line['data'] : null;
		$qty     = isset( $line['quantity'] ) ? (int) $line['quantity'] : 1;
		return array(
			'id'      => (string) ( isset( $line['product_id'] ) ? $line['product_id'] : ( $product ? $product->get_id() : '' ) ),
			'name'    => $product ? wp_strip_all_tags( $product->get_name() ) : '',
			'variant' => self::variant_label( isset( $line['variation'] ) ? $line['variation'] : array() ),
			'price'   => $product ? (float) wc_get_price_excluding_tax( $product ) : 0.0,
			'qty'     => $qty,
		);
	}

	/**
	 * "20 in / Gold" from variation attributes.
	 *
	 * @param array $variation Attribute map.
	 * @return string
	 */
	private static function variant_label( $variation ) {
		$parts = array();
		foreach ( (array) $variation as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$taxonomy = str_replace( 'attribute_', '', $key );
			$term     = taxonomy_exists( $taxonomy ) ? get_term_by( 'slug', $value, $taxonomy ) : false;
			$parts[]  = $term ? $term->name : $value;
		}
		return substr( wp_strip_all_tags( implode( ' / ', $parts ) ), 0, 190 );
	}

	// ---------------------------------------------------------------------
	// Server-side cart events
	// ---------------------------------------------------------------------

	/**
	 * Analytics IDs from this shopper's first-party cookies.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function visit_ids() {
		$vid = isset( $_COOKIE['candler_vid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['candler_vid'] ) ) : '';
		$sid = isset( $_COOKIE['candler_sid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['candler_sid'] ) ) : '';
		$ok  = '/^[a-z0-9]{8,40}$/';
		return array( preg_match( $ok, $vid ) ? $vid : '', preg_match( $ok, $sid ) ? $sid : '' );
	}

	/**
	 * Queue an event for this request. Only shoppers with an analytics session
	 * are reported (no session means the tracker never ran or consent was declined).
	 *
	 * @param string $type  Event type.
	 * @param array  $props Properties.
	 */
	private static function queue( $type, $props ) {
		list( $vid, $sid ) = self::visit_ids();
		if ( '' === $sid ) {
			return;
		}
		self::$queue[] = array(
			'type'       => $type,
			'id'         => $type . '-' . wp_generate_uuid4(),
			'ts'         => (int) round( microtime( true ) * 1000 ),
			'visitor_id' => $vid,
			'session_id' => $sid,
			'props'      => $props,
		);
	}

	/**
	 * Cart total from line prices (cart totals are not always calculated mid-request).
	 *
	 * @return float
	 */
	private static function cart_total() {
		$total = 0.0;
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $line ) {
				$item   = self::line_item( $line );
				$total += $item['price'] * $item['qty'];
			}
		}
		return round( $total, 2 );
	}

	/**
	 * Fires for every add to cart, whatever triggered it.
	 *
	 * @param string $key            Cart item key.
	 * @param int    $product_id     Product ID.
	 * @param int    $quantity       Quantity added.
	 * @param int    $variation_id   Variation ID.
	 * @param array  $variation      Variation attributes.
	 * @param array  $cart_item_data Extra data.
	 */
	public static function on_add_to_cart( $key, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) {
		unset( $key, $cart_item_data );
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}
		$parent = wc_get_product( $product_id );
		self::queue(
			'add_to_cart',
			array(
				'product_id'   => (string) $product_id,
				'product_name' => wp_strip_all_tags( $parent ? $parent->get_name() : $product->get_name() ),
				'variant'      => self::variant_label( $variation ),
				'price'        => (float) wc_get_price_excluding_tax( $product ),
				'quantity'     => (int) $quantity,
				'currency'     => get_woocommerce_currency(),
			)
		);
	}

	/**
	 * Fires just before a line is removed from the cart.
	 *
	 * @param string  $key  Cart item key.
	 * @param WC_Cart $cart Cart.
	 */
	public static function on_remove_cart_item( $key, $cart ) {
		$line = isset( $cart->cart_contents[ $key ] ) ? $cart->cart_contents[ $key ] : null;
		if ( ! $line ) {
			return;
		}
		$item = self::line_item( $line );
		self::queue(
			'remove_from_cart',
			array(
				'product_id'   => $item['id'],
				'product_name' => $item['name'],
				'variant'      => $item['variant'],
				'price'        => $item['price'],
				'quantity'     => $item['qty'],
				'currency'     => get_woocommerce_currency(),
			)
		);
	}

	/**
	 * Quantity changes on the cart page count as adds or removals of the difference.
	 *
	 * @param string  $key      Cart item key.
	 * @param int     $quantity New quantity.
	 * @param int     $old      Old quantity.
	 * @param WC_Cart $cart     Cart.
	 */
	public static function on_quantity_update( $key, $quantity, $old, $cart ) {
		$diff = (int) $quantity - (int) $old;
		$line = isset( $cart->cart_contents[ $key ] ) ? $cart->cart_contents[ $key ] : null;
		if ( ! $diff || ! $line ) {
			return;
		}
		$item = self::line_item( $line );
		self::queue(
			$diff > 0 ? 'add_to_cart' : 'remove_from_cart',
			array(
				'product_id'   => $item['id'],
				'product_name' => $item['name'],
				'variant'      => $item['variant'],
				'price'        => $item['price'],
				'quantity'     => abs( $diff ),
				'currency'     => get_woocommerce_currency(),
			)
		);
	}

	/**
	 * Send queued cart events without making the shopper wait.
	 */
	public static function flush_queue() {
		if ( ! self::$queue ) {
			return;
		}
		$s = self::settings();
		if ( '' === $s['server_key'] ) {
			self::$queue = array();
			return;
		}
		$total = self::cart_total();
		foreach ( self::$queue as &$event ) {
			$event['props']['cart_total'] = $total;
		}
		unset( $event );
		self::post( array( 'site' => $s['site_id'], 'events' => self::$queue ), false );
		self::$queue = array();
	}

	// ---------------------------------------------------------------------
	// Orders
	// ---------------------------------------------------------------------

	/**
	 * Classic checkout.
	 *
	 * @param int      $order_id Order ID.
	 * @param array    $posted   Posted data.
	 * @param WC_Order $order    Order.
	 */
	public static function remember_visit_classic( $order_id, $posted, $order ) {
		unset( $order_id, $posted );
		self::remember_visit( $order );
	}

	/**
	 * Save the shopper's analytics IDs on the order (block and classic checkout).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function remember_visit( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		list( $vid, $sid ) = self::visit_ids();
		if ( '' === $sid ) {
			return;
		}
		$order->update_meta_data( self::META_VID, $vid );
		$order->update_meta_data( self::META_SID, $sid );
		$order->save_meta_data();
	}

	/**
	 * Queue the purchase in the background (Action Scheduler), once per order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function schedule_purchase( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::META_SENT ) ) {
			return;
		}
		$s = self::settings();
		if ( '' === $s['server_key'] ) {
			return;
		}
		if ( ! $order->get_meta( self::META_SID ) && ! $s['anonymous_orders'] ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::ACTION_HOOK, array( (int) $order_id, 1 ), self::AS_GROUP ) ) {
				as_enqueue_async_action( self::ACTION_HOOK, array( (int) $order_id, 1 ), self::AS_GROUP );
			}
		} else {
			self::send_purchase( (int) $order_id, 1 );
		}
	}

	/**
	 * Send one confirmed purchase. Retries with backoff on failure.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Attempt number.
	 */
	public static function send_purchase( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( self::META_SENT ) ) {
			return;
		}
		$s     = self::settings();
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$qty       = max( 1, (int) $item->get_quantity() );
			$parent    = wc_get_product( $item->get_product_id() );
			$variation = $item->get_variation_id() ? wc_get_product( $item->get_variation_id() ) : null;
			// Variant from product attributes only. Other item meta can hold personal
			// text (an engraving, a gift note) and is never sent.
			$variant = $variation ? self::variant_label( $variation->get_variation_attributes() ) : '';
			$items[] = array(
				'id'      => (string) $item->get_product_id(),
				'name'    => wp_strip_all_tags( $parent ? $parent->get_name() : $item->get_name() ),
				'variant' => $variant,
				'price'   => round( (float) $item->get_subtotal() / $qty, 2 ),
				'qty'     => $qty,
			);
		}
		$event = array(
			'type'  => 'purchase',
			'id'    => 'order-' . $order->get_id(),
			'ts'    => $order->get_date_paid() ? $order->get_date_paid()->getTimestamp() * 1000 : (int) round( microtime( true ) * 1000 ),
			'props' => array(
				'order_id' => (string) $order->get_order_number(),
				'revenue'  => (float) $order->get_total(),
				'currency' => $order->get_currency(),
				'discount' => (float) $order->get_discount_total(),
				'tax'      => (float) $order->get_total_tax(),
				'shipping' => (float) $order->get_shipping_total(),
				'coupon'   => substr( implode( ',', $order->get_coupon_codes() ), 0, 100 ),
				'items'    => array_slice( $items, 0, 100 ),
			),
		);
		$vid = (string) $order->get_meta( self::META_VID );
		$sid = (string) $order->get_meta( self::META_SID );
		if ( '' !== $sid ) {
			$event['visitor_id'] = $vid;
			$event['session_id'] = $sid;
		}
		$ok = self::post( array( 'site' => $s['site_id'], 'events' => array( $event ) ), true );
		if ( $ok ) {
			$order->update_meta_data( self::META_SENT, time() );
			$order->save_meta_data();
			return;
		}
		if ( $attempt < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
			// 1, 4, 16, 64 minutes...
			as_schedule_single_action( time() + 60 * ( 4 ** ( $attempt - 1 ) ), self::ACTION_HOOK, array( (int) $order_id, $attempt + 1 ), self::AS_GROUP );
		}
	}

	/**
	 * POST events to the analytics server.
	 *
	 * @param array $payload  Body.
	 * @param bool  $blocking Wait for the response.
	 * @return bool True when accepted (always true for non-blocking sends).
	 */
	private static function post( $payload, $blocking ) {
		$s   = self::settings();
		$res = wp_remote_post(
			$s['api_url'] . '/api/server/v1/events',
			array(
				'timeout'  => $blocking ? 10 : 2,
				'blocking' => $blocking,
				'headers'  => array(
					'Authorization' => 'Bearer ' . $s['server_key'],
					'Content-Type'  => 'application/json',
				),
				'body'     => wp_json_encode( $payload ),
			)
		);
		if ( ! $blocking ) {
			return true;
		}
		if ( is_wp_error( $res ) ) {
			return false;
		}
		return 200 === (int) wp_remote_retrieve_response_code( $res );
	}
}

add_action( 'plugins_loaded', array( 'Candler_Analytics', 'init' ) );

// High-Performance Order Storage compatible (orders are only read and written through WC_Order).
// Block cart and checkout compatible (the Store API checkout hook saves the visit on the order).
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);
