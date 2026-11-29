<?php
/**
 * Mailing Engineer — WooCommerce Event Hooks, Magic Cart & Nonce-Protected AJAX Bridge
 *
 * All hooks short-circuit immediately when the merchant has not connected their
 * Mailing Engineer account in Settings -> Mailing Engineer.
 *
 * @package MailingEngineer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mailing_Engineer_Events {

	/**
	 * Read-only sanitized recovery items/coupon detected on a storefront GET visit.
	 * State is never mutated on GET; shoppers confirm via a nonce-protected POST form.
	 *
	 * @var array{cart:string,coupon:string}|null
	 */
	private static $pending_recovery = null;

	/**
	 * Register WooCommerce, WordPress, admin-post, and AJAX hooks.
	 */
	public static function init() {
		add_filter( 'query_vars', array( __CLASS__, 'register_query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'prepare_cart_recovery_banner' ), 5 );
		add_action( 'wp_footer', array( __CLASS__, 'render_cart_recovery_banner' ) );

		add_action( 'admin_post_mailing_engineer_restore_cart', array( __CLASS__, 'handle_restore_cart_post' ) );
		add_action( 'admin_post_nopriv_mailing_engineer_restore_cart', array( __CLASS__, 'handle_restore_cart_post' ) );

		add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_checkout_optin_checkbox' ) );
		add_action( 'woocommerce_checkout_update_order_meta', array( __CLASS__, 'save_classic_checkout_meta' ), 10, 1 );

		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add_to_cart' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_classic_checkout_order_processed' ), 25, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_blocks_checkout_order_processed' ), 25, 1 );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order_fallback' ), 30, 1 );

		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_completed' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_order_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_order_refunded' ), 20, 1 );
		add_action( 'save_post_shop_coupon', array( __CLASS__, 'on_coupon_saved' ), 20, 2 );
		add_action( 'user_register', array( __CLASS__, 'on_user_registered' ), 10, 1 );

		add_action( 'wp_ajax_mailing_engineer_front_capture', array( __CLASS__, 'handle_front_capture_ajax' ) );
		add_action( 'wp_ajax_nopriv_mailing_engineer_front_capture', array( __CLASS__, 'handle_front_capture_ajax' ) );
	}

	/**
	 * Register public storefront query variables for cart recovery links.
	 *
	 * @param array $vars Existing WordPress query variables.
	 * @return array
	 */
	public static function register_query_vars( $vars ) {
		$vars[] = 'mailing_engineer_cart';
		$vars[] = 'mailing_engineer_coupon';
		return $vars;
	}

	/**
	 * Parse and sanitize cart/coupon recovery query variables read-only on GET.
	 * Never modifies cart or session state during GET requests (prevents GET CSRF).
	 */
	public static function prepare_cart_recovery_banner() {
		if ( is_admin() || ! mailing_engineer_is_connected() || ! function_exists( 'WC' ) ) {
			return;
		}

		$raw_cp   = sanitize_text_field( (string) get_query_var( 'mailing_engineer_coupon', '' ) );
		$raw_cart = sanitize_text_field( (string) get_query_var( 'mailing_engineer_cart', '' ) );

		$clean_cp = '';
		if ( '' !== $raw_cp && preg_match( '/^[A-Za-z0-9_-]{2,48}$/', $raw_cp ) ) {
			$clean_cp = strtoupper( $raw_cp );
		}

		$clean_pairs = array();
		if ( '' !== $raw_cart ) {
			$pairs = array_slice( explode( ',', $raw_cart ), 0, 12 );
			foreach ( $pairs as $pair ) {
				$parts = explode( ':', trim( $pair ) );
				$pid   = isset( $parts[0] ) ? absint( $parts[0] ) : 0;
				$qty   = isset( $parts[1] ) ? max( 1, min( 50, absint( $parts[1] ) ) ) : 1;
				if ( $pid > 0 ) {
					$prod_obj = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
					if ( is_object( $prod_obj ) && method_exists( $prod_obj, 'get_status' ) && 'publish' === $prod_obj->get_status() ) {
						$clean_pairs[] = $pid . ':' . $qty;
					}
				}
			}
		}

		if ( ! empty( $clean_pairs ) || '' !== $clean_cp ) {
			self::$pending_recovery = array(
				'cart'   => implode( ',', $clean_pairs ),
				'coupon' => $clean_cp,
			);
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_recovery_styles' ) );
		}
	}

	/**
	 * Enqueue storefront recovery bar stylesheet only when a recovery prompt is shown.
	 */
	public static function enqueue_recovery_styles() {
		wp_enqueue_style(
			'mailing-engineer-recovery',
			MAILING_ENGINEER_PLUGIN_URL . 'assets/css/storefront-recovery.css',
			array(),
			MAILING_ENGINEER_VERSION
		);
	}

	/**
	 * Render a clean, nonce-protected POST confirmation bar when a shopper arrives
	 * via a cart recovery or coupon link.
	 */
	public static function render_cart_recovery_banner() {
		if ( ! is_array( self::$pending_recovery ) ) {
			return;
		}
		$cart_val   = (string) self::$pending_recovery['cart'];
		$coupon_val = (string) self::$pending_recovery['coupon'];
		if ( '' === $cart_val && '' === $coupon_val ) {
			return;
		}

		$btn_label = '' !== $cart_val
			? __( 'Restore Saved Cart', 'mailing-engineer' )
			: __( 'Apply Discount Code', 'mailing-engineer' );

		$msg_text = '' !== $cart_val && '' !== $coupon_val
			? sprintf(
				/* translators: %s: coupon code */
				__( 'Your saved items and coupon %s are ready to be restored.', 'mailing-engineer' ),
				$coupon_val
			)
			: ( '' !== $cart_val
				? __( 'Your saved cart items are ready to be restored.', 'mailing-engineer' )
				: sprintf(
					/* translators: %s: coupon code */
					__( 'Discount code %s is ready to be applied to your cart.', 'mailing-engineer' ),
					$coupon_val
				)
			);
		?>
		<div class="mailing-engineer-recovery-bar" role="region" aria-label="<?php echo esc_attr__( 'Cart recovery', 'mailing-engineer' ); ?>">
			<p class="mailing-engineer-recovery-bar__text"><?php echo esc_html( $msg_text ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mailing-engineer-recovery-bar__form">
				<?php wp_nonce_field( 'mailing_engineer_restore_cart', 'mailing_engineer_cart_nonce' ); ?>
				<input type="hidden" name="action" value="mailing_engineer_restore_cart" />
				<input type="hidden" name="mailing_engineer_cart_items" value="<?php echo esc_attr( $cart_val ); ?>" />
				<input type="hidden" name="mailing_engineer_coupon_code" value="<?php echo esc_attr( $coupon_val ); ?>" />
				<button type="submit" class="mailing-engineer-recovery-bar__btn"><?php echo esc_html( $btn_label ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle nonce-protected POST cart restoration and coupon application via admin-post.php.
	 */
	public static function handle_restore_cart_post() {
		if (
			! isset( $_POST['mailing_engineer_cart_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mailing_engineer_cart_nonce'] ) ), 'mailing_engineer_restore_cart' )
		) {
			wp_die( esc_html__( 'Security check failed. Please refresh the page and try again.', 'mailing-engineer' ), 403 );
		}

		if ( ! mailing_engineer_is_connected() || ! function_exists( 'WC' ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		if ( function_exists( 'wc_load_cart' ) && null === WC()->cart ) {
			wc_load_cart();
		}
		if ( ! WC()->cart ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		$raw_cp = isset( $_POST['mailing_engineer_coupon_code'] ) ? sanitize_text_field( wp_unslash( $_POST['mailing_engineer_coupon_code'] ) ) : '';
		if ( '' !== $raw_cp && preg_match( '/^[A-Za-z0-9_-]{2,48}$/', $raw_cp ) ) {
			$clean_cp = strtoupper( $raw_cp );
			if ( WC()->session ) {
				WC()->session->set( 'mailing_engineer_pending_coupon', $clean_cp );
			}
		}

		$raw_cart = isset( $_POST['mailing_engineer_cart_items'] ) ? sanitize_text_field( wp_unslash( $_POST['mailing_engineer_cart_items'] ) ) : '';
		if ( '' !== $raw_cart ) {
			$pairs = array_slice( explode( ',', $raw_cart ), 0, 12 );
			foreach ( $pairs as $pair ) {
				$parts = explode( ':', trim( $pair ) );
				$pid   = isset( $parts[0] ) ? absint( $parts[0] ) : 0;
				$qty   = isset( $parts[1] ) ? max( 1, min( 50, absint( $parts[1] ) ) ) : 1;
				if ( $pid > 0 ) {
					$prod_obj = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
					if ( is_object( $prod_obj ) && method_exists( $prod_obj, 'get_status' ) && 'publish' === $prod_obj->get_status() ) {
						WC()->cart->add_to_cart( $pid, $qty );
					}
				}
			}
		}

		$pending_cp = WC()->session ? (string) WC()->session->get( 'mailing_engineer_pending_coupon' ) : '';
		if ( '' !== $pending_cp && ! WC()->cart->is_empty() && ! WC()->cart->has_discount( $pending_cp ) ) {
			WC()->cart->apply_coupon( $pending_cp );
			if ( WC()->cart->has_discount( $pending_cp ) && WC()->session ) {
				WC()->session->set( 'mailing_engineer_pending_coupon', '' );
			}
		}

		$redirect_url = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Render optional marketing opt-in checkbox with its own nonce field on classic WooCommerce checkout.
	 */
	public static function render_checkout_optin_checkbox() {
		if ( ! mailing_engineer_is_connected() || ! mailing_engineer_get_option_bool( 'mailing_engineer_enable_checkout_optin', false ) ) {
			return;
		}
		$label = (string) get_option(
			'mailing_engineer_checkout_optin_label',
			__( 'I would like to receive exclusive offers, discounts, and updates by email.', 'mailing-engineer' )
		);
		echo '<p class="form-row validate-optional">';
		wp_nonce_field( 'mailing_engineer_checkout_optin', 'mailing_engineer_optin_nonce' );
		echo '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">';
		echo '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="mailing_engineer_marketing_optin" id="mailing_engineer_marketing_optin" value="1" /> ';
		echo '<span>' . esc_html( $label ) . '</span>';
		echo '</label></p>';
	}

	/**
	 * Persist marketing consent and attribution metadata during classic WooCommerce checkout.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function save_classic_checkout_meta( $order_id ) {
		if ( ! mailing_engineer_is_connected() || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! is_object( $order ) ) {
			return;
		}

		$optin = 'no';
		if (
			isset( $_POST['mailing_engineer_optin_nonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mailing_engineer_optin_nonce'] ) ), 'mailing_engineer_checkout_optin' )
		) {
			$optin_raw = isset( $_POST['mailing_engineer_marketing_optin'] ) ? sanitize_text_field( wp_unslash( $_POST['mailing_engineer_marketing_optin'] ) ) : '';
			$optin     = ( '1' === $optin_raw ) ? 'yes' : 'no';
		}

		$order->update_meta_data( '_mailing_engineer_marketing_optin', $optin );

		$sid = ! empty( $_COOKIE['me_sid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['me_sid'] ) ) : '';
		if ( '' === $sid && class_exists( 'Mailing_Engineer_Frontend' ) ) {
			$sid = Mailing_Engineer_Frontend::get_session_id();
		}
		if ( '' !== $sid ) {
			$order->update_meta_data( '_mailing_engineer_sid', $sid );
		}
		if ( ! empty( $_COOKIE['me_ad_attr'] ) ) {
			$order->update_meta_data( '_mailing_engineer_ad_attr', sanitize_text_field( wp_unslash( $_COOKIE['me_ad_attr'] ) ) );
		}
		$order->save();
	}

	/**
	 * Send full cart snapshot webhook when an item is added to cart.
	 *
	 * @param string $cart_item_key Cart item hash.
	 * @param int    $product_id    Product ID.
	 * @param int    $quantity      Quantity added.
	 */
	public static function on_add_to_cart( $cart_item_key, $product_id, $quantity ) {
		if ( ! mailing_engineer_is_connected() || ! function_exists( 'wc_get_product' ) || ! function_exists( 'WC' ) ) {
			return;
		}
		$product = wc_get_product( absint( $product_id ) );
		if ( ! is_object( $product ) ) {
			return;
		}

		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
		$email    = '';
		if ( is_user_logged_in() ) {
			$u     = wp_get_current_user();
			$email = ( $u && ! empty( $u->user_email ) ) ? sanitize_email( $u->user_email ) : '';
		}
		if ( '' === $email && WC()->customer && method_exists( WC()->customer, 'get_billing_email' ) ) {
			$email = sanitize_email( (string) WC()->customer->get_billing_email() );
		}
		if ( '' === $email && WC()->session ) {
			$email = sanitize_email( (string) WC()->session->get( 'mailing_engineer_captured_email' ) );
		}

		$cart_items = Mailing_Engineer_Sync::get_wc_cart_items_payload( $currency );
		if ( empty( $cart_items ) ) {
			$fmt        = Mailing_Engineer_Sync::format_wc_product( $product, $currency );
			$cart_items = array(
				array(
					'id'         => (string) $product->get_id(),
					'product_id' => (string) $product->get_id(),
					'title'      => (string) $product->get_name(),
					'price'      => (string) $product->get_price() . ' ' . $currency,
					'qty'        => max( 1, absint( $quantity ) ),
					'quantity'   => max( 1, absint( $quantity ) ),
					'image'      => is_array( $fmt ) ? $fmt['image'] : '',
					'image_url'  => is_array( $fmt ) ? $fmt['image'] : '',
					'url'        => (string) get_permalink( $product->get_id() ),
				),
			);
		}

		mailing_engineer_send_webhook_event(
			'add_to_cart',
			array(
				'email'        => $email,
				'cart_total'   => WC()->cart ? WC()->cart->get_cart_contents_total() : $product->get_price(),
				'currency'     => $currency,
				'checkout_url' => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/cart' ),
				'items'        => $cart_items,
			)
		);
	}

	/**
	 * Dispatch order_created webhook exactly once per order across Classic, Blocks, and Admin checkouts.
	 *
	 * @param int           $order_id  WooCommerce order ID.
	 * @param WC_Order|null $order_obj Optional WC_Order instance.
	 */
	public static function dispatch_order_created_once( $order_id, $order_obj = null ) {
		static $dispatched_ids = array();

		if ( ! mailing_engineer_is_connected() ) {
			return;
		}
		$oid = absint( $order_id );
		if ( $oid <= 0 || isset( $dispatched_ids[ $oid ] ) ) {
			return;
		}
		if ( ! is_object( $order_obj ) && function_exists( 'wc_get_order' ) ) {
			$order_obj = wc_get_order( $oid );
		}
		if ( ! is_object( $order_obj ) ) {
			return;
		}

		$status = method_exists( $order_obj, 'get_status' ) ? (string) $order_obj->get_status() : '';
		if ( in_array( $status, array( 'checkout-draft', 'auto-draft', 'trash' ), true ) ) {
			return;
		}

		$email = sanitize_email( (string) $order_obj->get_billing_email() );
		if ( '' === $email ) {
			return;
		}

		if ( '1' === (string) $order_obj->get_meta( '_mailing_engineer_order_webhook_sent' ) ) {
			$dispatched_ids[ $oid ] = true;
			return;
		}

		$dispatched_ids[ $oid ] = true;
		$order_obj->update_meta_data( '_mailing_engineer_order_webhook_sent', '1' );
		$order_obj->save();

		$optin_meta = $order_obj->get_meta( '_mailing_engineer_marketing_optin' );
		if ( '' === (string) $optin_meta ) {
			$optin_meta = $order_obj->get_meta( '_me_marketing_optin' );
		}
		$marketing_optin = null;
		if ( 'yes' === (string) $optin_meta || '1' === (string) $optin_meta ) {
			$marketing_optin = 'yes';
		} elseif ( 'no' === (string) $optin_meta || '0' === (string) $optin_meta ) {
			$marketing_optin = 'no';
		}

		$coupon_codes = method_exists( $order_obj, 'get_coupon_codes' ) ? $order_obj->get_coupon_codes() : array();

		mailing_engineer_send_webhook_event(
			'order_created',
			array(
				'order_id'        => $order_obj->get_order_number(),
				'email'           => $email,
				'phone'           => $order_obj->get_billing_phone(),
				'first_name'      => $order_obj->get_billing_first_name(),
				'last_name'       => $order_obj->get_billing_last_name(),
				'city'            => $order_obj->get_billing_city(),
				'zip'             => $order_obj->get_billing_postcode(),
				'country_code'    => $order_obj->get_billing_country(),
				'me_sid'          => (string) $order_obj->get_meta( '_mailing_engineer_sid' ),
				'me_ad_attr'      => (string) $order_obj->get_meta( '_mailing_engineer_ad_attr' ),
				'total'           => $order_obj->get_total(),
				'currency'        => $order_obj->get_currency(),
				'checkout_url'    => $order_obj->get_view_order_url(),
				'coupon_codes'    => $coupon_codes,
				'marketing_optin' => $marketing_optin,
				'items'           => Mailing_Engineer_Sync::format_order_items( $order_obj ),
			)
		);
	}

	/**
	 * Classic checkout order processed hook (fires after order meta is saved).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_classic_checkout_order_processed( $order_id ) {
		self::dispatch_order_created_once( $order_id );
	}

	/**
	 * WooCommerce Blocks Checkout (Store API) processed hook.
	 *
	 * @param WC_Order $order Order instance.
	 */
	public static function on_blocks_checkout_order_processed( $order ) {
		if ( ! mailing_engineer_is_connected() || ! is_object( $order ) || ! method_exists( $order, 'get_id' ) ) {
			return;
		}
		$dirty = false;
		if ( '' === (string) $order->get_meta( '_mailing_engineer_sid' ) && ! empty( $_COOKIE['me_sid'] ) ) {
			$order->update_meta_data( '_mailing_engineer_sid', sanitize_text_field( wp_unslash( $_COOKIE['me_sid'] ) ) );
			$dirty = true;
		}
		if ( '' === (string) $order->get_meta( '_mailing_engineer_ad_attr' ) && ! empty( $_COOKIE['me_ad_attr'] ) ) {
			$order->update_meta_data( '_mailing_engineer_ad_attr', sanitize_text_field( wp_unslash( $_COOKIE['me_ad_attr'] ) ) );
			$dirty = true;
		}
		if ( $dirty ) {
			$order->save();
		}
		self::dispatch_order_created_once( $order->get_id(), $order );
	}

	/**
	 * Admin / REST API / POS order creation fallback (skips live frontend checkout handled above).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_new_order_fallback( $order_id ) {
		if ( ! mailing_engineer_is_connected() ) {
			return;
		}
		if ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT ) {
			return;
		}
		$req_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( false !== strpos( $req_uri, '/wc/store/' ) ) {
			return;
		}
		self::dispatch_order_created_once( $order_id );
	}

	/**
	 * Order completed / fulfilled webhook with courier AWB tracking metadata.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_order_completed( $order_id ) {
		if ( ! mailing_engineer_is_connected() || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! is_object( $order ) ) {
			return;
		}
		$awb_info = Mailing_Engineer_Sync::extract_order_awb_info( $order );

		mailing_engineer_send_webhook_event(
			'order_fulfilled',
			array(
				'order_id'     => $order->get_order_number(),
				'email'        => $order->get_billing_email(),
				'first_name'   => $order->get_billing_first_name(),
				'last_name'    => $order->get_billing_last_name(),
				'phone'        => $order->get_billing_phone(),
				'total'        => $order->get_total(),
				'currency'     => $order->get_currency(),
				'awb'          => $awb_info['awb'],
				'awb_number'   => $awb_info['awb'],
				'curier'       => $awb_info['curier'],
				'courier_name' => $awb_info['curier'],
				'tracking_url' => $awb_info['tracking_url'],
				'checkout_url' => '' !== $awb_info['tracking_url'] ? $awb_info['tracking_url'] : $order->get_view_order_url(),
				'items'        => Mailing_Engineer_Sync::format_order_items( $order ),
			)
		);
	}

	/**
	 * Order cancelled webhook.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_order_cancelled( $order_id ) {
		if ( ! mailing_engineer_is_connected() || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! is_object( $order ) ) {
			return;
		}
		mailing_engineer_send_webhook_event(
			'order_cancelled',
			array(
				'order_id'     => $order->get_order_number(),
				'order_number' => $order->get_order_number(),
				'status'       => 'cancelled',
				'email'        => $order->get_billing_email(),
				'first_name'   => $order->get_billing_first_name(),
				'last_name'    => $order->get_billing_last_name(),
				'phone'        => $order->get_billing_phone(),
				'total'        => $order->get_total(),
				'currency'     => $order->get_currency(),
				'checkout_url' => $order->get_view_order_url(),
				'items'        => Mailing_Engineer_Sync::format_order_items( $order ),
			)
		);
	}

	/**
	 * Order refunded webhook.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_order_refunded( $order_id ) {
		if ( ! mailing_engineer_is_connected() || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( absint( $order_id ) );
		if ( ! is_object( $order ) ) {
			return;
		}
		$refunded_total = method_exists( $order, 'get_total_refunded' ) ? (float) $order->get_total_refunded() : 0.0;
		$eff_refund     = $refunded_total > 0 ? $refunded_total : (float) $order->get_total();

		mailing_engineer_send_webhook_event(
			'order_refunded',
			array(
				'order_id'      => $order->get_order_number(),
				'order_number'  => $order->get_order_number(),
				'status'        => 'refunded',
				'email'         => $order->get_billing_email(),
				'first_name'    => $order->get_billing_first_name(),
				'last_name'     => $order->get_billing_last_name(),
				'phone'         => $order->get_billing_phone(),
				'total'         => (string) $eff_refund,
				'refund_amount' => (string) $eff_refund,
				'order_total'   => (string) $order->get_total(),
				'currency'      => $order->get_currency(),
				'checkout_url'  => $order->get_view_order_url(),
				'items'         => Mailing_Engineer_Sync::format_order_items( $order ),
			)
		);
	}

	/**
	 * Coupon published / updated webhook.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function on_coupon_saved( $post_id, $post ) {
		if ( ! mailing_engineer_is_connected() ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! $post || 'publish' !== $post->post_status || ! class_exists( 'WC_Coupon' ) ) {
			return;
		}

		$wc_coupon = new WC_Coupon( absint( $post_id ) );
		$code      = $wc_coupon->get_code();
		if ( '' === $code ) {
			return;
		}
		$exp = $wc_coupon->get_date_expires();

		mailing_engineer_send_webhook_event(
			'coupon_updated',
			array(
				'store_url' => home_url( '/' ),
				'currency'  => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON',
				'coupon'    => array(
					'id'             => absint( $post_id ),
					'code'           => strtoupper( $code ),
					'discount_type'  => $wc_coupon->get_discount_type(),
					'amount'         => $wc_coupon->get_amount(),
					'minimum_amount' => $wc_coupon->get_minimum_amount(),
					'date_expires'   => $exp ? $exp->date( 'c' ) : null,
				),
			)
		);
	}

	/**
	 * New WordPress account registration webhook (always sends explicit stored consent flag, never forced opt-in).
	 *
	 * @param int $user_id WordPress user ID.
	 */
	public static function on_user_registered( $user_id ) {
		if ( ! mailing_engineer_is_connected() ) {
			return;
		}
		$uid = absint( $user_id );
		$u   = get_userdata( $uid );
		if ( ! $u || empty( $u->user_email ) ) {
			return;
		}

		$optin_meta = (string) get_user_meta( $uid, '_mailing_engineer_marketing_optin', true );
		$optin      = ( 'yes' === $optin_meta || '1' === $optin_meta ) ? 'yes' : 'no';

		mailing_engineer_send_webhook_event(
			'welcome_subscriber',
			array(
				'email'           => sanitize_email( $u->user_email ),
				'first_name'      => ! empty( $u->first_name ) ? sanitize_text_field( $u->first_name ) : sanitize_text_field( $u->display_name ),
				'marketing_optin' => $optin,
			)
		);
	}

	/**
	 * Nonce-protected, rate-limited AJAX bridge for storefront product views,
	 * guest checkout email identification, and opt-in newsletter forms.
	 */
	public static function handle_front_capture_ajax() {
		if ( ! mailing_engineer_is_connected() ) {
			wp_send_json_error( array( 'message' => 'Not connected' ), 400 );
		}
		if ( ! check_ajax_referer( 'mailing_engineer_front_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Invalid nonce' ), 403 );
		}

		$raw_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		$ip     = preg_replace( '/[^0-9a-fA-F:.,]/', '', $raw_ip );
		$rl_key = 'mailing_engineer_rl_' . md5( is_string( $ip ) ? $ip : '0.0.0.0' );
		$hits   = absint( get_transient( $rl_key ) );
		if ( $hits > 30 ) {
			wp_send_json_error( array( 'message' => 'Rate limit exceeded' ), 429 );
		}
		set_transient( $rl_key, $hits + 1, 300 );

		$cap_type   = isset( $_POST['capture_type'] ) ? sanitize_key( wp_unslash( $_POST['capture_type'] ) ) : '';
		$raw_email  = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$first_name = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last_name  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		$phone      = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';

		if ( 'popup_subscribe' === $cap_type && is_email( $raw_email ) ) {
			if ( ! mailing_engineer_get_option_bool( 'mailing_engineer_enable_third_party_forms', false ) ) {
				wp_send_json_success( array( 'captured' => false ) );
			}
			mailing_engineer_send_webhook_event(
				'welcome_subscriber',
				array(
					'email'           => strtolower( $raw_email ),
					'first_name'      => $first_name,
					'last_name'       => $last_name,
					'phone'           => $phone,
					'marketing_optin' => 'yes',
					'form_source'     => 'storefront_popup_form',
				),
				false
			);
			wp_send_json_success( array( 'captured' => true ) );
		}

		if ( 'checkout_email' === $cap_type && is_email( $raw_email ) ) {
			if ( ! mailing_engineer_get_option_bool( 'mailing_engineer_enable_behavioral_tracking', false ) ) {
				wp_send_json_success( array( 'captured' => false ) );
			}
			if ( function_exists( 'WC' ) && WC()->session ) {
				WC()->session->set( 'mailing_engineer_captured_email', strtolower( $raw_email ) );
				if ( '' !== $phone ) {
					WC()->session->set( 'mailing_engineer_captured_phone', $phone );
				}
			}
			$currency   = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
			$cart_items = Mailing_Engineer_Sync::get_wc_cart_items_payload( $currency );
			$cart_total = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->get_cart_contents_total() : 0;
			$chk_url    = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout' );

			mailing_engineer_send_webhook_event(
				'checkout_started',
				array(
					'email'        => strtolower( $raw_email ),
					'first_name'   => $first_name,
					'last_name'    => $last_name,
					'phone'        => $phone,
					'cart_total'   => $cart_total,
					'currency'     => $currency,
					'checkout_url' => $chk_url,
					'items'        => $cart_items,
				),
				false
			);
			wp_send_json_success(
				array(
					'captured'    => true,
					'items_count' => count( $cart_items ),
				)
			);
		}

		if ( 'product_viewed' === $cap_type ) {
			if ( ! mailing_engineer_get_option_bool( 'mailing_engineer_enable_behavioral_tracking', false ) ) {
				wp_send_json_success( array( 'tracked' => false ) );
			}
			$pid = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
			if ( $pid > 0 && function_exists( 'wc_get_product' ) ) {
				$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
				$p_obj    = wc_get_product( $pid );
				$fmt      = Mailing_Engineer_Sync::format_wc_product( $p_obj, $currency );
				if ( is_array( $fmt ) ) {
					$em = '';
					if ( is_user_logged_in() ) {
						$u = wp_get_current_user();
						if ( $u && ! empty( $u->user_email ) ) {
							$em = strtolower( sanitize_email( $u->user_email ) );
						}
					}
					if ( '' === $em && function_exists( 'WC' ) && WC()->session ) {
						$em = sanitize_email( (string) WC()->session->get( 'mailing_engineer_captured_email' ) );
					}
					mailing_engineer_send_webhook_event(
						'product_viewed',
						array(
							'email'      => $em,
							'product_id' => $fmt['id'],
							'title'      => $fmt['title'],
							'price'      => $fmt['price'],
							'old_price'  => $fmt['old_price'],
							'image'      => $fmt['image'],
							'image_url'  => $fmt['image'],
							'url'        => $fmt['url'],
							'category'   => $fmt['category'],
						),
						false
					);
				}
			}
			wp_send_json_success( array( 'tracked' => true ) );
		}

		wp_send_json_success( array( 'ok' => true ) );
	}
}
