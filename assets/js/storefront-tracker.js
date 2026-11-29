/**
 * Mailing Engineer — Storefront Behavioral Tracker
 *
 * Captures WooCommerce product views, checkout email identification for
 * abandoned cart recovery, and newsletter opt-in form submissions via a
 * nonce-protected WordPress AJAX endpoint.
 *
 * Loaded only when the merchant has explicitly connected their account in
 * Settings -> Mailing Engineer.
 */
(function () {
	'use strict';

	var cfg = window.mailingEngineerConfig;
	if (!cfg || !cfg.ajaxUrl || !cfg.nonce) {
		return;
	}

	function getCookie(name) {
		var escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		var match = document.cookie.match(new RegExp('(?:^|; )' + escaped + '=([^;]*)'));
		return match ? decodeURIComponent(match[1]) : '';
	}

	function postAjax(data) {
		try {
			var fd = new URLSearchParams();
			fd.append('action', 'mailing_engineer_front_capture');
			fd.append('nonce', cfg.nonce);
			for (var key in data) {
				if (Object.prototype.hasOwnProperty.call(data, key) && data[key] !== undefined && data[key] !== null) {
					fd.append(key, String(data[key]));
				}
			}
			fetch(cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
				},
				body: fd.toString()
			}).catch(function () {});
		} catch (e) {}
	}

	// 1. Track single product views for browse abandonment flows.
	if (cfg.product && cfg.product.product_id) {
		window.ME_CURRENT_PRODUCT = cfg.product;
		if (cfg.isLoggedIn) {
			postAjax({
				capture_type: 'product_viewed',
				product_id: cfg.product.product_id
			});
		} else {
			var subTok = getCookie('me_push_sub_id');
			var clkTok = getCookie('me_clk_token');
			if ((subTok || clkTok) && cfg.apiBase && cfg.pixelKey) {
				fetch(cfg.apiBase + '/api/saas/push/event', {
					method: 'POST',
					keepalive: true,
					headers: {
						'Content-Type': 'application/json'
					},
					body: JSON.stringify({
						pixel_key: cfg.pixelKey,
						event_type: 'product_viewed',
						sub_token: subTok,
						click_token: clkTok,
						product_id: cfg.product.product_id,
						title: cfg.product.title,
						price: cfg.product.price,
						old_price: cfg.product.old_price,
						image: cfg.product.image,
						image_url: cfg.product.image,
						url: cfg.product.url,
						category: cfg.product.category
					})
				}).catch(function () {});
			}
		}
	}

	// 2. Capture checkout email/phone on WooCommerce Classic & Blocks checkout for abandoned cart recovery.
	if (cfg.isCheckout) {
		var lastCheckoutSignature = '';

		var captureCheckoutFields = function () {
			var emEl =
				document.getElementById('billing_email') ||
				document.querySelector('input[name="billing_email"], .wc-block-components-address-form input[type="email"], input#email[type="email"]');
			if (!emEl) {
				return;
			}
			var em = String(emEl.value || '').trim().toLowerCase();
			if (!/^[^\s@]+@[^\s@]+\.[a-z]{2,24}$/i.test(em)) {
				return;
			}
			var fnEl = document.getElementById('billing_first_name') || document.querySelector('input[name="billing_first_name"]');
			var lnEl = document.getElementById('billing_last_name') || document.querySelector('input[name="billing_last_name"]');
			var phEl = document.getElementById('billing_phone') || document.querySelector('input[name="billing_phone"], input[type="tel"]');

			var fn = fnEl ? String(fnEl.value || '').trim() : '';
			var ln = lnEl ? String(lnEl.value || '').trim() : '';
			var ph = phEl ? String(phEl.value || '').trim() : '';
			var sig = em + '|' + ph;
			if (sig === lastCheckoutSignature) {
				return;
			}
			lastCheckoutSignature = sig;

			if (window.MailingEngineerPixel && typeof window.MailingEngineerPixel.identify === 'function') {
				try {
					window.MailingEngineerPixel.identify(em, fn);
				} catch (e) {}
			}

			postAjax({
				capture_type: 'checkout_email',
				email: em,
				first_name: fn,
				last_name: ln,
				phone: ph
			});
		};

		document.addEventListener(
			'blur',
			function (ev) {
				var t = ev && ev.target;
				if (!t || !t.tagName) {
					return;
				}
				var id = String(t.id || '').toLowerCase();
				var nm = String(t.name || '').toLowerCase();
				var tp = String(t.type || '').toLowerCase();
				if (
					id === 'billing_email' ||
					id === 'billing_phone' ||
					id === 'email' ||
					nm === 'billing_email' ||
					nm === 'billing_phone' ||
					tp === 'email' ||
					tp === 'tel'
				) {
					captureCheckoutFields();
				}
			},
			true
		);

		document.addEventListener(
			'change',
			function (ev) {
				var t = ev && ev.target;
				if (!t || !t.tagName) {
					return;
				}
				var id = String(t.id || '').toLowerCase();
				var nm = String(t.name || '').toLowerCase();
				if (id === 'billing_email' || id === 'billing_phone' || nm === 'billing_email' || nm === 'billing_phone') {
					captureCheckoutFields();
				}
			},
			true
		);
	}

	// 3. Optional storefront newsletter / opt-in form capture (only when third-party form capture is enabled).
	if (cfg.enableFormCapture) {
		var lastPopupEmail = '';
		document.addEventListener(
			'submit',
			function (ev) {
				try {
					var form = ev && ev.target;
					if (!form || form.tagName !== 'FORM') {
						return;
					}
					if (form.querySelector('input[type="password"]')) {
						return;
					}
					if (
						form.closest &&
						form.closest(
							'#checkout, form.checkout, .woocommerce-checkout, .woocommerce-form-login, .woocommerce-form-register, #loginform, #registerform, #lostpasswordform, #wpadminbar, #commentform'
						)
					) {
						return;
					}
					var act = String(form.getAttribute('action') || '').toLowerCase();
					var role = String(form.getAttribute('role') || '').toLowerCase();
					if (
						role === 'search' ||
						form.querySelector('input[name="s"]') ||
						act.indexOf('wp-login') !== -1 ||
						(act.indexOf('wp-admin/') !== -1 && act.indexOf('admin-ajax.php') === -1) ||
						act.indexOf('wc-ajax=checkout') !== -1
					) {
						return;
					}
					var emInput = form.querySelector('input[type="email"], input[name*="email" i]');
					if (!emInput) {
						return;
					}
					var em = String(emInput.value || '').trim().toLowerCase();
					if (!/^[^\s@]+@[^\s@]+\.[a-z]{2,24}$/i.test(em) || em === lastPopupEmail) {
						return;
					}
					lastPopupEmail = em;

					var nmInput = form.querySelector('input[name*="first" i], input[name*="name" i], input[name*="nume" i], input[name*="prenume" i]');
					var phInput = form.querySelector('input[type="tel"], input[name*="phone" i], input[name*="tel" i]');
					var fn = nmInput ? String(nmInput.value || '').trim() : '';
					var ph = phInput ? String(phInput.value || '').trim() : '';

					postAjax({
						capture_type: 'popup_subscribe',
						email: em,
						first_name: fn,
						phone: ph
					});
				} catch (e) {}
			},
			true
		);
	}
})();
