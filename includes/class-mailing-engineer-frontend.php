<?php
/**
 * Mailing Engineer — Frontend Script Enqueuing, Static Service Worker URL & First-Party Session Cookie
 *
 * Strictly adheres to WordPress.org Guidelines:
 * - Zero scripts, cookies, or network requests prior to explicit admin setup.
 * - Uses wp_enqueue_script() / wp_localize_script() / wp_add_inline_script() exclusively.
 * - Points Web Push directly to the bundled static assets/js/mailing-engineer-sw.js file (zero raw PHP echo).
 * - Zero front-end promotional branding or external attribution links.
 *
 * @package MailingEngineer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mailing_Engineer_Frontend {

	/**
	 * First-party session ID resolved during the current request.
	 *
	 * @var string
	 */
	private static $session_id = '';

	/**
	 * Register frontend hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_set_session_cookie' ), 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_storefront_scripts' ), 20 );
	}

	/**
	 * Return the active first-party session identifier without mutating $_COOKIE.
	 *
	 * @return string
	 */
	public static function get_session_id() {
		if ( '' !== self::$session_id ) {
			return self::$session_id;
		}
		if ( ! empty( $_COOKIE['me_sid'] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_COOKIE['me_sid'] ) );
			$sid = preg_replace( '/[^A-Za-z0-9_-]/', '', $raw );
			return is_string( $sid ) ? $sid : '';
		}
		return '';
	}

	/**
	 * Maintain first-party session identifier cookie (me_sid) for attribution
	 * only when connected and storefront tracking is enabled.
	 */
	public static function maybe_set_session_cookie() {
		if ( is_admin() || headers_sent() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( ! mailing_engineer_is_connected() || ! mailing_engineer_get_option_bool( 'mailing_engineer_enable_behavioral_tracking', false ) ) {
			return;
		}

		$raw_sid = isset( $_COOKIE['me_sid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['me_sid'] ) ) : '';
		$sid     = preg_replace( '/[^A-Za-z0-9_-]/', '', $raw_sid );
		if ( ! is_string( $sid ) || strlen( $sid ) < 12 ) {
			try {
				$sid = 'mesid_' . bin2hex( random_bytes( 12 ) );
			} catch ( \Throwable $e ) {
				$sid = 'mesid_' . wp_generate_password( 24, false, false );
			}
		}

		self::$session_id = $sid;

		setcookie(
			'me_sid',
			$sid,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => ( defined( 'COOKIEPATH' ) && COOKIEPATH ) ? COOKIEPATH : '/',
				'domain'   => ( defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Enqueue the Mailing Engineer SaaS SDK and local storefront behavioral tracker properly.
	 */
	public static function enqueue_storefront_scripts() {
		if ( is_admin() || ! mailing_engineer_is_connected() ) {
			return;
		}

		$enable_tracking = mailing_engineer_get_option_bool( 'mailing_engineer_enable_behavioral_tracking', false );
		$enable_push     = mailing_engineer_get_option_bool( 'mailing_engineer_enable_web_push', false );
		if ( ! $enable_tracking && ! $enable_push ) {
			return;
		}

		$pixel_key = mailing_engineer_get_pixel_key();
		$api_base  = mailing_engineer_get_api_base();

		// 1. Enqueue the documented Mailing Engineer SaaS SDK properly via wp_enqueue_script().
		$sdk_url = add_query_arg(
			array( 'key' => $pixel_key ),
			$api_base . '/sdk/me-pixel.js'
		);
		wp_enqueue_script(
			'mailing-engineer-sdk',
			esc_url_raw( $sdk_url ),
			array(),
			MAILING_ENGINEER_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		if ( $enable_push ) {
			$sw_static_url = add_query_arg(
				array(
					'key' => $pixel_key,
					'api' => $api_base,
				),
				MAILING_ENGINEER_PLUGIN_URL . 'assets/js/mailing-engineer-sw.js'
			);
			wp_add_inline_script(
				'mailing-engineer-sdk',
				'window.ME_SW_URL = ' . wp_json_encode( esc_url_raw( $sw_static_url ) ) . ';',
				'before'
			);
		}

		if ( $enable_tracking && is_user_logged_in() ) {
			$user = wp_get_current_user();
			if ( $user && ! empty( $user->user_email ) ) {
				wp_add_inline_script(
					'mailing-engineer-sdk',
					'window.ME_WP_USER_EMAIL = ' . wp_json_encode( sanitize_email( $user->user_email ) ) . ';',
					'before'
				);
			}
		}

		if ( ! $enable_tracking ) {
			return;
		}

		// 2. Enqueue the local, human-readable storefront tracker JS.
		$prod_payload = null;
		if ( function_exists( 'is_product' ) && is_product() && function_exists( 'wc_get_product' ) ) {
			$qid = absint( get_queried_object_id() );
			if ( $qid > 0 ) {
				$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'RON';
				$p_obj    = wc_get_product( $qid );
				$fmt      = Mailing_Engineer_Sync::format_wc_product( $p_obj, $currency );
				if ( is_array( $fmt ) ) {
					$prod_payload = array(
						'product_id' => $fmt['id'],
						'title'      => $fmt['title'],
						'price'      => $fmt['price'],
						'old_price'  => $fmt['old_price'],
						'image'      => $fmt['image'],
						'url'        => $fmt['url'],
						'category'   => $fmt['category'],
					);
				}
			}
		}

		wp_enqueue_script(
			'mailing-engineer-storefront',
			MAILING_ENGINEER_PLUGIN_URL . 'assets/js/storefront-tracker.js',
			array(),
			MAILING_ENGINEER_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script(
			'mailing-engineer-storefront',
			'mailingEngineerConfig',
			array(
				'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
				'nonce'             => wp_create_nonce( 'mailing_engineer_front_nonce' ),
				'apiBase'           => $api_base,
				'pixelKey'          => $pixel_key,
				'product'           => $prod_payload,
				'isCheckout'        => ( function_exists( 'is_checkout' ) && is_checkout() ),
				'isLoggedIn'        => is_user_logged_in(),
				'enableFormCapture' => mailing_engineer_get_option_bool( 'mailing_engineer_enable_third_party_forms', false ),
			)
		);
	}
}
