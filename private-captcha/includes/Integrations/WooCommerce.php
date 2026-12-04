<?php
/**
 * WooCommerce integration for Private Captcha WordPress plugin.
 *
 * @package PrivateCaptchaWP
 */

declare(strict_types=1);

namespace PrivateCaptchaWP\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PrivateCaptchaWP\Assets;
use PrivateCaptchaWP\Settings;
use PrivateCaptchaWP\SettingsField;
use PrivateCaptchaWP\Widget;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

/**
 * WooCommerce integration class
 */
class WooCommerce extends AbstractIntegration {

	/**
	 * Express wallet types reported by the WooCommerce Stripe Gateway via the
	 * `express_payment_type` payment_data key on the Store API checkout POST.
	 * Kept in sync with \WC_Stripe_Payment_Methods::EXPRESS_PAYMENT_METHODS
	 * (which lists the same four wallets) so newly added wallets are picked up
	 * automatically when the gateway constant is available at runtime.
	 *
	 * @var list<string>
	 */
	private const STRIPE_EXPRESS_WALLETS = array( 'apple_pay', 'google_pay', 'amazon_pay', 'link' );

	/**
	 * WooCommerce login form settings field.
	 *
	 * @var SettingsField
	 */
	private SettingsField $login_field;

	/**
	 * WooCommerce registration form settings field.
	 *
	 * @var SettingsField
	 */
	private SettingsField $register_field;

	/**
	 * WooCommerce lost password form settings field.
	 *
	 * @var SettingsField
	 */
	private SettingsField $lost_password_field;

	/**
	 * WooCommerce checkout form (guest) settings field.
	 *
	 * @var SettingsField
	 */
	private SettingsField $checkout_guest_field;

	/**
	 * WooCommerce checkout form (logged-in) settings field.
	 *
	 * @var SettingsField
	 */
	private SettingsField $checkout_logged_in_field;

	/**
	 * Constructor to initialize the integration.
	 *
	 * @param \PrivateCaptchaWP\Client $client The Private Captcha client instance.
	 */
	public function __construct( \PrivateCaptchaWP\Client $client ) {
		parent::__construct( $client );

		$this->plugin_url  = 'https://wordpress.org/plugins/woocommerce/';
		$this->plugin_name = 'WooCommerce';

		$this->login_field = new SettingsField(
			'woocommerce_enable_login',
			'WooCommerce Login Form',
			'Add captcha to WooCommerce My Account login form.',
			'Add captcha to WooCommerce login form'
		);

		$this->register_field = new SettingsField(
			'woocommerce_enable_register',
			'WooCommerce Registration Form',
			'Add captcha to WooCommerce My Account registration form.',
			'Add captcha to WooCommerce registration form'
		);

		$this->lost_password_field = new SettingsField(
			'woocommerce_enable_lost_password',
			'WooCommerce Lost Password Form',
			'Add captcha to WooCommerce lost password form.',
			'Add captcha to WooCommerce lost password form'
		);

		$this->checkout_guest_field = new SettingsField(
			'woocommerce_enable_checkout_guest',
			'WooCommerce Checkout (Guest)',
			'Add captcha to WooCommerce checkout form for guest users.',
			'Add captcha to WooCommerce checkout for guests'
		);

		$this->checkout_logged_in_field = new SettingsField(
			'woocommerce_enable_checkout_logged_in',
			'WooCommerce Checkout (Logged-in)',
			'Add captcha to WooCommerce checkout form for logged-in users.',
			'Add captcha to WooCommerce checkout for logged-in users'
		);
	}

	/**
	 * Get all settings fields for this integration.
	 *
	 * @return array<\PrivateCaptchaWP\SettingsField> Array of SettingsField instances.
	 */
	public function get_settings_fields(): array {
		return array(
			$this->login_field,
			$this->register_field,
			$this->lost_password_field,
			$this->checkout_guest_field,
			$this->checkout_logged_in_field,
		);
	}

	/**
	 * Check if WooCommerce plugin is active.
	 *
	 * @return bool True if WooCommerce is active.
	 */
	public function is_available(): bool {
		return is_plugin_active( 'woocommerce/woocommerce.php' );
	}

	/**
	 * Check whether the installed WooCommerce Stripe Gateway supports the
	 * express-checkout context detection required to skip captcha for
	 * Stripe express wallet (Apple Pay, Google Pay, Amazon Pay, Link) requests.
	 *
	 * The runtime exemption depends on `WC_Stripe_Express_Checkout_Helper::is_express_checkout_context()`,
	 * a method introduced in WooCommerce Stripe Gateway 9.6.0 (July 2025). The helper
	 * class itself exists since 8.8.0, so `class_exists()` alone is insufficient: on
	 * 8.8.0–9.5.3 the option would otherwise render and save as a silent no-op.
	 *
	 * @return bool True when the Stripe gateway is installed and supports the method.
	 */
	public function is_stripe_express_checkout_supported(): bool {
		$helper_class = 'WC_Stripe_Express_Checkout_Helper';

		return class_exists( $helper_class ) && method_exists( $helper_class, 'is_express_checkout_context' );
	}

	/**
	 * Check if WooCommerce integration is enabled.
	 *
	 * @return bool True if any WooCommerce integration setting is enabled.
	 */
	public function is_enabled(): bool {
		return $this->login_field->is_enabled() ||
			$this->register_field->is_enabled() ||
			$this->lost_password_field->is_enabled() ||
			$this->checkout_guest_field->is_enabled() ||
			$this->checkout_logged_in_field->is_enabled();
	}

	/**
	 * Check if checkout captcha is active for the current user.
	 *
	 * @return bool True if checkout captcha should be shown/verified for the current user.
	 */
	private function is_checkout_captcha_enabled(): bool {
		if ( is_user_logged_in() ) {
			return $this->checkout_logged_in_field->is_enabled();
		}

		return $this->checkout_guest_field->is_enabled();
	}

	/**
	 * Check if any checkout setting is enabled (used during init to register hooks).
	 *
	 * @return bool True if either checkout guest or logged-in setting is enabled.
	 */
	private function is_any_checkout_enabled(): bool {
		return $this->checkout_guest_field->is_enabled() || $this->checkout_logged_in_field->is_enabled();
	}

	/**
	 * Check if the current request is creating a customer as part of checkout.
	 *
	 * @return bool True if the current request is a checkout request.
	 */
	private function is_checkout_request(): bool {
		$rest_route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( is_string( $rest_route ) && preg_match( '#/wc/store(?:/v\d+)?/checkout$#', $rest_route ) ) {
			return true;
		}

		// Classic checkout validation runs before WooCommerce creates the customer.
		// Unlike request parameters, this action cannot be spoofed by the visitor.
		return did_action( 'woocommerce_checkout_process' ) > 0;
	}

	/**
	 * Initialize WooCommerce integration hooks.
	 */
	public function init(): void {
		$this->write_log( 'Initializing WooCommerce integration' );

		if ( $this->login_field->is_enabled() ) {
			add_action( 'woocommerce_login_form', array( $this, 'add_login_captcha' ) );
			add_filter( 'woocommerce_process_login_errors', array( $this, 'verify_login_captcha' ), 20, 3 );
		}

		if ( $this->register_field->is_enabled() ) {
			add_action( 'woocommerce_register_form', array( $this, 'add_register_captcha' ) );
			add_action( 'woocommerce_register_post', array( $this, 'verify_register_captcha' ), 10, 3 );
		}

		if ( $this->lost_password_field->is_enabled() ) {
			add_action( 'woocommerce_lostpassword_form', array( $this, 'add_lost_password_captcha' ) );
			add_action( 'lostpassword_post', array( $this, 'verify_lost_password_captcha' ), 10, 1 );
		}

		if ( $this->is_any_checkout_enabled() ) {
			// Classic checkout: render widget before submit button.
			add_action( 'woocommerce_review_order_before_submit', array( $this, 'add_checkout_captcha' ) );

			// Classic checkout: verify captcha during checkout processing.
			add_action( 'woocommerce_checkout_process', array( $this, 'verify_checkout_captcha' ) );

			// Block-based checkout: render widget before the checkout actions block.
			add_filter( 'render_block_woocommerce/checkout-actions-block', array( $this, 'render_block_checkout_captcha' ), 999, 1 );
			add_filter( 'rest_authentication_errors', array( $this, 'verify_block_checkout_captcha' ) );

			if ( did_action( 'woocommerce_blocks_loaded' ) ) {
				$this->register_endpoint_data();
			} else {
				add_action( 'woocommerce_blocks_loaded', array( $this, 'register_endpoint_data' ), 10 );
			}
		}

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	/**
	 * Add captcha widget to WooCommerce login form.
	 */
	public function add_login_captcha(): void {
		Widget::render( '--border-radius: 0.25rem;' );
	}

	/**
	 * Add captcha widget to WooCommerce registration form.
	 */
	public function add_register_captcha(): void {
		Widget::render( '--border-radius: 0.25rem;' );
	}

	/**
	 * Add captcha widget to WooCommerce lost password form.
	 */
	public function add_lost_password_captcha(): void {
		Widget::render( '--border-radius: 0.25rem;' );
	}

	/**
	 * Add captcha widget to classic WooCommerce checkout form.
	 * Hooked to woocommerce_review_order_before_submit which fires inside
	 * the .woocommerce-checkout-payment div, ensuring the widget is re-rendered
	 * on AJAX fragment replacements (update_order_review).
	 */
	public function add_checkout_captcha(): void {
		if ( ! $this->is_checkout_captcha_enabled() ) {
			return;
		}

		Widget::render( '--border-radius: 0.25rem;' );
	}

	/**
	 * Verify captcha for WooCommerce login form.
	 *
	 * @param WP_Error $validation_error Validation errors object.
	 * @param string   $username The username (required by hook signature, unused).
	 * @param string   $password The password (required by hook signature, unused).
	 * @return WP_Error The validation errors object.
	 */
	public function verify_login_captcha( WP_Error $validation_error, string $username, string $password ): WP_Error {
		unset( $username, $password );
		if ( ! $this->client->is_available() ) {
			$validation_error->add(
				'private_captcha_unavailable',
				esc_html__( 'Captcha service is currently unavailable.', 'private-captcha' )
			);
			return $validation_error;
		}

		if ( ! $this->verify_captcha() ) {
			$validation_error->add(
				'private_captcha_failed',
				parent::verification_error_html()
			);
		}

		return $validation_error;
	}

	/**
	 * Verify captcha for WooCommerce registration form.
	 *
	 * @param string   $username The username (required by hook signature, unused).
	 * @param string   $email The email address (required by hook signature, unused).
	 * @param WP_Error $errors The errors object.
	 */
	public function verify_register_captcha( string $username, string $email, WP_Error $errors ): void {
		unset( $username, $email );

		// WooCommerce fires woocommerce_register_post inside wc_create_new_customer(), which
		// runs both on the My Account registration form and during checkout when a guest
		// creates an account as part of placing an order. The registration captcha widget is
		// only rendered on the My Account form (hooked to woocommerce_register_form), never
		// on the checkout templates, so no registration-captcha solution exists to verify
		// during checkout.
		//
		// The checkout flow has its own captcha (verify_checkout_captcha for classic and
		// verify_block_checkout_captcha for the Store API), gated on the checkout settings
		// and rendered on the checkout form. When that checkout captcha is enabled it
		// already protects the checkout, so the registration verifier must defer to it to
		// avoid verifying a solution that was never rendered.
		//
		// When the checkout captcha is disabled, no widget is rendered during checkout and
		// no solution is available either. Falling through to verify_captcha() here would
		// read an empty solution and always fail, turning a checkout that creates an account
		// into a hard block: the order is rejected and payment is never processed. This
		// happens on both the classic and the Store API (block) paths, and on the classic
		// path it also affects stores that disable guest checkout entirely (forced accounts).
		//
		// Defer to the checkout flow for every checkout-originated registration so customers
		// can complete their orders. The My Account registration form is unaffected because
		// is_checkout_request() is false there.
		if ( $this->is_checkout_request() ) {
			return;
		}

		if ( ! $this->client->is_available() ) {
			$errors->add(
				'private_captcha_unavailable',
				esc_html__( 'Captcha service is currently unavailable.', 'private-captcha' )
			);
			return;
		}

		if ( ! $this->verify_captcha() ) {
			$errors->add(
				'private_captcha_failed',
				parent::verification_error_html()
			);
		}
	}

	/**
	 * Verify captcha for WooCommerce lost password form.
	 * Only verifies when the WooCommerce lost password nonce is present.
	 *
	 * @param WP_Error $errors The errors object.
	 */
	public function verify_lost_password_captcha( WP_Error $errors ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by WooCommerce, we only check its presence to identify the form.
		if ( ! isset( $_POST['woocommerce-lost-password-nonce'] ) ) {
			return;
		}

		if ( ! $this->client->is_available() ) {
			$errors->add(
				'private_captcha_unavailable',
				esc_html__( 'Captcha service is currently unavailable.', 'private-captcha' )
			);
			return;
		}

		if ( ! $this->verify_captcha() ) {
			$errors->add(
				'private_captcha_failed',
				parent::verification_error_html()
			);
		}
	}

	/**
	 * Verify captcha for classic WooCommerce checkout form.
	 * Uses wc_add_notice() to add error notices that WooCommerce displays.
	 * Reads the solution from $_POST which is populated by the form submission.
	 */
	public function verify_checkout_captcha(): void {
		if ( ! $this->is_checkout_captcha_enabled() ) {
			return;
		}

		if ( ! $this->client->is_available() ) {
			wc_add_notice( esc_html__( 'Captcha service is currently unavailable.', 'private-captcha' ), 'error' );
			return;
		}

		if ( ! $this->verify_captcha() ) {
			wc_add_notice( parent::verification_error_html(), 'error' );
		}
	}

	/**
	 * Render captcha widget before the block-based checkout actions block.
	 * Uses the render_block_woocommerce/checkout-actions-block filter to inject
	 * the widget HTML before the Place Order button in block-based checkout.
	 *
	 * @param string $block_content The block content HTML.
	 * @return string Modified block content with captcha widget prepended.
	 */
	public function render_block_checkout_captcha( string $block_content ): string {
		if ( ! $this->is_checkout_captcha_enabled() ) {
			return $block_content;
		}

		ob_start();
		Widget::render( '--border-radius: 0.25rem;' );
		$captcha_html = ob_get_clean();
		$captcha_html = false !== $captcha_html ? $captcha_html : '';

		return $captcha_html . $block_content;
	}

	/**
	 * Verify captcha for WooCommerce block checkout.
	 *
	 * @param mixed $result Validation result object.
	 * @return mixed Modified validation result object.
	 */
	public function verify_block_checkout_captcha( $result ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Must match the method used by WordPress REST routing.
		$effective_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['_method'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$effective_method = strtoupper( (string) $_GET['_method'] );                       // core checks _GET first.
		} elseif ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
			$effective_method = strtoupper( (string) $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ); // then the header.
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput
		// Skip if this is not a POST request.
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			// Always return the result or an error, never a boolean. This ensures other checks aren't thrown away like rate limiting or authentication.
			return $result;
		}

		// Only the checkout submission itself (effective POST) needs verifying;
		// fetches and Store-API background field sync (effective GET/PATCH) do not.
		if ( 'POST' !== $effective_method ) {
			return $result;
		}

		// Skip if this is not the checkout endpoint.
		$rest_route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( ! preg_match( '#/wc/store(?:/v\d+)?/checkout/?$#', $rest_route ) ) {
			return $result;
		}

		if ( ! $this->is_checkout_captcha_enabled() ) {
			return $result;
		}

		$request_body = json_decode( \WP_REST_Server::get_raw_data(), true );

		if ( 'stripe' === ( $request_body['payment_method'] ?? null ) && $this->should_skip_stripe_express_checkout( $request_body['payment_data'] ?? null ) ) {
			return $result;
		}

		if ( isset( $request_body['payment_method'] ) ) {
			$chosen_payment_method = sanitize_text_field( $request_body['payment_method'] );

			// Provide ability to short circuit the check to allow express payments or hosted checkouts to bypass the check.
			$selected_payment_methods = apply_filters( 'private_captcha_payment_methods_to_skip', array( 'woocommerce_payments' ) );
			if ( is_array( $selected_payment_methods ) ) {
				if ( in_array( $chosen_payment_method, $selected_payment_methods, true ) ) {
					return $result;
				}
			}
		}

		if ( ! $this->client->is_available() ) {
			return new WP_Error(
				'private_captcha_unavailable',
				esc_html__( 'Captcha service is currently unavailable.', 'private-captcha' )
			);
		}

		$extensions = $request_body['extensions'] ?? array();
		if ( empty( $extensions ) || ! isset( $extensions['private-captcha'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- we escape inside
			return new WP_Error( 'private_captcha_failed', parent::verification_error_html() );
		}
		if ( ! isset( $extensions['private-captcha']['solution'] ) ) {
			return new WP_Error( 'private_captcha_failed', parent::verification_error_html() );
		}
		$solution = $extensions['private-captcha']['solution'];

		if ( ! is_string( $solution ) || empty( $solution ) || ! $this->verify_captcha_solution( $solution ) ) {
			return new WP_Error(
				'private_captcha_failed',
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- we escape inside
				parent::verification_error_html()
			);
		}

		return $result;
	}

	/**
	 * Apply the opt-in compatibility exemption for Stripe express wallet checkout.
	 *
	 * @param mixed $payment_data Payment data from the Store API JSON request.
	 * @return bool True if the request qualifies for the exemption.
	 */
	private function should_skip_stripe_express_checkout( $payment_data ): bool {
		if ( ! Settings::is_stripe_express_checkout_skip_enabled() || ! is_array( $payment_data ) || ! array_is_list( $payment_data ) ) {
			return false;
		}

		// The express-context confirmation below requires
		// `WC_Stripe_Express_Checkout_Helper::is_express_checkout_context()`, which only
		// exists in WooCommerce Stripe Gateway 9.6.0+. Bail before doing any further
		// work on installs where the method is unavailable so the option degrades
		// explicitly instead of silently no-op-ing after the payment-data loop.
		$helper_class = 'WC_Stripe_Express_Checkout_Helper';
		if ( ! class_exists( $helper_class ) || ! method_exists( $helper_class, 'is_express_checkout_context' ) ) {
			return false;
		}

		// Match application/json on the base media type, ignoring parameters such as charset.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare the media type directly without rewriting the header.
		$content_type = wp_unslash( $_SERVER['CONTENT_TYPE'] ?? '' );
		if ( ! is_string( $content_type ) || 'application/json' !== strtolower( trim( explode( ';', $content_type, 2 )[0] ) ) ) {
			return false;
		}

		$wallet  = null;
		$wallets = self::STRIPE_EXPRESS_WALLETS;
		// Pick up wallets the active Stripe Gateway reports, if available, so
		// newly added express wallets are exempted automatically.
		if ( class_exists( '\WC_Stripe_Payment_Methods' ) && defined( '\WC_Stripe_Payment_Methods::EXPRESS_PAYMENT_METHODS' ) ) {
			$gateway_wallets = constant( '\WC_Stripe_Payment_Methods::EXPRESS_PAYMENT_METHODS' );
			if ( is_array( $gateway_wallets ) ) {
				$wallets = array_values( array_filter( array_map( 'strval', $gateway_wallets ), 'is_string' ) );
			}
		}

		foreach ( $payment_data as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['key'] ?? null ) ) {
				return false;
			}
			// WooCommerce normalizes these keys when setting up the gateway's payment context.
			if ( 'express_payment_type' === sanitize_key( $item['key'] ) ) {
				if ( null !== $wallet || ! in_array( $item['value'] ?? null, $wallets, true ) ) {
					return false;
				}
				$wallet = $item['value'];
			}
		}

		if ( null === $wallet ) {
			return false;
		}

		// Stripe's helper validates the express context and nonce locally. It does not verify wallet funding.
		try {
			$check_context = array( new $helper_class(), 'is_express_checkout_context' );
			return is_callable( $check_context ) && true === $check_context();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Register endpoint data for WooCommerce Store API.
	 */
	public function register_endpoint_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		$result = woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'checkout',
				'namespace'       => 'private-captcha',
				'schema_callback' => function () {
					return array(
						'solution' => array(
							'description'       => __( 'Private Captcha solution.', 'private-captcha' ),
							'type'              => 'string',
							'context'           => array( 'view', 'edit' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					);
				},
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->write_log( 'Private Captcha Store API endpoint data registration failed: ' . $result->get_error_message() );
		}
	}

	/**
	 * Enqueue Private Captcha scripts with WooCommerce-specific handlers.
	 * Classic checkout: reset widget after AJAX fragment replacement (updated_checkout)
	 * and after checkout errors (checkout_error).
	 */
	public function enqueue_scripts(): void {
		$woo_custom_js = '
                if (typeof jQuery !== "undefined") {
                    jQuery(document.body).on("updated_checkout", function() {
                        const paymentDiv = document.querySelector(".woocommerce-checkout-payment");
                        if (paymentDiv) { pcResetCaptchaWidgetWP(paymentDiv); }
                        // we will have "new" widgets due to WooCommerce AJAX-replacing everything
                        if (typeof window.privateCaptcha !== "undefined" && typeof window.privateCaptcha.setup === "function") {
                            const newWidgets = window.privateCaptcha.setup();
                            pcSetupPrivateCaptchaWidgets(newWidgets, defaultSubmitBtnSelector);
                        }
                    });
                    jQuery(document.body).on("checkout_error", function() {
                        const form = document.querySelector("form.checkout");
                        if (form) { pcResetCaptchaWidgetWP(form); }
                    });
                }
                if (typeof wp !== "undefined" && wp.data) {
                    function setPrivateCaptchaExtensionData(solution) {
                        const dispatch = wp.data.dispatch("wc/store/checkout");
                        if (!dispatch) return;
                        if (typeof dispatch.setExtensionData === "function") {
                            dispatch.setExtensionData("private-captcha", { solution: solution });
                        } else if (typeof dispatch.__internalSetExtensionData === "function") {
                            dispatch.__internalSetExtensionData("private-captcha", { solution: solution });
                        }
                    }

                    const checkoutEvents = typeof window.wc !== "undefined" && window.wc.blocksCheckoutEvents
                        ? window.wc.blocksCheckoutEvents.checkoutEvents || window.wc.blocksCheckoutEvents
                        : null;
                    const unsubscribeBlockCheckoutFail = checkoutEvents && typeof checkoutEvents.onCheckoutFail === "function"
                        ? checkoutEvents.onCheckoutFail(function() {
                            setPrivateCaptchaExtensionData("");
                            pcResetCaptchaWidgetWP(document);
                            return true;
                        })
                        : null;
                    if (typeof unsubscribeBlockCheckoutFail === "function") {
                        const unsubscribeBlockCheckoutFailOnPageHide = function(event) {
                            if (event && event.persisted) return;
                            unsubscribeBlockCheckoutFail();
                            window.removeEventListener("beforeunload", unsubscribeBlockCheckoutFailOnPageHide);
                        };
                        window.addEventListener("beforeunload", unsubscribeBlockCheckoutFailOnPageHide);
                    }

                    // For the initially loaded widgets (if any exist before wp.data.subscribe fires setup)
                    document.querySelectorAll(".private-captcha").forEach(function(widgetEl) {
                        widgetEl.addEventListener("privatecaptcha:init", function(event) { setPrivateCaptchaExtensionData(""); });
                        widgetEl.addEventListener("privatecaptcha:finish", function(event) { setPrivateCaptchaExtensionData(event.detail.widget.solution()); });
                        widgetEl.addEventListener("privatecaptcha:reset", function(event) { setPrivateCaptchaExtensionData(""); });
                    });

                    wp.data.subscribe(function() {
                        if (typeof window.privateCaptcha !== "undefined" && typeof window.privateCaptcha.setup === "function") {
                            // default state (on load) will be handled by parent setupPrivateCaptchaWP() function
                            // here we only handle "changes" (for the lack of better API in WordPress/WooCommerce)
                            const newWidgets = window.privateCaptcha.setup();
                            if (newWidgets && (newWidgets.length > 0)) {
                                newWidgets.forEach(function(widget) {
                                    pcSetFormButtonEnabledWP(widget.element(), false, defaultSubmitBtnSelector);

                                    widget.element().addEventListener("privatecaptcha:init", function(event) {
                                        pcSetFormButtonEnabledWP(event.detail.element, false, defaultSubmitBtnSelector);
                                        setPrivateCaptchaExtensionData("");
                                    });
                                    widget.element().addEventListener("privatecaptcha:finish", function(event) { 
                                        pcSetFormButtonEnabledWP(event.detail.element, true, defaultSubmitBtnSelector);
                                        setPrivateCaptchaExtensionData(event.detail.widget.solution());
                                    });
                                    widget.element().addEventListener("privatecaptcha:reset", function(event) {
                                        pcSetFormButtonEnabledWP(event.detail.element, false, defaultSubmitBtnSelector);
                                        setPrivateCaptchaExtensionData("");
                                    });
                                });
                            }
                        }
                    }, "wc/store/cart");
                }';

		$woo_custom_css = '
            .woocommerce-checkout-payment .private-captcha {
                margin: 1rem 0;
            }
        ';

		Assets::enqueue( 'private-captcha-widget', $woo_custom_js, $woo_custom_css, '.wc-block-components-checkout-place-order-button, input[type=\"submit\"], button[type=\"submit\"]' );
	}
}
