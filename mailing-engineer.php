<?php
/**
 * Plugin Name:       Mailing Engineer
 * Description:       Connect your WooCommerce store to Mailing Engineer for email marketing, cart recovery, transactional order alerts, and Web Push automations.
 * Version:           1.0.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 * Author:            Mailing Engineer
 * Author URI:        https://mailing-engineer.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mailing-engineer
 * Domain Path:       /languages
 *
 * @package MailingEngineer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MAILING_ENGINEER_VERSION', '1.0.0' );
define( 'MAILING_ENGINEER_PLUGIN_FILE', __FILE__ );
define( 'MAILING_ENGINEER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MAILING_ENGINEER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MAILING_ENGINEER_DEFAULT_API_BASE', 'https://mailing-engineer.com' );

/**
 * Declare official compatibility with WooCommerce High-Performance Order Storage (HPOS)
 * and Cart/Checkout Blocks.
 */
function mailing_engineer_declare_wc_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MAILING_ENGINEER_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MAILING_ENGINEER_PLUGIN_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'mailing_engineer_declare_wc_compatibility' );

/**
 * Retrieve the configured Mailing Engineer Pixel Key.
 *
 * @return string
 */
function mailing_engineer_get_pixel_key() {
	$val = (string) get_option( 'mailing_engineer_pixel_key', '' );
	$val = preg_replace( '/[^a-zA-Z0-9_-]/', '', trim( $val ) );
	return is_string( $val ) ? $val : '';
}

/**
 * Retrieve the configured Mailing Engineer Webhook Secret.
 *
 * @return string
 */
function mailing_engineer_get_webhook_secret() {
	$val = (string) get_option( 'mailing_engineer_webhook_secret', '' );
	$val = preg_replace( '/[^a-zA-Z0-9_-]/', '', trim( $val ) );
	return is_string( $val ) ? $val : '';
}

/**
 * Validate and normalize the Mailing Engineer API / tracking base URL.
 * Allows the official mailing-engineer.com origin or a merchant-owned HTTPS nl.* tracking subdomain.
 *
 * @param string $raw_url Raw URL candidate.
 * @return string
 */
function mailing_engineer_sanitize_api_base( $raw_url ) {
	$url = trim( (string) $raw_url );
	if ( '' === $url ) {
		return MAILING_ENGINEER_DEFAULT_API_BASE;
	}
	$validated = wp_http_validate_url( $url );
	if ( ! $validated ) {
		return MAILING_ENGINEER_DEFAULT_API_BASE;
	}
	$parsed = wp_parse_url( $validated );
	if ( empty( $parsed['scheme'] ) || 'https' !== strtolower( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
		return MAILING_ENGINEER_DEFAULT_API_BASE;
	}
	$host = strtolower( (string) $parsed['host'] );
	$is_official = ( 'mailing-engineer.com' === $host || 'portal.mailing-engineer.com' === $host );
	$is_whitelabel = ( 0 === strpos( $host, 'nl.' ) && false !== strpos( substr( $host, 3 ), '.' ) );
	if ( ! $is_official && ! $is_whitelabel ) {
		return MAILING_ENGINEER_DEFAULT_API_BASE;
	}
	return 'https://' . $host;
}

/**
 * Retrieve the active Mailing Engineer API origin.
 *
 * @return string
 */
function mailing_engineer_get_api_base() {
	$raw = (string) get_option( 'mailing_engineer_api_base', MAILING_ENGINEER_DEFAULT_API_BASE );
	return mailing_engineer_sanitize_api_base( $raw );
}

/**
 * Return true only when the site administrator has explicitly configured both credentials.
 * Prevents any outbound external communication prior to explicit admin setup.
 *
 * @return bool
 */
function mailing_engineer_is_connected() {
	return ( '' !== mailing_engineer_get_pixel_key() && '' !== mailing_engineer_get_webhook_secret() );
}

/**
 * Read a boolean plugin setting safely.
 *
 * @param string $option_name Option key.
 * @param bool   $default     Default value.
 * @return bool
 */
function mailing_engineer_get_option_bool( $option_name, $default = false ) {
	$val = get_option( $option_name, $default ? '1' : '0' );
	return ( '1' === (string) $val || true === $val || 'yes' === (string) $val );
}

/**
 * Check whether a database table exists in the current WordPress database.
 *
 * @param string $table_name Full prefixed table name.
 * @return bool
 */
function mailing_engineer_table_exists( $table_name ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking optional plugin/HPOS table existence.
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
	return ( $found === $table_name );
}

/**
 * Send a signed HMAC-SHA256 webhook event to Mailing Engineer.
 * Does nothing when the store has not been explicitly connected by an administrator.
 *
 * @param string $event_type Event identifier.
 * @param array  $payload    Event payload fields.
 * @param bool   $blocking   Whether to wait for the HTTP response.
 * @return array|WP_Error|null
 */
function mailing_engineer_send_webhook_event( $event_type, $payload = array(), $blocking = false ) {
	if ( ! mailing_engineer_is_connected() ) {
		return null;
	}

	$pixel_key      = mailing_engineer_get_pixel_key();
	$webhook_secret = mailing_engineer_get_webhook_secret();
	$api_base       = mailing_engineer_get_api_base();

	$sub_token   = isset( $_COOKIE['me_push_sub_id'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['me_push_sub_id'] ) ) : '';
	$click_token = isset( $_COOKIE['me_clk_token'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['me_clk_token'] ) ) : '';
	$me_sid      = isset( $_COOKIE['me_sid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['me_sid'] ) ) : '';
	if ( '' === $me_sid && class_exists( 'Mailing_Engineer_Frontend' ) ) {
		$me_sid = Mailing_Engineer_Frontend::get_session_id();
	}
	$me_ad_attr  = isset( $_COOKIE['me_ad_attr'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['me_ad_attr'] ) ) : '';

	$body = array_merge(
		array(
			'me_sid'     => $me_sid,
			'me_ad_attr' => $me_ad_attr,
		),
		is_array( $payload ) ? $payload : array(),
		array(
			'pixel_key'   => $pixel_key,
			'event_type'  => sanitize_key( (string) $event_type ),
			'sub_token'   => $sub_token,
			'click_token' => $click_token,
			'source'      => 'woocommerce_wporg_plugin',
		)
	);

	$json_body = wp_json_encode( $body );
	if ( ! is_string( $json_body ) || '' === $json_body ) {
		return null;
	}

	$sig = hash_hmac( 'sha256', $json_body, $webhook_secret );

	return wp_remote_post(
		$api_base . '/api/saas/push/event',
		array(
			'timeout'  => $blocking ? 10 : 4,
			'blocking' => (bool) $blocking,
			'headers'  => array(
				'Content-Type'   => 'application/json',
				'X-ME-Signature' => 'sha256=' . $sig,
			),
			'body'     => $json_body,
		)
	);
}

require_once MAILING_ENGINEER_PLUGIN_DIR . 'includes/class-mailing-engineer-sync.php';
require_once MAILING_ENGINEER_PLUGIN_DIR . 'includes/class-mailing-engineer-events.php';
require_once MAILING_ENGINEER_PLUGIN_DIR . 'includes/class-mailing-engineer-frontend.php';
require_once MAILING_ENGINEER_PLUGIN_DIR . 'includes/class-mailing-engineer-settings.php';

/**
 * Register feed rewrite rules cleanly on plugin activation.
 */
function mailing_engineer_activate() {
	Mailing_Engineer_Sync::register_product_feed();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'mailing_engineer_activate' );

/**
 * Flush feed rewrite rules cleanly on plugin deactivation.
 */
function mailing_engineer_deactivate() {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'mailing_engineer_deactivate' );

/**
 * Bootstrap plugin components cleanly after WordPress initializes plugins.
 */
function mailing_engineer_bootstrap() {
	Mailing_Engineer_Sync::init();
	Mailing_Engineer_Events::init();
	Mailing_Engineer_Frontend::init();
	if ( is_admin() ) {
		Mailing_Engineer_Settings::init();
	}
}
add_action( 'plugins_loaded', 'mailing_engineer_bootstrap' );

/**
 * Add direct Settings link on the WordPress Plugins screen.
 *
 * @param array $links Existing plugin action links.
 * @return array
 */
function mailing_engineer_plugin_action_links( $links ) {
	$settings_url = admin_url( 'options-general.php?page=mailing-engineer' );
	$custom_link  = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'mailing-engineer' ) . '</a>';
	array_unshift( $links, $custom_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'mailing_engineer_plugin_action_links' );
