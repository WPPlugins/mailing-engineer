<?php
/**
 * Clean uninstall handler for Mailing Engineer.
 * Removes all plugin options and transients when the plugin is deleted from WordPress.
 *
 * @package MailingEngineer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$mailing_engineer_options = array(
	'mailing_engineer_pixel_key',
	'mailing_engineer_webhook_secret',
	'mailing_engineer_api_base',
	'mailing_engineer_enable_behavioral_tracking',
	'mailing_engineer_enable_web_push',
	'mailing_engineer_enable_checkout_optin',
	'mailing_engineer_checkout_optin_label',
	'mailing_engineer_enable_third_party_forms',
);

foreach ( $mailing_engineer_options as $mailing_engineer_opt ) {
	delete_option( $mailing_engineer_opt );
	delete_site_option( $mailing_engineer_opt );
}

global $wpdb;
if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
	$mailing_engineer_t_like  = $wpdb->esc_like( '_transient_mailing_engineer_' ) . '%';
	$mailing_engineer_tt_like = $wpdb->esc_like( '_transient_timeout_mailing_engineer_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clean up short-lived rate-limit transients on uninstall.
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$mailing_engineer_t_like,
			$mailing_engineer_tt_like
		)
	);
}
