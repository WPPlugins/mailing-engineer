<?php
/**
 * Mailing Engineer — Store Sync, Data Formatters, Signed REST API & XML Product Feed
 *
 * Uses strictly prepared SQL statements ($wpdb->prepare with %i/%d/%s),
 * safe meta decoding, HMAC-SHA256 signature verification via hash_equals(),
 * and opt-in gating for third-party form/newsletter plugin reads.
 *
 * @package MailingEngineer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mailing_Engineer_Sync {

	/**
	 * Register WordPress REST API routes and native XML product feed.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_action( 'init', array( __CLASS__, 'register_product_feed' ) );
	}

	/**
	 * Register the native WordPress XML product feed (/?feed=mailing-engineer-products).
	 */
	public static function register_product_feed() {
		add_feed( 'mailing-engineer-products', array( __CLASS__, 'render_product_feed' ) );
	}

	/**
	 * Verify an HMAC-SHA256 timestamp signature safely using hash_equals().
	 *
	 * @param int    $ts         Unix timestamp.
	 * @param string $sig        Hex signature.
	 * @param string $extra_body Optional body suffix (for POST coupon creation).
	 * @param int    $max_age    Allowed clock skew in seconds.
	 * @return bool
	 */
	public static function verify_hmac_request( $ts, $sig, $extra_body = null, $max_age = 600 ) {
		if ( ! mailing_engineer_is_connected() ) {
			return false;
		}
		$secret = mailing_engineer_get_webhook_secret();
		if ( '' === $secret || $ts <= 0 || abs( time() - $ts ) > $max_age || '' === $sig ) {
			return false;
		}
		$message  = null === $extra_body ? (string) $ts : ( $ts . '.' . $extra_body );
		$expected = hash_hmac( 'sha256', $message, $secret );
		return hash_equals( $expected, strtolower( trim( $sig ) ) );
	}

	/**
	 * Register official WordPress REST API routes under mailing-engineer/v1.
	 */
	public static function register_rest_routes() {
		register_rest_route(
			'mailing-engineer/v1',
			'/sync',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_handle_sync' ),
				'permission_callback' => array( __CLASS__, 'rest_verify_get_signature' ),
				'args'                => array(
					'ts'     => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'sig'    => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'mode'   => array(
						'default'           => 'meta',
						'sanitize_callback' => 'sanitize_key',
					),
					'phase'  => array(
						'default'           => 'lookup',
						'sanitize_callback' => 'sanitize_key',
					),
					'cursor' => array(
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'limit'  => array(
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			'mailing-engineer/v1',
			'/coupons',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'rest_handle_create_coupon' ),
				'permission_callback' => array( __CLASS__, 'rest_verify_post_signature' ),
				'args'                => array(
					'ts'  => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'sig' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for GET /wp-json/mailing-engineer/v1/sync.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return bool|WP_Error
	 */
	public static function rest_verify_get_signature( $request ) {
		$ts  = absint( $request->get_param( 'ts' ) );
		$sig = sanitize_text_field( (string) $request->get_param( 'sig' ) );
		if ( ! self::verify_hmac_request( $ts, $sig, null, 600 ) ) {
			return new WP_Error( 'mailing_engineer_invalid_signature', __( 'Invalid HMAC signature.', 'mailing-engineer' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Permission callback for POST /wp-json/mailing-engineer/v1/coupons.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return bool|WP_Error
	 */
	public static function rest_verify_post_signature( $request ) {
		$ts       = absint( $request->get_param( 'ts' ) );
		$sig      = sanitize_text_field( (string) $request->get_param( 'sig' ) );
		$raw_body = (string) $request->get_body();
		if ( ! self::verify_hmac_request( $ts, $sig, $raw_body, 300 ) ) {
			return new WP_Error( 'mailing_engineer_invalid_signature', __( 'Invalid HMAC signature.', 'mailing-engineer' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Handle GET /wp-json/mailing-engineer/v1/sync.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function rest_handle_sync( $request ) {
		$mode   = sanitize_key( (string) $request->get_param( 'mode' ) );
		$cursor = absint( $request->get_param( 'cursor' ) );
		$limit  = absint( $request->get_param( 'limit' ) );
		$phase  = sanitize_key( (string) $request->get_param( 'phase' ) );

		$payload = self::dispatch_sync_mode( $mode, $phase, $cursor, $limit );
		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * Handle POST /wp-json/mailing-engineer/v1/coupons.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_handle_create_coupon( $request ) {
		$req = json_decode( (string) $request->get_body(), true );
		$res = self::create_woocommerce_coupon( is_array( $req ) ? $req : array() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return new WP_REST_Response( $res, 200 );
	}

	/**
	 * Render the native WordPress paginated Google Merchant XML product feed
	 * at /?feed=mailing-engineer-products (active strictly after explicit admin setup).
	 */
	public static function render_product_feed() {
		if ( ! mailing_engineer_is_connected() || ! function_exists( 'wc_get_products' ) ) {
			status_header( 404 );
			exit;
		}

		$currency  = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
		$feed_page = max( 1, absint( get_query_var( 'paged', 1 ) ) );

		$products = wc_get_products(
			array(
				'status'       => 'publish',
				'stock_status' => 'instock',
				'limit'        => 500,
				'page'         => $feed_page,
				'orderby'      => 'ID',
				'order'        => 'ASC',
			)
		);

		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'Cache-Control: public, max-age=900' );
		echo '<' . '?xml version="1.0" encoding="UTF-8"?' . '>' . "\n";
		echo '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0"><channel>' . "\n";
		echo '<title>' . esc_xml( get_bloginfo( 'name' ) ) . '</title>' . "\n";
		echo '<link>' . esc_url( home_url( '/' ) ) . '</link>' . "\n";
		foreach ( $products as $p ) {
			$formatted = self::format_wc_product( $p, $currency );
			if ( ! is_array( $formatted ) ) {
				continue;
			}
			$base_pr = ! empty( $formatted['regular_price'] ) ? $formatted['regular_price'] : $formatted['price'];
			echo '<item>' . "\n";
			echo '  <g:id>' . esc_xml( (string) $formatted['id'] ) . '</g:id>' . "\n";
			echo '  <g:title>' . esc_xml( (string) $formatted['title'] ) . '</g:title>' . "\n";
			echo '  <g:price>' . esc_xml( (string) $base_pr ) . '</g:price>' . "\n";
			if ( ! empty( $formatted['sale_price'] ) ) {
				echo '  <g:sale_price>' . esc_xml( (string) $formatted['sale_price'] ) . '</g:sale_price>' . "\n";
			}
			if ( ! empty( $formatted['image'] ) ) {
				echo '  <g:image_link>' . esc_url( (string) $formatted['image'] ) . '</g:image_link>' . "\n";
			}
			echo '  <g:link>' . esc_url( (string) $formatted['url'] ) . '</g:link>' . "\n";
			echo '</item>' . "\n";
		}
		echo '</channel></rss>';
		exit;
	}

	/**
	 * Dispatch sync response by requested mode.
	 *
	 * @param string $mode   Sync mode (meta, products, customers, orders).
	 * @param string $phase  Customer sync phase.
	 * @param int    $cursor Pagination cursor.
	 * @param int    $limit  Page size.
	 * @return array
	 */
	private static function dispatch_sync_mode( $mode, $phase, $cursor, $limit ) {
		try {
			if ( 'products' === $mode ) {
				return self::stream_products_page( $cursor, $limit > 0 ? $limit : 500 );
			}
			if ( 'customers' === $mode ) {
				return self::stream_customers_page( '' !== $phase ? $phase : 'lookup', $cursor, $limit > 0 ? $limit : 1000 );
			}
			if ( 'orders' === $mode ) {
				return self::stream_orders_page( $cursor, $limit > 0 ? $limit : 500 );
			}
			return self::collect_store_snapshot();
		} catch ( \Throwable $e ) {
			return array(
				'success' => false,
				'message' => 'Internal sync error: ' . sanitize_text_field( $e->getMessage() ),
			);
		}
	}

	/**
	 * Create or update a WooCommerce coupon from a signed automation request.
	 *
	 * @param array $req Decoded JSON payload.
	 * @return array|WP_Error
	 */
	private static function create_woocommerce_coupon( $req ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return new WP_Error( 'mailing_engineer_no_wc', __( 'WooCommerce is not active.', 'mailing-engineer' ), array( 'status' => 400 ) );
		}
		$raw_code = isset( $req['code'] ) ? (string) $req['code'] : '';
		$code     = strtoupper( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $raw_code ) );
		$amount   = isset( $req['amount'] ) ? (float) $req['amount'] : 0.0;
		$dtype    = ( isset( $req['discount_type'] ) && 'fixed_cart' === $req['discount_type'] ) ? 'fixed_cart' : 'percent';

		if ( '' === $code || $amount <= 0 ) {
			return new WP_Error( 'mailing_engineer_invalid_coupon', __( 'Invalid coupon payload.', 'mailing-engineer' ), array( 'status' => 400 ) );
		}

		$wc_cp = new WC_Coupon( $code );
		$wc_cp->set_code( $code );
		$wc_cp->set_discount_type( $dtype );
		$wc_cp->set_amount( $amount );

		if ( ! empty( $req['minimum_amount'] ) ) {
			$wc_cp->set_minimum_amount( (float) $req['minimum_amount'] );
		}
		if ( ! empty( $req['expires_at'] ) ) {
			$exp_ts = strtotime( (string) $req['expires_at'] );
			if ( $exp_ts > 0 ) {
				$wc_cp->set_date_expires( $exp_ts );
			}
		}
		if ( ! empty( $req['usage_limit'] ) && absint( $req['usage_limit'] ) > 0 ) {
			$wc_cp->set_usage_limit( absint( $req['usage_limit'] ) );
		}
		if ( ! empty( $req['usage_limit_per_user'] ) && absint( $req['usage_limit_per_user'] ) > 0 ) {
			$wc_cp->set_usage_limit_per_user( absint( $req['usage_limit_per_user'] ) );
		}
		if ( ! empty( $req['product_ids'] ) && is_array( $req['product_ids'] ) ) {
			$wc_cp->set_product_ids( array_map( 'absint', $req['product_ids'] ) );
		}

		$cp_id = $wc_cp->save();
		return array(
			'success' => true,
			'id'      => $cp_id,
			'code'    => $code,
		);
	}

	/**
	 * Extract basic store brand identity (logo, banner, WooCommerce accent color, address).
	 *
	 * @return array
	 */
	public static function extract_brand_identity() {
		$logo_url       = '';
		$custom_logo_id = get_theme_mod( 'custom_logo' );
		if ( $custom_logo_id ) {
			$u = wp_get_attachment_image_url( absint( $custom_logo_id ), 'full' );
			if ( ! empty( $u ) ) {
				$logo_url = (string) $u;
			}
		}
		if ( '' === $logo_url ) {
			$wc_hdr = get_option( 'woocommerce_email_header_image' );
			if ( ! empty( $wc_hdr ) && is_string( $wc_hdr ) ) {
				$logo_url = trim( $wc_hdr );
			}
		}
		if ( '' === $logo_url && function_exists( 'get_site_icon_url' ) ) {
			$ico = get_site_icon_url( 512 );
			if ( ! empty( $ico ) ) {
				$logo_url = (string) $ico;
			}
		}

		$banner_url = '';
		if ( function_exists( 'get_header_image' ) ) {
			$hdr_img = get_header_image();
			if ( ! empty( $hdr_img ) && is_string( $hdr_img ) ) {
				$banner_url = trim( $hdr_img );
			}
		}
		if ( '' === $banner_url ) {
			$front_id = absint( get_option( 'page_on_front' ) );
			if ( $front_id > 0 ) {
				$thumb = get_the_post_thumbnail_url( $front_id, 'full' );
				if ( ! empty( $thumb ) ) {
					$banner_url = (string) $thumb;
				}
			}
		}

		$brand_color = '';
		$wc_base     = get_option( 'woocommerce_email_base_color' );
		if ( ! empty( $wc_base ) && is_string( $wc_base ) && preg_match( '/^#[0-9a-fA-F]{6}$/', trim( $wc_base ) ) ) {
			$brand_color = strtoupper( trim( $wc_base ) );
		}

		$store_phone = (string) get_option( 'woocommerce_store_phone', '' );
		$store_addr  = trim( (string) get_option( 'woocommerce_store_address', '' ) . ' ' . (string) get_option( 'woocommerce_store_city', '' ) );

		return array(
			'store_name'  => get_bloginfo( 'name' ),
			'logo_url'    => $logo_url,
			'banner_url'  => $banner_url,
			'brand_color' => $brand_color,
			'phone'       => $store_phone,
			'address'     => $store_addr,
			'city'        => (string) get_option( 'woocommerce_store_city', '' ),
		);
	}

	/**
	 * Format a single active, in-stock WC_Product (including variable product pricing).
	 *
	 * @param WC_Product $p        Product object.
	 * @param string     $currency ISO currency code.
	 * @return array|null
	 */
	public static function format_wc_product( $p, $currency ) {
		if ( ! is_object( $p ) ) {
			return null;
		}
		if ( method_exists( $p, 'get_status' ) ) {
			$p_status = strtolower( trim( (string) $p->get_status() ) );
			if ( '' !== $p_status && 'publish' !== $p_status ) {
				return null;
			}
		}
		$in_stock     = method_exists( $p, 'is_in_stock' ) ? (bool) $p->is_in_stock() : true;
		$stock_status = method_exists( $p, 'get_stock_status' ) ? strtolower( trim( (string) $p->get_stock_status() ) ) : 'instock';
		if ( ! $in_stock || 'outofstock' === $stock_status ) {
			return null;
		}

		$pid          = $p->get_id();
		$title        = $p->get_name();
		$reg_price    = $p->get_regular_price();
		$sale_price   = $p->get_sale_price();
		$active_price = $p->get_price();

		if ( method_exists( $p, 'is_type' ) && $p->is_type( 'variable' ) ) {
			if ( ( '' === (string) $reg_price || (float) $reg_price <= 0 ) && method_exists( $p, 'get_variation_regular_price' ) ) {
				$reg_price = $p->get_variation_regular_price( 'min', true );
			}
			if ( ( '' === (string) $sale_price || (float) $sale_price <= 0 ) && method_exists( $p, 'get_variation_sale_price' ) ) {
				$var_sale = $p->get_variation_sale_price( 'min', true );
				if ( ! empty( $var_sale ) && (float) $var_sale > 0 && ( empty( $reg_price ) || (float) $var_sale < (float) $reg_price ) ) {
					$sale_price = $var_sale;
				}
			}
			if ( ( '' === (string) $active_price || (float) $active_price <= 0 ) && method_exists( $p, 'get_variation_price' ) ) {
				$active_price = $p->get_variation_price( 'min', true );
			}
		}

		if ( empty( $title ) || '' === (string) $active_price ) {
			return null;
		}

		$img_id  = $p->get_image_id();
		$img_url = $img_id ? wp_get_attachment_image_url( $img_id, 'large' ) : '';
		if ( empty( $img_url ) && $img_id ) {
			$img_url = wp_get_attachment_url( $img_id );
		}

		$stock_qty = method_exists( $p, 'get_stock_quantity' ) ? $p->get_stock_quantity() : null;
		if ( method_exists( $p, 'managing_stock' ) && $p->managing_stock() && null !== $stock_qty && '' !== $stock_qty && (int) $stock_qty <= 0 ) {
			$backorders_ok = method_exists( $p, 'backorders_allowed' ) ? (bool) $p->backorders_allowed() : false;
			if ( ! $backorders_ok ) {
				return null;
			}
		}

		$cat_name = '';
		$terms    = get_the_terms( $pid, 'product_cat' );
		if ( is_array( $terms ) && ! empty( $terms ) && ! is_wp_error( $terms ) ) {
			$first_term = reset( $terms );
			if ( $first_term && isset( $first_term->name ) ) {
				$cat_name = (string) $first_term->name;
			}
		}

		$link         = get_permalink( $pid );
		$sku          = method_exists( $p, 'get_sku' ) ? (string) $p->get_sku() : '';
		$has_discount = ( ! empty( $reg_price ) && (float) $reg_price > (float) $active_price );

		return array(
			'id'            => (string) $pid,
			'variant_id'    => (string) $pid,
			'sku'           => $sku,
			'category'      => $cat_name,
			'inventory_qty' => ( null !== $stock_qty && '' !== $stock_qty ) ? (int) $stock_qty : null,
			'available'     => $in_stock,
			'title'         => $title,
			'price'         => $active_price . ' ' . $currency,
			'old_price'     => $has_discount ? ( $reg_price . ' ' . $currency ) : '',
			'regular_price' => $reg_price ? ( $reg_price . ' ' . $currency ) : '',
			'sale_price'    => ( $sale_price && (float) $sale_price < (float) $reg_price ) ? ( $sale_price . ' ' . $currency ) : '',
			'image'         => $img_url ? (string) $img_url : '',
			'url'           => $link ? (string) $link : home_url( '/' ),
		);
	}

	/**
	 * Format active WooCommerce cart items with product images and URLs.
	 *
	 * @param string $currency Optional ISO currency code.
	 * @return array
	 */
	public static function get_wc_cart_items_payload( $currency = '' ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return array();
		}
		if ( '' === $currency ) {
			$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
		}
		$out = array();
		foreach ( WC()->cart->get_cart() as $ci ) {
			$prod_id = isset( $ci['product_id'] ) ? absint( $ci['product_id'] ) : 0;
			$var_id  = isset( $ci['variation_id'] ) ? absint( $ci['variation_id'] ) : 0;
			$qty     = isset( $ci['quantity'] ) ? max( 1, absint( $ci['quantity'] ) ) : 1;
			$p_obj   = ( isset( $ci['data'] ) && is_object( $ci['data'] ) ) ? $ci['data'] : ( function_exists( 'wc_get_product' ) ? wc_get_product( $var_id > 0 ? $var_id : $prod_id ) : null );
			if ( ! is_object( $p_obj ) ) {
				continue;
			}
			$eff_id = $prod_id > 0 ? $prod_id : absint( $p_obj->get_id() );
			$img_id = absint( $p_obj->get_image_id() );
			if ( $img_id <= 0 && $prod_id > 0 && $var_id > 0 && function_exists( 'wc_get_product' ) ) {
				$parent_obj = wc_get_product( $prod_id );
				if ( is_object( $parent_obj ) ) {
					$img_id = absint( $parent_obj->get_image_id() );
				}
			}
			$img_url = $img_id > 0 ? wp_get_attachment_image_url( $img_id, 'large' ) : '';
			if ( empty( $img_url ) && $img_id > 0 ) {
				$img_url = wp_get_attachment_url( $img_id );
			}
			$unit_price = $p_obj->get_price();
			$permalink  = get_permalink( $eff_id );
			$out[]      = array(
				'id'         => (string) $eff_id,
				'product_id' => (string) $eff_id,
				'title'      => (string) $p_obj->get_name(),
				'price'      => '' !== (string) $unit_price ? ( $unit_price . ' ' . $currency ) : '',
				'qty'        => $qty,
				'quantity'   => $qty,
				'image'      => $img_url ? (string) $img_url : '',
				'image_url'  => $img_url ? (string) $img_url : '',
				'url'        => $permalink ? (string) $permalink : home_url( '/' ),
			);
		}
		return $out;
	}

	/**
	 * Extract courier tracking AWB, provider, and tracking URL safely.
	 *
	 * @param WC_Order $order Order instance.
	 * @return array{awb:string,curier:string,tracking_url:string}
	 */
	public static function extract_order_awb_info( $order ) {
		$awb          = '';
		$curier       = '';
		$tracking_url = '';
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return array(
				'awb'          => '',
				'curier'       => '',
				'tracking_url' => '',
			);
		}

		// WooCommerce get_meta() automatically deserializes WordPress meta arrays safely.
		$st_items = $order->get_meta( '_wc_shipment_tracking_items' );
		if ( is_string( $st_items ) && '' !== $st_items ) {
			$maybe_json = json_decode( $st_items, true );
			if ( is_array( $maybe_json ) ) {
				$st_items = $maybe_json;
			}
		}
		if ( is_array( $st_items ) && ! empty( $st_items ) ) {
			$last_st = end( $st_items );
			if ( is_array( $last_st ) ) {
				if ( ! empty( $last_st['tracking_number'] ) && is_scalar( $last_st['tracking_number'] ) ) {
					$awb = trim( (string) $last_st['tracking_number'] );
				}
				if ( ! empty( $last_st['custom_tracking_provider'] ) && is_scalar( $last_st['custom_tracking_provider'] ) ) {
					$curier = trim( (string) $last_st['custom_tracking_provider'] );
				} elseif ( ! empty( $last_st['tracking_provider'] ) && is_scalar( $last_st['tracking_provider'] ) ) {
					$curier = trim( (string) $last_st['tracking_provider'] );
				}
				if ( ! empty( $last_st['custom_tracking_link'] ) && is_scalar( $last_st['custom_tracking_link'] ) ) {
					$tracking_url = trim( (string) $last_st['custom_tracking_link'] );
				}
			}
		}

		$awb_keys = array(
			'_tracking_number'   => '',
			'awb'                => '',
			'awb_number'         => '',
			'curier_awb'         => '',
			'_sameday_awb'       => 'Sameday',
			'sameday_awb_number' => 'Sameday',
			'_easybox_awb'       => 'Sameday easybox',
			'_fancourier_awb'    => 'FAN Courier',
			'fan_awb'            => 'FAN Courier',
			'_cargus_awb'        => 'Cargus',
			'_gls_awb'           => 'GLS',
			'_dpd_awb'           => 'DPD',
			'_bookurier_awb'     => 'Bookurier',
			'_innoship_awb'      => 'Innoship',
			'_coleteonline_awb'  => 'ColeteOnline',
			'curiero_awb'        => 'CurieRO',
		);

		if ( '' === $awb ) {
			foreach ( $awb_keys as $mk => $provider_hint ) {
				$val = $order->get_meta( $mk );
				if ( is_array( $val ) && ! empty( $val ) ) {
					$first_v = reset( $val );
					if ( is_scalar( $first_v ) ) {
						$val = $first_v;
					}
				}
				if ( ! empty( $val ) && is_scalar( $val ) ) {
					$cand = trim( (string) $val );
					if ( '' !== $cand ) {
						$awb = $cand;
						if ( '' === $curier && '' !== $provider_hint ) {
							$curier = $provider_hint;
						}
						break;
					}
				}
			}
		}

		if ( '' === $curier ) {
			foreach ( array( 'curier', '_tracking_provider', 'tracking_provider', 'courier_name', '_innoship_courier' ) as $ck ) {
				$cv = $order->get_meta( $ck );
				if ( ! empty( $cv ) && is_scalar( $cv ) ) {
					$curier = trim( (string) $cv );
					break;
				}
			}
		}

		if ( '' === $tracking_url ) {
			foreach ( array( '_tracking_url', 'tracking_url', 'awb_tracking_url', '_innoship_tracking_url', 'custom_tracking_link' ) as $uk ) {
				$uv = $order->get_meta( $uk );
				if ( ! empty( $uv ) && is_scalar( $uv ) && 0 === strpos( (string) $uv, 'http' ) ) {
					$tracking_url = esc_url_raw( trim( (string) $uv ) );
					break;
				}
			}
		}

		return array(
			'awb'          => $awb,
			'curier'       => $curier,
			'tracking_url' => $tracking_url,
		);
	}

	/**
	 * Format WooCommerce order line items with product thumbnails.
	 *
	 * @param WC_Order $order Order instance.
	 * @return array
	 */
	public static function format_order_items( $order ) {
		$items = array();
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return $items;
		}
		$curr = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : 'RON';
		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$pid     = method_exists( $item, 'get_product_id' ) ? absint( $item->get_product_id() ) : 0;
			$qty     = method_exists( $item, 'get_quantity' ) ? max( 1, absint( $item->get_quantity() ) ) : 1;
			$img_url = '';
			if ( $pid > 0 ) {
				$thumb_id = absint( get_post_thumbnail_id( $pid ) );
				if ( $thumb_id > 0 ) {
					$u = wp_get_attachment_image_url( $thumb_id, 'medium' );
					if ( ! empty( $u ) ) {
						$img_url = (string) $u;
					}
				}
			}
			$line_tot = method_exists( $order, 'get_line_total' ) ? $order->get_line_total( $item, true ) : '';
			$items[]  = array(
				'product_id' => $pid > 0 ? (string) $pid : '',
				'title'      => (string) $item->get_name(),
				'qty'        => $qty,
				'quantity'   => $qty,
				'price'      => '' !== (string) $line_tot ? ( $line_tot . ' ' . $curr ) : '',
				'image'      => $img_url,
				'image_url'  => $img_url,
				'url'        => $pid > 0 ? (string) get_permalink( $pid ) : '',
			);
		}
		return $items;
	}

	/**
	 * Cursor-paginated active products stream.
	 *
	 * @param int $cursor Last product ID.
	 * @param int $limit  Page size.
	 * @return array
	 */
	public static function stream_products_page( $cursor, $limit ) {
		global $wpdb;
		$currency     = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
		$safe_cursor  = max( 0, absint( $cursor ) );
		$safe_limit   = max( 10, min( 500, absint( $limit ) ) );
		$products_out = array();
		$next_cursor  = $safe_cursor;
		$has_more     = false;

		if ( function_exists( 'wc_get_product' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor pagination over published products.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM %i WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
					$wpdb->posts,
					$safe_cursor,
					$safe_limit
				)
			);
			if ( is_array( $ids ) && ! empty( $ids ) ) {
				foreach ( $ids as $raw_id ) {
					$pid = absint( $raw_id );
					if ( $pid > $next_cursor ) {
						$next_cursor = $pid;
					}
					$prod_obj  = wc_get_product( $pid );
					$formatted = self::format_wc_product( $prod_obj, $currency );
					if ( is_array( $formatted ) ) {
						$products_out[] = $formatted;
					}
				}
				if ( count( $ids ) >= $safe_limit ) {
					$has_more = true;
				}
			}
		}

		return array(
			'success'                => true,
			'supports_cursor_stream' => true,
			'plugin_version'         => MAILING_ENGINEER_VERSION,
			'mode'                   => 'products',
			'currency'               => $currency,
			'products'               => $products_out,
			'next_cursor'            => $next_cursor,
			'has_more'               => $has_more,
		);
	}

	/**
	 * Cursor-paginated orders stream (HPOS & Legacy shop_order with line items & coupons).
	 *
	 * @param int $cursor Last order ID.
	 * @param int $limit  Page size.
	 * @return array
	 */
	public static function stream_orders_page( $cursor, $limit ) {
		global $wpdb;
		$default_curr = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
		$safe_cursor  = max( 0, absint( $cursor ) );
		$safe_limit   = max( 20, min( 500, absint( $limit ) ) );
		$orders_out   = array();
		$next_cursor  = $safe_cursor;
		$has_more     = false;

		$hpos_orders_tbl = $wpdb->prefix . 'wc_orders';
		$hpos_addr_tbl   = $wpdb->prefix . 'wc_order_addresses';
		$use_hpos        = false;

		if ( mailing_engineer_table_exists( $hpos_orders_tbl ) ) {
			if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
				$use_hpos = (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking if HPOS table has orders.
				$hpos_cnt = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $hpos_orders_tbl ) );
				$use_hpos = ( $hpos_cnt > 0 );
			}
		}

		$order_map = array();
		$order_ids = array();

		if ( $use_hpos ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- HPOS cursor sync.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, status, currency, total_amount, billing_email, date_created_gmt
					 FROM %i
					 WHERE type = 'shop_order'
					   AND status IN ('wc-completed', 'wc-processing', 'wc-on-hold', 'wc-cancelled', 'wc-refunded', 'completed', 'processing', 'on-hold', 'cancelled', 'refunded')
					   AND id > %d
					 ORDER BY id ASC
					 LIMIT %d",
					$hpos_orders_tbl,
					$safe_cursor,
					$safe_limit
				)
			);
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				foreach ( $rows as $r ) {
					$oid = absint( $r->id );
					if ( $oid > $next_cursor ) {
						$next_cursor = $oid;
					}
					$order_ids[]       = $oid;
					$order_map[ $oid ] = array(
						'id'           => (string) $oid,
						'order_number' => (string) $oid,
						'status'       => preg_replace( '/^wc-/', '', strtolower( (string) $r->status ) ),
						'total'        => (string) $r->total_amount,
						'currency'     => ! empty( $r->currency ) ? (string) $r->currency : $default_curr,
						'email'        => strtolower( trim( (string) $r->billing_email ) ),
						'first_name'   => '',
						'last_name'    => '',
						'phone'        => '',
						'city'         => '',
						'date_created' => ! empty( $r->date_created_gmt ) ? (string) $r->date_created_gmt : null,
						'coupon_codes' => array(),
						'items'        => array(),
					);
				}
				if ( count( $rows ) >= $safe_limit ) {
					$has_more = true;
				}
				if ( ! empty( $order_ids ) && mailing_engineer_table_exists( $hpos_addr_tbl ) ) {
					$ph    = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
					$args  = array_merge( array( $hpos_addr_tbl ), $order_ids );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
					$arows = $wpdb->get_results( $wpdb->prepare( "SELECT order_id, email, first_name, last_name, phone, city FROM %i WHERE address_type = 'billing' AND order_id IN ($ph)", ...$args ) );
					if ( is_array( $arows ) ) {
						foreach ( $arows as $ar ) {
							$oid = absint( $ar->order_id );
							if ( ! isset( $order_map[ $oid ] ) ) {
								continue;
							}
							if ( '' === $order_map[ $oid ]['email'] && ! empty( $ar->email ) ) {
								$order_map[ $oid ]['email'] = strtolower( trim( (string) $ar->email ) );
							}
							$order_map[ $oid ]['first_name'] = (string) $ar->first_name;
							$order_map[ $oid ]['last_name']  = (string) $ar->last_name;
							$order_map[ $oid ]['phone']      = (string) $ar->phone;
							$order_map[ $oid ]['city']       = (string) $ar->city;
						}
					}
				}
			}
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Legacy order cursor sync.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_status, post_date_gmt
					 FROM %i
					 WHERE post_type = 'shop_order'
					   AND post_status IN ('wc-completed', 'wc-processing', 'wc-on-hold', 'wc-cancelled', 'wc-refunded')
					   AND ID > %d
					 ORDER BY ID ASC
					 LIMIT %d",
					$wpdb->posts,
					$safe_cursor,
					$safe_limit
				)
			);
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				foreach ( $rows as $r ) {
					$oid = absint( $r->ID );
					if ( $oid > $next_cursor ) {
						$next_cursor = $oid;
					}
					$order_ids[]       = $oid;
					$order_map[ $oid ] = array(
						'id'           => (string) $oid,
						'order_number' => (string) $oid,
						'status'       => preg_replace( '/^wc-/', '', strtolower( (string) $r->post_status ) ),
						'total'        => '0',
						'currency'     => $default_curr,
						'email'        => '',
						'first_name'   => '',
						'last_name'    => '',
						'phone'        => '',
						'city'         => '',
						'date_created' => ! empty( $r->post_date_gmt ) ? (string) $r->post_date_gmt : null,
						'coupon_codes' => array(),
						'items'        => array(),
					);
				}
				if ( count( $rows ) >= $safe_limit ) {
					$has_more = true;
				}
				if ( ! empty( $order_ids ) ) {
					$ph    = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
					$args  = array_merge( array( $wpdb->postmeta ), $order_ids );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
					$mrows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN ($ph) AND meta_key IN ('_order_total', '_order_currency', '_billing_email', '_billing_first_name', '_billing_last_name', '_billing_phone', '_billing_city', '_order_number')", ...$args ) );
					if ( is_array( $mrows ) ) {
						foreach ( $mrows as $mr ) {
							$oid = absint( $mr->post_id );
							if ( ! isset( $order_map[ $oid ] ) ) {
								continue;
							}
							$mk = (string) $mr->meta_key;
							$mv = (string) $mr->meta_value;
							if ( '_order_total' === $mk ) {
								$order_map[ $oid ]['total'] = $mv;
							} elseif ( '_order_currency' === $mk && '' !== $mv ) {
								$order_map[ $oid ]['currency'] = $mv;
							} elseif ( '_billing_email' === $mk ) {
								$order_map[ $oid ]['email'] = strtolower( trim( $mv ) );
							} elseif ( '_billing_first_name' === $mk ) {
								$order_map[ $oid ]['first_name'] = $mv;
							} elseif ( '_billing_last_name' === $mk ) {
								$order_map[ $oid ]['last_name'] = $mv;
							} elseif ( '_billing_phone' === $mk ) {
								$order_map[ $oid ]['phone'] = $mv;
							} elseif ( '_billing_city' === $mk ) {
								$order_map[ $oid ]['city'] = $mv;
							} elseif ( '_order_number' === $mk && '' !== $mv ) {
								$order_map[ $oid ]['order_number'] = $mv;
							}
						}
					}
				}
			}
		}

		// Bulk load line items and coupon codes via prepared queries.
		$oi_tbl  = $wpdb->prefix . 'woocommerce_order_items';
		$oim_tbl = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( ! empty( $order_ids ) && mailing_engineer_table_exists( $oi_tbl ) && mailing_engineer_table_exists( $oim_tbl ) ) {
			$ph      = implode( ', ', array_fill( 0, count( $order_ids ), '%d' ) );
			$args    = array_merge( array( $oi_tbl ), $order_ids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
			$oi_rows = $wpdb->get_results( $wpdb->prepare( "SELECT order_item_id, order_id, order_item_name, order_item_type FROM %i WHERE order_id IN ($ph) AND order_item_type IN ('line_item', 'coupon')", ...$args ) );

			$line_items_by_id = array();
			if ( is_array( $oi_rows ) ) {
				foreach ( $oi_rows as $oi ) {
					$oid = absint( $oi->order_id );
					if ( ! isset( $order_map[ $oid ] ) ) {
						continue;
					}
					if ( 'coupon' === (string) $oi->order_item_type ) {
						$cc = strtoupper( trim( (string) $oi->order_item_name ) );
						if ( '' !== $cc ) {
							$order_map[ $oid ]['coupon_codes'][] = $cc;
						}
					} else {
						$iid                      = absint( $oi->order_item_id );
						$line_items_by_id[ $iid ] = array(
							'order_id'   => $oid,
							'product_id' => 0,
							'title'      => (string) $oi->order_item_name,
							'qty'        => 1,
							'price'      => '0',
						);
					}
				}
			}

			if ( ! empty( $line_items_by_id ) ) {
				$iids    = array_map( 'absint', array_keys( $line_items_by_id ) );
				$iph     = implode( ', ', array_fill( 0, count( $iids ), '%d' ) );
				$im_args = array_merge( array( $oim_tbl ), $iids );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
				$im_rows = $wpdb->get_results( $wpdb->prepare( "SELECT order_item_id, meta_key, meta_value FROM %i WHERE order_item_id IN ($iph) AND meta_key IN ('_product_id', '_qty', '_line_total')", ...$im_args ) );

				$prod_ids_set = array();
				if ( is_array( $im_rows ) ) {
					foreach ( $im_rows as $im ) {
						$iid = absint( $im->order_item_id );
						if ( ! isset( $line_items_by_id[ $iid ] ) ) {
							continue;
						}
						$mk = (string) $im->meta_key;
						$mv = (string) $im->meta_value;
						if ( '_product_id' === $mk ) {
							$pid                                    = absint( $mv );
							$line_items_by_id[ $iid ]['product_id'] = $pid;
							if ( $pid > 0 ) {
								$prod_ids_set[ $pid ] = true;
							}
						} elseif ( '_qty' === $mk ) {
							$line_items_by_id[ $iid ]['qty'] = max( 1, absint( $mv ) );
						} elseif ( '_line_total' === $mk ) {
							$line_items_by_id[ $iid ]['price'] = $mv;
						}
					}
				}

				$img_by_pid = array();
				if ( ! empty( $prod_ids_set ) ) {
					$pids    = array_map( 'absint', array_keys( $prod_ids_set ) );
					$pph     = implode( ', ', array_fill( 0, count( $pids ), '%d' ) );
					$th_args = array_merge( array( $wpdb->postmeta ), $pids );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
					$th_rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM %i WHERE post_id IN ($pph) AND meta_key = '_thumbnail_id' AND meta_value != ''", ...$th_args ) );
					if ( is_array( $th_rows ) ) {
						foreach ( $th_rows as $tr ) {
							$th_id = absint( $tr->meta_value );
							if ( $th_id > 0 ) {
								$u = wp_get_attachment_image_url( $th_id, 'medium' );
								if ( ! empty( $u ) ) {
									$img_by_pid[ absint( $tr->post_id ) ] = (string) $u;
								}
							}
						}
					}
				}

				foreach ( $line_items_by_id as $li ) {
					$oid                         = $li['order_id'];
					$pid                         = $li['product_id'];
					$order_map[ $oid ]['items'][] = array(
						'product_id' => $pid > 0 ? (string) $pid : '',
						'title'      => $li['title'],
						'qty'        => $li['qty'],
						'price'      => $li['price'],
						'image'      => ( $pid > 0 && isset( $img_by_pid[ $pid ] ) ) ? $img_by_pid[ $pid ] : '',
					);
				}
			}
		}

		foreach ( $order_map as $o_entry ) {
			if ( (float) $o_entry['total'] > 0 ) {
				$orders_out[] = $o_entry;
			}
		}

		return array(
			'success'                => true,
			'supports_cursor_stream' => true,
			'plugin_version'         => MAILING_ENGINEER_VERSION,
			'mode'                   => 'orders',
			'currency'               => $default_curr,
			'orders'                 => $orders_out,
			'next_cursor'            => $next_cursor,
			'has_more'               => $has_more,
		);
	}

	/**
	 * Cursor-paginated customers & opt-in subscribers stream.
	 * Third-party form/newsletter tables are read ONLY when explicitly enabled in Settings.
	 *
	 * @param string $phase  Sync phase.
	 * @param int    $cursor Pagination cursor.
	 * @param int    $limit  Page size.
	 * @return array
	 */
	public static function stream_customers_page( $phase, $cursor, $limit ) {
		global $wpdb;
		$safe_cursor   = max( 0, absint( $cursor ) );
		$safe_limit    = max( 50, min( 2000, absint( $limit ) ) );
		$customers_out = array();
		$next_cursor   = $safe_cursor;
		$has_more      = false;

		if ( 'lookup' === $phase ) {
			$tbl = $wpdb->prefix . 'wc_customer_lookup';
			if ( mailing_engineer_table_exists( $tbl ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking WooCommerce customer lookup columns.
				$cols_raw  = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $tbl ) );
				$col_map   = is_array( $cols_raw ) ? array_flip( $cols_raw ) : array();
				$has_ord   = isset( $col_map['orders_count'] ) ? 'orders_count' : ( isset( $col_map['order_count'] ) ? 'order_count' : '' );
				$has_spend = isset( $col_map['total_spend'] ) ? 'total_spend' : ( isset( $col_map['total_spent'] ) ? 'total_spent' : '' );

				if ( '' !== $has_ord && '' !== $has_spend ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated WC customer lookup sync.
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT customer_id, user_id, email, first_name, last_name, city, %i AS mailing_engineer_orders_cnt, %i AS mailing_engineer_total_spend FROM %i WHERE customer_id > %d AND email != '' ORDER BY customer_id ASC LIMIT %d",
							$has_ord,
							$has_spend,
							$tbl,
							$safe_cursor,
							$safe_limit
						)
					);
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated WC customer lookup sync.
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT customer_id, user_id, email, first_name, last_name, city FROM %i WHERE customer_id > %d AND email != '' ORDER BY customer_id ASC LIMIT %d",
							$tbl,
							$safe_cursor,
							$safe_limit
						)
					);
				}

				if ( is_array( $rows ) && ! empty( $rows ) ) {
					$user_ids = array();
					foreach ( $rows as $r ) {
						$uid = absint( $r->user_id );
						if ( $uid > 0 ) {
							$user_ids[] = $uid;
						}
					}
					$phones_by_uid = array();
					if ( ! empty( $user_ids ) ) {
						$uniq_uids = array_values( array_unique( $user_ids ) );
						$uph       = implode( ', ', array_fill( 0, count( $uniq_uids ), '%d' ) );
						$uargs     = array_merge( array( $wpdb->usermeta ), $uniq_uids );
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
						$pm_rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM %i WHERE meta_key = 'billing_phone' AND user_id IN ($uph) AND meta_value != ''", ...$uargs ) );
						if ( is_array( $pm_rows ) ) {
							foreach ( $pm_rows as $pm ) {
								$phones_by_uid[ absint( $pm->user_id ) ] = (string) $pm->meta_value;
							}
						}
					}

					foreach ( $rows as $r ) {
						$cid = absint( $r->customer_id );
						if ( $cid > $next_cursor ) {
							$next_cursor = $cid;
						}
						$em = strtolower( trim( (string) $r->email ) );
						if ( '' === $em ) {
							continue;
						}
						$uid             = absint( $r->user_id );
						$customers_out[] = array(
							'email'        => $em,
							'first_name'   => (string) $r->first_name,
							'last_name'    => (string) $r->last_name,
							'phone'        => isset( $phones_by_uid[ $uid ] ) ? $phones_by_uid[ $uid ] : '',
							'city'         => (string) $r->city,
							'orders_count' => isset( $r->mailing_engineer_orders_cnt ) ? max( 0, (int) $r->mailing_engineer_orders_cnt ) : 0,
							'total_spent'  => isset( $r->mailing_engineer_total_spend ) ? max( 0.0, round( (float) $r->mailing_engineer_total_spend, 2 ) ) : 0.0,
						);
					}
					if ( count( $rows ) >= $safe_limit ) {
						$has_more = true;
					}
				}
			}
		} elseif ( 'orders_hpos' === $phase ) {
			$tbl      = $wpdb->prefix . 'wc_order_addresses';
			$tbl_ord  = $wpdb->prefix . 'wc_orders';
			$tbl_meta = $wpdb->prefix . 'wc_orders_meta';
			if ( mailing_engineer_table_exists( $tbl ) && mailing_engineer_table_exists( $tbl_ord ) ) {
				if ( mailing_engineer_table_exists( $tbl_meta ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Valid HPOS buyer cursor sync.
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT a.id, a.email, a.first_name, a.last_name, a.phone, a.city, o.total_amount, m_op.meta_value AS optin
							 FROM %i a
							 INNER JOIN %i o ON o.id = a.order_id
							 LEFT JOIN %i m_op ON m_op.order_id = o.id AND m_op.meta_key IN ('_mailing_engineer_marketing_optin', '_me_marketing_optin')
							 WHERE a.address_type = 'billing'
							   AND (o.type = 'shop_order' OR o.type = '' OR o.type IS NULL)
							   AND o.status IN ('wc-completed', 'wc-processing', 'wc-on-hold', 'completed', 'processing', 'on-hold')
							   AND a.id > %d
							   AND a.email != ''
							 ORDER BY a.id ASC
							 LIMIT %d",
							$tbl,
							$tbl_ord,
							$tbl_meta,
							$safe_cursor,
							$safe_limit
						)
					);
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Valid HPOS buyer cursor sync.
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT a.id, a.email, a.first_name, a.last_name, a.phone, a.city, o.total_amount, '' AS optin
							 FROM %i a
							 INNER JOIN %i o ON o.id = a.order_id
							 WHERE a.address_type = 'billing'
							   AND (o.type = 'shop_order' OR o.type = '' OR o.type IS NULL)
							   AND o.status IN ('wc-completed', 'wc-processing', 'wc-on-hold', 'completed', 'processing', 'on-hold')
							   AND a.id > %d
							   AND a.email != ''
							 ORDER BY a.id ASC
							 LIMIT %d",
							$tbl,
							$tbl_ord,
							$safe_cursor,
							$safe_limit
						)
					);
				}
				if ( is_array( $rows ) && ! empty( $rows ) ) {
					foreach ( $rows as $r ) {
						$rid = absint( $r->id );
						if ( $rid > $next_cursor ) {
							$next_cursor = $rid;
						}
						$em = strtolower( trim( (string) $r->email ) );
						if ( '' === $em ) {
							continue;
						}
						$opt             = isset( $r->optin ) ? (string) $r->optin : '';
						$customers_out[] = array(
							'email'           => $em,
							'first_name'      => (string) $r->first_name,
							'last_name'       => (string) $r->last_name,
							'phone'           => (string) $r->phone,
							'city'            => (string) $r->city,
							'orders_count'    => 1,
							'total_spent'     => isset( $r->total_amount ) ? round( (float) $r->total_amount, 2 ) : 0.0,
							'is_unsubscribed' => false,
							'marketing_optin' => ( 'yes' === $opt || '1' === $opt ) ? 'yes' : 'no',
						);
					}
					if ( count( $rows ) >= $safe_limit ) {
						$has_more = true;
					}
				}
			}
		} elseif ( 'orders_legacy' === $phase ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Valid legacy shop_order buyer cursor sync.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID AS oid,
					        pm_em.meta_value AS email,
					        pm_fn.meta_value AS first_name,
					        pm_ln.meta_value AS last_name,
					        pm_ph.meta_value AS phone,
					        pm_ct.meta_value AS city,
					        pm_op.meta_value AS optin
					 FROM %i p
					 INNER JOIN %i pm_em ON pm_em.post_id = p.ID AND pm_em.meta_key = '_billing_email'
					 LEFT JOIN %i pm_fn ON pm_fn.post_id = p.ID AND pm_fn.meta_key = '_billing_first_name'
					 LEFT JOIN %i pm_ln ON pm_ln.post_id = p.ID AND pm_ln.meta_key = '_billing_last_name'
					 LEFT JOIN %i pm_ph ON pm_ph.post_id = p.ID AND pm_ph.meta_key = '_billing_phone'
					 LEFT JOIN %i pm_ct ON pm_ct.post_id = p.ID AND pm_ct.meta_key = '_billing_city'
					 LEFT JOIN %i pm_op ON pm_op.post_id = p.ID AND pm_op.meta_key IN ('_mailing_engineer_marketing_optin', '_me_marketing_optin')
					 WHERE p.post_type = 'shop_order'
					   AND p.post_status IN ('wc-completed', 'wc-processing', 'wc-on-hold')
					   AND p.ID > %d
					   AND pm_em.meta_value != ''
					 ORDER BY p.ID ASC
					 LIMIT %d",
					$wpdb->posts,
					$wpdb->postmeta,
					$wpdb->postmeta,
					$wpdb->postmeta,
					$wpdb->postmeta,
					$wpdb->postmeta,
					$wpdb->postmeta,
					$safe_cursor,
					$safe_limit
				)
			);
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				foreach ( $rows as $r ) {
					$oid = absint( $r->oid );
					if ( $oid > $next_cursor ) {
						$next_cursor = $oid;
					}
					$em = strtolower( trim( (string) $r->email ) );
					if ( '' === $em ) {
						continue;
					}
					$opt             = (string) $r->optin;
					$customers_out[] = array(
						'email'           => $em,
						'first_name'      => (string) $r->first_name,
						'last_name'       => (string) $r->last_name,
						'phone'           => (string) $r->phone,
						'city'            => (string) $r->city,
						'orders_count'    => 1,
						'is_unsubscribed' => false,
						'marketing_optin' => ( 'yes' === $opt || '1' === $opt ) ? 'yes' : 'no',
					);
				}
				if ( count( $rows ) >= $safe_limit ) {
					$has_more = true;
				}
			}
		} elseif ( 'users' === $phase ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated WP users cursor sync.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, user_email, display_name FROM %i WHERE ID > %d AND user_email != '' ORDER BY ID ASC LIMIT %d",
					$wpdb->users,
					$safe_cursor,
					$safe_limit
				)
			);
			if ( is_array( $rows ) && ! empty( $rows ) ) {
				$uids = array();
				foreach ( $rows as $u ) {
					$uids[] = absint( $u->ID );
				}
				$meta_map = array();
				if ( ! empty( $uids ) ) {
					$uph   = implode( ', ', array_fill( 0, count( $uids ), '%d' ) );
					$uargs = array_merge( array( $wpdb->usermeta ), $uids );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
					$mrows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM %i WHERE user_id IN ($uph) AND meta_key IN ('first_name', 'last_name', 'billing_phone', 'billing_city', '_mailing_engineer_marketing_optin', '_me_marketing_optin')", ...$uargs ) );
					if ( is_array( $mrows ) ) {
						foreach ( $mrows as $mr ) {
							$ui = absint( $mr->user_id );
							if ( ! isset( $meta_map[ $ui ] ) ) {
								$meta_map[ $ui ] = array();
							}
							$meta_map[ $ui ][ (string) $mr->meta_key ] = (string) $mr->meta_value;
						}
					}
				}
				foreach ( $rows as $u ) {
					$uid = absint( $u->ID );
					if ( $uid > $next_cursor ) {
						$next_cursor = $uid;
					}
					$em = strtolower( trim( (string) $u->user_email ) );
					if ( '' === $em ) {
						continue;
					}
					$mm    = isset( $meta_map[ $uid ] ) ? $meta_map[ $uid ] : array();
					$u_opt = isset( $mm['_mailing_engineer_marketing_optin'] ) ? $mm['_mailing_engineer_marketing_optin'] : ( isset( $mm['_me_marketing_optin'] ) ? $mm['_me_marketing_optin'] : '' );
					$customers_out[] = array(
						'email'           => $em,
						'first_name'      => ! empty( $mm['first_name'] ) ? $mm['first_name'] : (string) $u->display_name,
						'last_name'       => isset( $mm['last_name'] ) ? $mm['last_name'] : '',
						'phone'           => isset( $mm['billing_phone'] ) ? $mm['billing_phone'] : '',
						'city'            => isset( $mm['billing_city'] ) ? $mm['billing_city'] : '',
						'orders_count'    => 0,
						'marketing_optin' => ( 'yes' === $u_opt || '1' === $u_opt ) ? 'yes' : null,
					);
				}
				if ( count( $rows ) >= $safe_limit ) {
					$has_more = true;
				}
			}
		} elseif ( 'popups_elementor' === $phase && mailing_engineer_get_option_bool( 'mailing_engineer_enable_third_party_forms', false ) ) {
			$sub_tbl = $wpdb->prefix . 'e_submissions';
			$val_tbl = $wpdb->prefix . 'e_submissions_values';
			if ( mailing_engineer_table_exists( $sub_tbl ) && mailing_engineer_table_exists( $val_tbl ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in Elementor submissions sync.
				$srows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $sub_tbl, $safe_cursor, $safe_limit ) );
				if ( is_array( $srows ) && ! empty( $srows ) ) {
					$sids = array();
					foreach ( $srows as $sr ) {
						$sid = absint( $sr->id );
						if ( $sid > $next_cursor ) {
							$next_cursor = $sid;
						}
						$sids[] = $sid;
					}
					if ( ! empty( $sids ) ) {
						$sph   = implode( ', ', array_fill( 0, count( $sids ), '%d' ) );
						$sargs = array_merge( array( $val_tbl ), $sids );
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
						$vrows   = $wpdb->get_results( $wpdb->prepare( "SELECT submission_id, `key`, `value` FROM %i WHERE submission_id IN ($sph)", ...$sargs ) );
						$grouped = array();
						if ( is_array( $vrows ) ) {
							foreach ( $vrows as $vr ) {
								$sid = absint( $vr->submission_id );
								if ( ! isset( $grouped[ $sid ] ) ) {
									$grouped[ $sid ] = array();
								}
								$grouped[ $sid ][ strtolower( trim( (string) $vr->key ) ) ] = trim( (string) $vr->value );
							}
						}
						foreach ( $grouped as $fields ) {
							$has_pwd = false;
							foreach ( $fields as $fk => $fv ) {
								if ( false !== strpos( $fk, 'pass' ) || false !== strpos( $fk, 'parol' ) ) {
									$has_pwd = true;
									break;
								}
							}
							if ( $has_pwd ) {
								continue;
							}
							$em = '';
							$fn = '';
							$ln = '';
							$ph = '';
							foreach ( $fields as $fk => $fv ) {
								if ( '' === $fv ) {
									continue;
								}
								if ( '' === $em && ( false !== strpos( $fk, 'email' ) || false !== strpos( $fk, 'mail' ) || is_email( $fv ) ) ) {
									if ( is_email( $fv ) ) {
										$em = strtolower( $fv );
									}
								} elseif ( '' === $fn && in_array( $fk, array( 'first_name', 'firstname', 'prenume', 'name', 'nume', 'your-name', 'full_name' ), true ) ) {
									$fn = $fv;
								} elseif ( '' === $ln && in_array( $fk, array( 'last_name', 'lastname', 'surname', 'nume_familie' ), true ) ) {
									$ln = $fv;
								} elseif ( '' === $ph && ( false !== strpos( $fk, 'phone' ) || false !== strpos( $fk, 'tel' ) || false !== strpos( $fk, 'mobil' ) ) ) {
									$ph = $fv;
								}
							}
							if ( '' !== $em ) {
								$customers_out[] = array(
									'email'           => $em,
									'first_name'      => $fn,
									'last_name'       => $ln,
									'phone'           => $ph,
									'orders_count'    => 0,
									'marketing_optin' => 'yes',
								);
							}
						}
					}
					if ( count( $srows ) >= $safe_limit ) {
						$has_more = true;
					}
				}
			}
		} elseif ( 'popups_newsletters' === $phase && mailing_engineer_get_option_bool( 'mailing_engineer_enable_third_party_forms', false ) ) {
			$stride   = 100000000;
			$src_idx  = (int) floor( $safe_cursor / $stride );
			$inner_id = $safe_cursor % $stride;

			while ( $src_idx <= 5 && count( $customers_out ) < $safe_limit ) {
				$rem                 = max( 10, $safe_limit - count( $customers_out ) );
				$fetched_in_src      = 0;
				$last_src_id         = $inner_id;
				$src_might_have_more = false;

				if ( 0 === $src_idx ) {
					$mp_tbl = $wpdb->prefix . 'mailpoet_subscribers';
					if ( mailing_engineer_table_exists( $mp_tbl ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in MailPoet subscribers sync.
						$mprows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, first_name, last_name FROM %i WHERE id > %d AND status != 'unsubscribed' AND deleted_at IS NULL AND email != '' ORDER BY id ASC LIMIT %d", $mp_tbl, $inner_id, $rem ) );
						if ( is_array( $mprows ) && ! empty( $mprows ) ) {
							$fetched_in_src = count( $mprows );
							foreach ( $mprows as $mr ) {
								$last_src_id = max( $last_src_id, absint( $mr->id ) );
								$em          = strtolower( trim( (string) $mr->email ) );
								if ( is_email( $em ) ) {
									$customers_out[] = array(
										'email'           => $em,
										'first_name'      => (string) $mr->first_name,
										'last_name'       => (string) $mr->last_name,
										'orders_count'    => 0,
										'marketing_optin' => 'yes',
									);
								}
							}
							if ( $fetched_in_src >= $rem ) {
								$src_might_have_more = true;
							}
						}
					}
				} elseif ( 1 === $src_idx ) {
					$nl_tbl = $wpdb->prefix . 'newsletter';
					if ( mailing_engineer_table_exists( $nl_tbl ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in Newsletter plugin subscribers sync.
						$nlrows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, name, surname FROM %i WHERE id > %d AND status != 'U' AND email != '' ORDER BY id ASC LIMIT %d", $nl_tbl, $inner_id, $rem ) );
						if ( is_array( $nlrows ) && ! empty( $nlrows ) ) {
							$fetched_in_src = count( $nlrows );
							foreach ( $nlrows as $nr ) {
								$last_src_id = max( $last_src_id, absint( $nr->id ) );
								$em          = strtolower( trim( (string) $nr->email ) );
								if ( is_email( $em ) ) {
									$customers_out[] = array(
										'email'           => $em,
										'first_name'      => (string) $nr->name,
										'last_name'       => (string) $nr->surname,
										'orders_count'    => 0,
										'marketing_optin' => 'yes',
									);
								}
							}
							if ( $fetched_in_src >= $rem ) {
								$src_might_have_more = true;
							}
						}
					}
				} elseif ( 2 === $src_idx ) {
					$fc_tbl = $wpdb->prefix . 'fc_subscribers';
					if ( mailing_engineer_table_exists( $fc_tbl ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in FluentCRM subscribers sync.
						$fcrows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, first_name, last_name, phone FROM %i WHERE id > %d AND status != 'unsubscribed' AND email != '' ORDER BY id ASC LIMIT %d", $fc_tbl, $inner_id, $rem ) );
						if ( is_array( $fcrows ) && ! empty( $fcrows ) ) {
							$fetched_in_src = count( $fcrows );
							foreach ( $fcrows as $fr ) {
								$last_src_id = max( $last_src_id, absint( $fr->id ) );
								$em          = strtolower( trim( (string) $fr->email ) );
								if ( is_email( $em ) ) {
									$customers_out[] = array(
										'email'           => $em,
										'first_name'      => (string) $fr->first_name,
										'last_name'       => (string) $fr->last_name,
										'phone'           => (string) $fr->phone,
										'orders_count'    => 0,
										'marketing_optin' => 'yes',
									);
								}
							}
							if ( $fetched_in_src >= $rem ) {
								$src_might_have_more = true;
							}
						}
					}
				} elseif ( 3 === $src_idx ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in Flamingo/CF7 subscribers sync.
					$flrows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT p.ID AS pid, pm_em.meta_value AS email, pm_nm.meta_value AS from_name
							 FROM %i p
							 INNER JOIN %i pm_em ON pm_em.post_id = p.ID AND pm_em.meta_key = '_from_email'
							 LEFT JOIN %i pm_nm ON pm_nm.post_id = p.ID AND pm_nm.meta_key = '_from_name'
							 WHERE p.post_type = 'flamingo_inbound'
							   AND p.ID > %d
							   AND pm_em.meta_value != ''
							 ORDER BY p.ID ASC
							 LIMIT %d",
							$wpdb->posts,
							$wpdb->postmeta,
							$wpdb->postmeta,
							$inner_id,
							$rem
						)
					);
					if ( is_array( $flrows ) && ! empty( $flrows ) ) {
						$fetched_in_src = count( $flrows );
						foreach ( $flrows as $fl ) {
							$last_src_id = max( $last_src_id, absint( $fl->pid ) );
							$em          = strtolower( trim( (string) $fl->email ) );
							if ( is_email( $em ) ) {
								$customers_out[] = array(
									'email'           => $em,
									'first_name'      => trim( (string) $fl->from_name ),
									'orders_count'    => 0,
									'marketing_optin' => 'yes',
								);
							}
						}
						if ( $fetched_in_src >= $rem ) {
							$src_might_have_more = true;
						}
					}
				} elseif ( 4 === $src_idx ) {
					$wpf_tbl = $wpdb->prefix . 'wpforms_entries';
					if ( mailing_engineer_table_exists( $wpf_tbl ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in WPForms entries sync.
						$wrows = $wpdb->get_results( $wpdb->prepare( 'SELECT entry_id, fields FROM %i WHERE entry_id > %d ORDER BY entry_id ASC LIMIT %d', $wpf_tbl, $inner_id, $rem ) );
						if ( is_array( $wrows ) && ! empty( $wrows ) ) {
							$fetched_in_src = count( $wrows );
							foreach ( $wrows as $wr ) {
								$last_src_id = max( $last_src_id, absint( $wr->entry_id ) );
								$f_arr       = json_decode( (string) $wr->fields, true );
								if ( ! is_array( $f_arr ) ) {
									continue;
								}
								$em      = '';
								$fn      = '';
								$ph      = '';
								$has_pwd = false;
								foreach ( $f_arr as $f_item ) {
									if ( ! is_array( $f_item ) ) {
										continue;
									}
									$ft = isset( $f_item['type'] ) ? strtolower( (string) $f_item['type'] ) : '';
									$fv = isset( $f_item['value'] ) && is_scalar( $f_item['value'] ) ? trim( (string) $f_item['value'] ) : '';
									if ( 'password' === $ft ) {
										$has_pwd = true;
										break;
									}
									if ( '' === $em && ( 'email' === $ft || is_email( $fv ) ) ) {
										if ( is_email( $fv ) ) {
											$em = strtolower( $fv );
										}
									} elseif ( '' === $fn && 'name' === $ft && '' !== $fv ) {
										$fn = $fv;
									} elseif ( '' === $ph && 'phone' === $ft && '' !== $fv ) {
										$ph = $fv;
									}
								}
								if ( ! $has_pwd && '' !== $em ) {
									$customers_out[] = array(
										'email'           => $em,
										'first_name'      => $fn,
										'phone'           => $ph,
										'orders_count'    => 0,
										'marketing_optin' => 'yes',
									);
								}
							}
							if ( $fetched_in_src >= $rem ) {
								$src_might_have_more = true;
							}
						}
					}
				} elseif ( 5 === $src_idx ) {
					$hs_tbl = $wpdb->prefix . 'hustle_entries_meta';
					if ( mailing_engineer_table_exists( $hs_tbl ) ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Opt-in Hustle entries sync.
						$eids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT entry_id FROM %i WHERE entry_id > %d ORDER BY entry_id ASC LIMIT %d', $hs_tbl, $inner_id, $rem ) );
						if ( is_array( $eids ) && ! empty( $eids ) ) {
							$fetched_in_src = count( $eids );
							$clean_eids     = array();
							foreach ( $eids as $eid_raw ) {
								$ei           = absint( $eid_raw );
								$last_src_id  = max( $last_src_id, $ei );
								$clean_eids[] = $ei;
							}
							$eph   = implode( ', ', array_fill( 0, count( $clean_eids ), '%d' ) );
							$eargs = array_merge( array( $hs_tbl ), $clean_eids );
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic integer placeholders safely generated via array_fill().
							$hm_rows = $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, meta_key, meta_value FROM %i WHERE entry_id IN ($eph)", ...$eargs ) );
							$hmap    = array();
							if ( is_array( $hm_rows ) ) {
								foreach ( $hm_rows as $hm ) {
									$ei = absint( $hm->entry_id );
									if ( ! isset( $hmap[ $ei ] ) ) {
										$hmap[ $ei ] = array();
									}
									$hmap[ $ei ][ strtolower( trim( (string) $hm->meta_key ) ) ] = trim( (string) $hm->meta_value );
								}
							}
							foreach ( $hmap as $hfields ) {
								$em = '';
								$fn = '';
								$ph = '';
								foreach ( $hfields as $hk => $hv ) {
									if ( '' === $hv || ! is_scalar( $hv ) ) {
										continue;
									}
									if ( '' === $em && ( false !== strpos( $hk, 'email' ) || is_email( $hv ) ) ) {
										if ( is_email( $hv ) ) {
											$em = strtolower( $hv );
										}
									} elseif ( '' === $fn && ( false !== strpos( $hk, 'name' ) || false !== strpos( $hk, 'nume' ) ) ) {
										$fn = $hv;
									} elseif ( '' === $ph && ( false !== strpos( $hk, 'phone' ) || false !== strpos( $hk, 'tel' ) ) ) {
										$ph = $hv;
									}
								}
								if ( '' !== $em ) {
									$customers_out[] = array(
										'email'           => $em,
										'first_name'      => $fn,
										'phone'           => $ph,
										'orders_count'    => 0,
										'marketing_optin' => 'yes',
									);
								}
							}
							if ( $fetched_in_src >= $rem ) {
								$src_might_have_more = true;
							}
						}
					}
				}

				if ( $src_might_have_more ) {
					$next_cursor = ( $src_idx * $stride ) + max( 1, $last_src_id );
					$has_more    = true;
					break;
				}
				++$src_idx;
				$inner_id    = 0;
				$next_cursor = $src_idx * $stride;
			}
		}

		return array(
			'success'                => true,
			'supports_cursor_stream' => true,
			'plugin_version'         => MAILING_ENGINEER_VERSION,
			'mode'                   => 'customers',
			'phase'                  => $phase,
			'customers'              => $customers_out,
			'next_cursor'            => $next_cursor,
			'has_more'               => $has_more,
		);
	}

	/**
	 * Collect store metadata, brand kit, coupons, and initial product/order snapshot.
	 *
	 * @return array
	 */
	public static function collect_store_snapshot() {
		$currency      = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
		$products_out  = array();
		$coupons_out   = array();
		$customers_out = array();
		$orders_out    = array();

		if ( function_exists( 'wc_get_products' ) ) {
			$products = wc_get_products(
				array(
					'status'       => 'publish',
					'stock_status' => 'instock',
					'limit'        => 80,
					'orderby'      => 'date',
					'order'        => 'DESC',
				)
			);
			foreach ( $products as $p ) {
				$formatted = self::format_wc_product( $p, $currency );
				if ( is_array( $formatted ) ) {
					$products_out[] = $formatted;
				}
			}
		}

		if ( class_exists( 'WC_Coupon' ) ) {
			$coupon_posts = get_posts(
				array(
					'post_type'      => 'shop_coupon',
					'post_status'    => 'publish',
					'posts_per_page' => 200,
					'orderby'        => 'ID',
					'order'          => 'DESC',
				)
			);
			foreach ( $coupon_posts as $cp ) {
				try {
					$wc_coupon = new WC_Coupon( $cp->ID );
					$code      = $wc_coupon->get_code();
					if ( '' === $code ) {
						continue;
					}
					$exp           = $wc_coupon->get_date_expires();
					$coupons_out[] = array(
						'id'             => $cp->ID,
						'code'           => strtoupper( $code ),
						'discount_type'  => $wc_coupon->get_discount_type(),
						'amount'         => $wc_coupon->get_amount(),
						'minimum_amount' => $wc_coupon->get_minimum_amount(),
						'date_expires'   => $exp ? $exp->date( 'c' ) : null,
					);
				} catch ( \Throwable $e ) {
					continue;
				}
			}
		}

		$seen_emails = array();
		if ( function_exists( 'wc_get_orders' ) ) {
			$recent_orders = wc_get_orders(
				array(
					'limit'   => 100,
					'orderby' => 'date',
					'order'   => 'DESC',
					'status'  => array( 'wc-completed', 'wc-processing', 'wc-on-hold' ),
				)
			);
			foreach ( $recent_orders as $ord ) {
				if ( ! is_object( $ord ) || ! method_exists( $ord, 'get_billing_email' ) ) {
					continue;
				}
				$em         = strtolower( trim( (string) $ord->get_billing_email() ) );
				$fn         = trim( (string) $ord->get_billing_first_name() );
				$ln         = trim( (string) $ord->get_billing_last_name() );
				$ph         = method_exists( $ord, 'get_billing_phone' ) ? trim( (string) $ord->get_billing_phone() ) : '';
				$ct         = method_exists( $ord, 'get_billing_city' ) ? trim( (string) $ord->get_billing_city() ) : '';
				$optin_meta = $ord->get_meta( '_mailing_engineer_marketing_optin' );
				if ( '' === (string) $optin_meta ) {
					$optin_meta = $ord->get_meta( '_me_marketing_optin' );
				}
				$has_optin = ( 'yes' === (string) $optin_meta || '1' === (string) $optin_meta );

				if ( '' !== $em && ! isset( $seen_emails[ $em ] ) ) {
					$seen_emails[ $em ] = true;
					$customers_out[]    = array(
						'email'           => $em,
						'first_name'      => $fn,
						'last_name'       => $ln,
						'phone'           => $ph,
						'city'            => $ct,
						'orders_count'    => 1,
						'is_unsubscribed' => false,
						'marketing_optin' => $has_optin ? 'yes' : 'no',
					);
				}

				$date_created = $ord->get_date_created();
				$orders_out[] = array(
					'id'           => (string) $ord->get_order_number(),
					'order_number' => (string) $ord->get_order_number(),
					'status'       => method_exists( $ord, 'get_status' ) ? (string) $ord->get_status() : 'completed',
					'total'        => (string) $ord->get_total(),
					'currency'     => (string) $ord->get_currency(),
					'email'        => $em,
					'first_name'   => $fn,
					'last_name'    => $ln,
					'phone'        => $ph,
					'city'         => $ct,
					'coupon_codes' => method_exists( $ord, 'get_coupon_codes' ) ? $ord->get_coupon_codes() : array(),
					'date_created' => $date_created ? $date_created->date( 'c' ) : null,
					'items'        => self::format_order_items( $ord ),
				);
			}
		}

		return array(
			'success'                => true,
			'supports_cursor_stream' => true,
			'plugin_version'         => MAILING_ENGINEER_VERSION,
			'store_url'              => home_url( '/' ),
			'feed_url'               => home_url( '/?feed=mailing-engineer-products' ),
			'currency'               => $currency,
			'brand'                  => self::extract_brand_identity(),
			'products'               => $products_out,
			'coupons'                => $coupons_out,
			'customers'              => $customers_out,
			'orders'                 => $orders_out,
		);
	}
}
