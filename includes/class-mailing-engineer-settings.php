<?php
/**
 * Mailing Engineer — WordPress Admin Settings Page
 *
 * Provides explicit merchant connection, credential management,
 * privacy/feature toggles, and manual store synchronization.
 *
 * @package MailingEngineer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mailing_Engineer_Settings {

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
	}

	/**
	 * Verify that the current user is a site administrator who can manage plugin credentials.
	 *
	 * @return bool
	 */
	public static function user_can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Register Settings -> Mailing Engineer page.
	 */
	public static function register_menu() {
		add_options_page(
			__( 'Mailing Engineer', 'mailing-engineer' ),
			__( 'Mailing Engineer', 'mailing-engineer' ),
			'manage_options',
			'mailing-engineer',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue settings stylesheet exclusively on our plugin settings screen.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public static function enqueue_admin_assets( $hook_suffix ) {
		if ( 'settings_page_mailing-engineer' !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style(
			'mailing-engineer-admin-settings',
			MAILING_ENGINEER_PLUGIN_URL . 'assets/css/admin-settings.css',
			array(),
			MAILING_ENGINEER_VERSION
		);
	}

	/**
	 * Handle settings POST actions with explicit capability and nonce verification.
	 *
	 * @return array{type:string,message:string}|null
	 */
	private static function handle_post_actions() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return null;
		}

		if ( ! self::user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to modify Mailing Engineer settings.', 'mailing-engineer' ), 403 );
		}

		check_admin_referer( 'mailing_engineer_admin_action', 'mailing_engineer_admin_nonce' );

		$action = isset( $_POST['mailing_engineer_action'] ) ? sanitize_key( wp_unslash( $_POST['mailing_engineer_action'] ) ) : '';
		if ( '' === $action ) {
			return null;
		}

		if ( 'save_settings' === $action ) {
			$raw_pixel = isset( $_POST['mailing_engineer_pixel_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mailing_engineer_pixel_key'] ) ) : '';
			$clean_pixel = preg_replace( '/[^a-zA-Z0-9_-]/', '', trim( $raw_pixel ) );
			update_option( 'mailing_engineer_pixel_key', is_string( $clean_pixel ) ? $clean_pixel : '' );

			$raw_secret = isset( $_POST['mailing_engineer_webhook_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['mailing_engineer_webhook_secret'] ) ) : '';
			$clean_secret = preg_replace( '/[^a-zA-Z0-9_-]/', '', trim( $raw_secret ) );
			if ( is_string( $clean_secret ) && '' !== $clean_secret ) {
				update_option( 'mailing_engineer_webhook_secret', $clean_secret );
			}

			$raw_api = isset( $_POST['mailing_engineer_api_base'] ) ? esc_url_raw( wp_unslash( $_POST['mailing_engineer_api_base'] ) ) : '';
			update_option( 'mailing_engineer_api_base', mailing_engineer_sanitize_api_base( $raw_api ) );

			$en_tracking = isset( $_POST['mailing_engineer_enable_behavioral_tracking'] ) ? '1' : '0';
			$en_push     = isset( $_POST['mailing_engineer_enable_web_push'] ) ? '1' : '0';
			$en_optin    = isset( $_POST['mailing_engineer_enable_checkout_optin'] ) ? '1' : '0';
			$en_forms    = isset( $_POST['mailing_engineer_enable_third_party_forms'] ) ? '1' : '0';

			$optin_label = isset( $_POST['mailing_engineer_checkout_optin_label'] ) ? sanitize_text_field( wp_unslash( $_POST['mailing_engineer_checkout_optin_label'] ) ) : '';
			if ( '' === $optin_label ) {
				$optin_label = __( 'I would like to receive exclusive offers, discounts, and updates by email.', 'mailing-engineer' );
			}

			update_option( 'mailing_engineer_enable_behavioral_tracking', $en_tracking );
			update_option( 'mailing_engineer_enable_web_push', $en_push );
			update_option( 'mailing_engineer_enable_checkout_optin', $en_optin );
			update_option( 'mailing_engineer_checkout_optin_label', $optin_label );
			update_option( 'mailing_engineer_enable_third_party_forms', $en_forms );

			return array(
				'type'    => 'success',
				'message' => __( 'Mailing Engineer settings have been saved.', 'mailing-engineer' ),
			);
		}

		if ( 'sync_now' === $action ) {
			if ( ! mailing_engineer_is_connected() ) {
				return array(
					'type'    => 'error',
					'message' => __( 'Please enter and save both your Pixel Key and Webhook Secret before syncing.', 'mailing-engineer' ),
				);
			}

			$snap = Mailing_Engineer_Sync::collect_store_snapshot();
			$resp = mailing_engineer_send_webhook_event( 'store_snapshot', $snap, true );
			if ( is_wp_error( $resp ) ) {
				return array(
					'type'    => 'error',
					'message' => sprintf(
						/* translators: %s: error message returned by wp_remote_post */
						__( 'Store sync failed: %s', 'mailing-engineer' ),
						$resp->get_error_message()
					),
				);
			}

			return array(
				'type'    => 'success',
				'message' => sprintf(
					/* translators: 1: products count, 2: coupons count, 3: customers count */
					__( 'Store snapshot sent (%1$d initial products, %2$d coupons, %3$d customers). Full paginated synchronization continues automatically in the background.', 'mailing-engineer' ),
					count( $snap['products'] ),
					count( $snap['coupons'] ),
					count( $snap['customers'] )
				),
			);
		}

		if ( 'disconnect' === $action ) {
			delete_option( 'mailing_engineer_pixel_key' );
			delete_option( 'mailing_engineer_webhook_secret' );

			return array(
				'type'    => 'success',
				'message' => __( 'Your Mailing Engineer credentials have been removed. All external syncing and storefront scripts are now disabled.', 'mailing-engineer' ),
			);
		}

		return null;
	}

	/**
	 * Render the plugin Settings screen.
	 */
	public static function render_page() {
		if ( ! self::user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'mailing-engineer' ), 403 );
		}

		$notice = self::handle_post_actions();

		$is_connected    = mailing_engineer_is_connected();
		$pixel_key       = mailing_engineer_get_pixel_key();
		$has_secret      = ( '' !== mailing_engineer_get_webhook_secret() );
		$api_base        = mailing_engineer_get_api_base();
		$en_tracking     = mailing_engineer_get_option_bool( 'mailing_engineer_enable_behavioral_tracking', false );
		$en_push         = mailing_engineer_get_option_bool( 'mailing_engineer_enable_web_push', false );
		$en_optin        = mailing_engineer_get_option_bool( 'mailing_engineer_enable_checkout_optin', false );
		$en_forms        = mailing_engineer_get_option_bool( 'mailing_engineer_enable_third_party_forms', false );
		$optin_label     = (string) get_option(
			'mailing_engineer_checkout_optin_label',
			__( 'I would like to receive exclusive offers, discounts, and updates by email.', 'mailing-engineer' )
		);

		$site_host       = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$connect_url     = add_query_arg(
			array(
				'source' => 'wporg',
				'store'  => is_string( $site_host ) ? $site_host : '',
			),
			'https://portal.mailing-engineer.com/'
		);
		?>
		<div class="wrap me-wc-wrap">
			<?php if ( is_array( $notice ) && ! empty( $notice['message'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === $notice['type'] ? 'error' : 'success' ); ?> is-dismissible">
					<p><?php echo esc_html( $notice['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="me-wc-header">
				<div class="me-wc-brand">
					<span class="me-wc-brand-mark" aria-hidden="true">
						<svg width="40" height="40" viewBox="0 0 64 64" fill="none" xmlns="http://www.w3.org/2000/svg">
							<defs>
								<linearGradient id="meAdminBrandGrad" x1="0" y1="0" x2="64" y2="64" gradientUnits="userSpaceOnUse">
									<stop offset="0%" stop-color="#FB7185" />
									<stop offset="55%" stop-color="#E11D48" />
									<stop offset="100%" stop-color="#9F1239" />
								</linearGradient>
							</defs>
							<rect width="64" height="64" rx="14" fill="url(#meAdminBrandGrad)" />
							<g transform="translate(8, 9) scale(1.96)">
								<path d="M22 2 15 22l-4-9-9-4z" fill="rgba(255,255,255,0.22)" stroke="#FFFFFF" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round" />
								<path d="M22 2 11 13" stroke="#FFFFFF" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round" />
							</g>
						</svg>
					</span>
					<div>
						<h1 class="me-wc-title"><?php echo esc_html__( 'Mailing Engineer', 'mailing-engineer' ); ?></h1>
						<p class="me-wc-subtitle">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: plugin version number */
									__( 'Email marketing, abandoned cart recovery, and Web Push automations for WooCommerce (v%s)', 'mailing-engineer' ),
									MAILING_ENGINEER_VERSION
								)
							);
							?>
						</p>
					</div>
				</div>
				<span class="me-wc-badge <?php echo esc_attr( $is_connected ? 'me-wc-badge--connected' : 'me-wc-badge--disconnected' ); ?>">
					<span class="me-wc-badge-dot"></span>
					<?php echo esc_html( $is_connected ? __( 'Connected', 'mailing-engineer' ) : __( 'Not connected', 'mailing-engineer' ) ); ?>
				</span>
			</div>

			<div class="me-wc-card me-wc-card--warm">
				<h2><?php echo esc_html__( '1. Connect your Mailing Engineer account', 'mailing-engineer' ); ?></h2>
				<p>
					<?php
					echo esc_html__(
						'This plugin remains completely inactive and sends zero external requests until you connect your Mailing Engineer account. Open the Mailing Engineer Portal to sign in or create an account, authorize 1-Click WooCommerce API sync, and copy your Pixel Key and Webhook Secret.',
						'mailing-engineer'
					);
					?>
				</p>
				<div class="me-wc-actions">
					<a href="<?php echo esc_url( $connect_url ); ?>" target="_blank" rel="noopener noreferrer" class="me-wc-btn-primary">
						<?php echo esc_html__( 'Connect with Mailing Engineer', 'mailing-engineer' ); ?>
					</a>
				</div>
			</div>

			<div class="me-wc-card">
				<h2><?php echo esc_html__( '2. API Credentials & Automation Settings', 'mailing-engineer' ); ?></h2>
				<form method="post">
					<?php wp_nonce_field( 'mailing_engineer_admin_action', 'mailing_engineer_admin_nonce' ); ?>
					<input type="hidden" name="mailing_engineer_action" value="save_settings" />

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="mailing_engineer_pixel_key"><?php echo esc_html__( 'Pixel Key', 'mailing-engineer' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="mailing_engineer_pixel_key"
									name="mailing_engineer_pixel_key"
									value="<?php echo esc_attr( $pixel_key ); ?>"
									class="regular-text"
									autocomplete="off"
									placeholder="me_pk_..."
								/>
								<p class="description"><?php echo esc_html__( 'Your public store identifier from Mailing Engineer -> Store Integrations -> WooCommerce.', 'mailing-engineer' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="mailing_engineer_webhook_secret"><?php echo esc_html__( 'Webhook Secret', 'mailing-engineer' ); ?></label>
							</th>
							<td>
								<input
									type="password"
									id="mailing_engineer_webhook_secret"
									name="mailing_engineer_webhook_secret"
									value=""
									class="regular-text"
									autocomplete="new-password"
									placeholder="<?php echo esc_attr( $has_secret ? __( 'Saved (enter a new secret to replace)', 'mailing-engineer' ) : 'whsec_...' ); ?>"
								/>
								<p class="description">
									<?php
									if ( $has_secret ) {
										echo esc_html__( 'A Webhook Secret is currently stored securely in WordPress options. Leave blank to keep the existing secret.', 'mailing-engineer' );
									} else {
										echo esc_html__( 'Used to sign all store sync requests and WooCommerce event webhooks with HMAC-SHA256.', 'mailing-engineer' );
									}
									?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="mailing_engineer_api_base"><?php echo esc_html__( 'API / Tracking Origin (Optional)', 'mailing-engineer' ); ?></label>
							</th>
							<td>
								<input
									type="url"
									id="mailing_engineer_api_base"
									name="mailing_engineer_api_base"
									value="<?php echo esc_attr( $api_base ); ?>"
									class="regular-text"
									placeholder="https://mailing-engineer.com"
								/>
								<p class="description"><?php echo esc_html__( 'Default: https://mailing-engineer.com. Merchants with a verified white-label tracking subdomain may enter https://nl.yourdomain.com.', 'mailing-engineer' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php echo esc_html__( 'Storefront & Privacy Options', 'mailing-engineer' ); ?></th>
							<td>
								<fieldset>
									<label for="mailing_engineer_enable_behavioral_tracking">
										<input type="checkbox" id="mailing_engineer_enable_behavioral_tracking" name="mailing_engineer_enable_behavioral_tracking" value="1" <?php checked( $en_tracking ); ?> />
										<?php echo esc_html__( 'Enable storefront tracking (product views & checkout email capture for abandoned cart recovery)', 'mailing-engineer' ); ?>
									</label>
									<br /><br />

									<label for="mailing_engineer_enable_web_push">
										<input type="checkbox" id="mailing_engineer_enable_web_push" name="mailing_engineer_enable_web_push" value="1" <?php checked( $en_push ); ?> />
										<?php echo esc_html__( 'Enable local Web Push Service Worker', 'mailing-engineer' ); ?>
									</label>
									<br /><br />

									<label for="mailing_engineer_enable_checkout_optin">
										<input type="checkbox" id="mailing_engineer_enable_checkout_optin" name="mailing_engineer_enable_checkout_optin" value="1" <?php checked( $en_optin ); ?> />
										<?php echo esc_html__( 'Display marketing opt-in checkbox on classic WooCommerce checkout', 'mailing-engineer' ); ?>
									</label>
									<br /><br />

									<label for="mailing_engineer_enable_third_party_forms">
										<input type="checkbox" id="mailing_engineer_enable_third_party_forms" name="mailing_engineer_enable_third_party_forms" value="1" <?php checked( $en_forms ); ?> />
										<?php echo esc_html__( 'Include subscribers from compatible form/newsletter plugins during sync (Elementor, MailPoet, Newsletter, FluentCRM, CF7/Flamingo, WPForms, Hustle)', 'mailing-engineer' ); ?>
									</label>
								</fieldset>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="mailing_engineer_checkout_optin_label"><?php echo esc_html__( 'Checkout Opt-In Label', 'mailing-engineer' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="mailing_engineer_checkout_optin_label"
									name="mailing_engineer_checkout_optin_label"
									value="<?php echo esc_attr( $optin_label ); ?>"
									class="large-text"
								/>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Save Settings', 'mailing-engineer' ) ); ?>
				</form>
			</div>

			<?php if ( $is_connected ) : ?>
				<div class="me-wc-card">
					<h2><?php echo esc_html__( '3. Manual Store Sync & Active Endpoints', 'mailing-engineer' ); ?></h2>
					<p><?php echo esc_html__( 'Send a fresh catalog, coupon, and recent order snapshot to Mailing Engineer at any time, or disconnect your credentials cleanly.', 'mailing-engineer' ); ?></p>

					<div class="me-wc-actions">
						<form method="post">
							<?php wp_nonce_field( 'mailing_engineer_admin_action', 'mailing_engineer_admin_nonce' ); ?>
							<input type="hidden" name="mailing_engineer_action" value="sync_now" />
							<?php submit_button( __( 'Sync Store Now', 'mailing-engineer' ), 'secondary', 'submit', false ); ?>
						</form>

						<form method="post">
							<?php wp_nonce_field( 'mailing_engineer_admin_action', 'mailing_engineer_admin_nonce' ); ?>
							<input type="hidden" name="mailing_engineer_action" value="disconnect" />
							<?php submit_button( __( 'Disconnect Account', 'mailing-engineer' ), 'delete', 'submit', false ); ?>
						</form>
					</div>

					<div class="me-wc-endpoints">
						<div class="me-wc-endpoint-row">
							<span><?php echo esc_html__( 'REST Sync API (HMAC-SHA256)', 'mailing-engineer' ); ?></span>
							<code><?php echo esc_html( rest_url( 'mailing-engineer/v1/sync' ) ); ?></code>
						</div>
						<div class="me-wc-endpoint-row">
							<span><?php echo esc_html__( 'Product XML Feed', 'mailing-engineer' ); ?></span>
							<code><?php echo esc_html( home_url( '/?feed=mailing-engineer-products' ) ); ?></code>
						</div>
						<?php if ( $en_push ) : ?>
							<div class="me-wc-endpoint-row">
								<span><?php echo esc_html__( 'Local Web Push Service Worker', 'mailing-engineer' ); ?></span>
								<code><?php echo esc_html( MAILING_ENGINEER_PLUGIN_URL . 'assets/js/mailing-engineer-sw.js' ); ?></code>
							</div>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<div class="me-wc-footer">
				<span><?php echo esc_html__( 'Service operated by BSNS AGENCY ONLINE S.R.L.', 'mailing-engineer' ); ?></span>
				<a href="https://mailing-engineer.com/terms" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Terms of Service', 'mailing-engineer' ); ?></a>
				<a href="https://mailing-engineer.com/privacy" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Privacy Policy', 'mailing-engineer' ); ?></a>
				<a href="https://mailing-engineer.com/dpa" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Data Processing Agreement', 'mailing-engineer' ); ?></a>
			</div>
		</div>
		<?php
	}
}
