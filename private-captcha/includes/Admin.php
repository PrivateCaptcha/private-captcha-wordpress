<?php
/**
 * Admin interface functionality for Private Captcha WordPress plugin.
 *
 * @package PrivateCaptchaWP
 */

declare(strict_types=1);

namespace PrivateCaptchaWP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use PrivateCaptcha\Exceptions\PrivateCaptchaException;
use PrivateCaptchaWP\Integrations\IntegrationInterface;
use PrivateCaptchaWP\Integrations\WooCommerce;

/**
 * Admin interface class
 */
class Admin {

	/**
	 * Reference to the Private Captcha client instance.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Reference to the Integrations instance.
	 *
	 * @var Integrations
	 */
	private Integrations $integrations;
	/**
	 * Constructor to initialize admin hooks.
	 *
	 * @param Client       $client Private Captcha client instance.
	 * @param Integrations $integrations Form integrations manager.
	 */
	public function __construct( Client $client, Integrations $integrations ) {
		$this->client       = $client;
		$this->integrations = $integrations;

		new ReviewNotice( $integrations );

		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'admin_init' ) );
		add_action( 'admin_notices', array( $this, 'show_configuration_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
	}

	/**
	 * Enqueue admin scripts and styles.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public function enqueue_admin_scripts( string $hook_suffix ): void {
		// The hook_suffix for our page is settings_page_private-captcha.
		if ( 'settings_page_private-captcha' !== $hook_suffix ) {
			return;
		}

		$css = '
            #private_captcha_advanced { margin-top: 20px; border-top: 1px solid #ddd; padding-top: 20px; }
            .required { color: #d63638; }
            .private-captcha-integration-unavailable-row { display: none; }
            .private-captcha-reset-button {
                background-color: #d63638 !important;
                border-color: #d63638 !important;
                color: #fff !important;
            }
            .private-captcha-reset-button:hover,
            .private-captcha-reset-button:focus {
                background-color: #b32d2e !important;
                border-color: #b32d2e !important;
                color: #fff !important;
            }
		';
		wp_register_style( 'private-captcha-admin-inline', false, array(), PRIVATE_CAPTCHA_VERSION );
		wp_enqueue_style( 'private-captcha-admin-inline' );
		wp_add_inline_style( 'private-captcha-admin-inline', trim( $css ) );

		$js = '
		(function() {
            function setupAdminPrivateCaptcha() {
                var resetButton = document.querySelector(".private-captcha-reset-button");
                if (resetButton) {
                    resetButton.addEventListener("click", function(event) {
                        if (!confirm("' . esc_js( __( 'Are you sure you want to reset all Private Captcha settings? This action cannot be undone.', 'private-captcha' ) ) . '")) {
                            event.preventDefault();
                        }
                    });
                }

                var toggleBtn = document.getElementById("private-captcha-toggle-integrations");
                if (toggleBtn) {
                    toggleBtn.addEventListener("click", function(e) {
                        e.preventDefault();
                        var rows = document.querySelectorAll(".private-captcha-integration-unavailable-row");
                        var isExpanded = toggleBtn.getAttribute("data-expanded") === "true";

                        for (var i = 0; i < rows.length; i++) {
                            rows[i].style.display = isExpanded ? "none" : "table-row";
                        }

                        toggleBtn.setAttribute("data-expanded", isExpanded ? "false" : "true");
                        toggleBtn.textContent = isExpanded ? toggleBtn.getAttribute("data-show-text") : toggleBtn.getAttribute("data-hide-text");
                    });
                }
            }

            if (document.readyState === "loading") {
                document.addEventListener("DOMContentLoaded", setupAdminPrivateCaptcha);
            } else {
                setupAdminPrivateCaptcha();
            }
		})();
		';
		wp_add_inline_script( 'common', trim( $js ) );
	}

	/**
	 * Add admin menu page.
	 */
	public function add_admin_menu(): void {
		add_options_page(
			__( 'Private Captcha Settings', 'private-captcha' ),
			__( 'Private Captcha', 'private-captcha' ),
			'manage_options',
			'private-captcha',
			array( $this, 'settings_page' )
		);
	}

	/**
	 * Initialize admin settings.
	 */
	public function admin_init(): void {
		register_setting(
			'private_captcha_settings_group',
			'private_captcha_settings',
			array( $this, 'validate_settings' )
		);

		add_settings_section(
			'private_captcha_account',
			__( 'Account', 'private-captcha' ),
			array( $this, 'required_section_callback' ),
			'private-captcha'
		);

		add_settings_field(
			'api_key',
			__( 'API Key', 'private-captcha' ) . ' <span class="required">*</span>',
			array( $this, 'api_key_callback' ),
			'private-captcha',
			'private_captcha_account'
		);

		add_settings_field(
			'sitekey',
			__( 'Site Key', 'private-captcha' ) . ' <span class="required">*</span>',
			array( $this, 'sitekey_callback' ),
			'private-captcha',
			'private_captcha_account'
		);

		add_settings_section(
			'private_captcha_forms',
			__( 'Integrations', 'private-captcha' ),
			array( $this, 'forms_section_callback' ),
			'private-captcha'
		);

		// Add dynamic integration fields for all integrations.
		$all_integrations = $this->integrations->get_all_integrations();

		foreach ( $all_integrations as $integration ) {
			$fields = $integration->get_settings_fields();
			foreach ( $fields as $field ) {
				$args = array(
					'integration' => $integration,
					'field'       => $field,
				);

				if ( ! $integration->is_available() ) {
					$args['class'] = 'private-captcha-integration-unavailable-row';
				}

				add_settings_field(
					$field->get_setting_name(),
					$field->get_label(),
					array( $this, 'integration_field_callback' ),
					'private-captcha',
					'private_captcha_forms',
					$args
				);
			}
		}

		add_settings_section(
			'private_captcha_widget',
			__( 'Widget', 'private-captcha' ),
			array( $this, 'widget_section_callback' ),
			'private-captcha'
		);

		add_settings_field(
			'theme',
			__( 'Theme', 'private-captcha' ),
			array( $this, 'theme_callback' ),
			'private-captcha',
			'private_captcha_widget'
		);

		add_settings_field(
			'language',
			__( 'Language', 'private-captcha' ),
			array( $this, 'language_callback' ),
			'private-captcha',
			'private_captcha_widget'
		);

		add_settings_field(
			'start_mode',
			__( 'Start Mode', 'private-captcha' ),
			array( $this, 'start_mode_callback' ),
			'private-captcha',
			'private_captcha_widget'
		);

		add_settings_section(
			'private_captcha_advanced',
			__( 'Advanced', 'private-captcha' ),
			array( $this, 'advanced_section_callback' ),
			'private-captcha'
		);

		add_settings_field(
			'eu_isolation',
			__( 'EU Isolation', 'private-captcha' ),
			array( $this, 'eu_isolation_callback' ),
			'private-captcha',
			'private_captcha_advanced'
		);

		add_settings_field(
			'custom_domain',
			__( 'Custom Domain', 'private-captcha' ),
			array( $this, 'custom_domain_callback' ),
			'private-captcha',
			'private_captcha_advanced'
		);

		add_settings_field(
			'debug_mode',
			__( 'Debug Mode', 'private-captcha' ),
			array( $this, 'debug_mode_callback' ),
			'private-captcha',
			'private_captcha_advanced'
		);

		add_settings_field(
			'script',
			__( 'Script', 'private-captcha' ),
			array( $this, 'script_callback' ),
			'private-captcha',
			'private_captcha_advanced',
			array( 'label_for' => 'script' )
		);

		add_settings_field(
			'custom_styles',
			__( 'Custom Styles', 'private-captcha' ),
			array( $this, 'custom_styles_callback' ),
			'private-captcha',
			'private_captcha_advanced'
		);

		if ( $this->is_woocommerce_available() ) {
			add_settings_field(
				'woocommerce_skip_stripe_express_checkout',
				__( 'WooCommerce Stripe Express Checkout', 'private-captcha' ),
				array( $this, 'woocommerce_skip_stripe_express_checkout_callback' ),
				'private-captcha',
				'private_captcha_advanced'
			);
		}

		add_settings_field(
			'reset_settings',
			__( 'Reset Settings', 'private-captcha' ),
			array( $this, 'reset_settings_callback' ),
			'private-captcha',
			'private_captcha_advanced'
		);
	}

	/**
	 * Render settings page.
	 */
	public function settings_page(): void {
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<p>
				<?php
				printf(
					wp_kses(
						// translators: %1$s is the documentation URL, %2$s is the support URL.
						__(
							'Need help? Check out our <a href="%1$s" target="_blank">documentation</a> or <a href="%2$s" target="_blank">contact support</a>.',
							'private-captcha'
						),
						array(
							'a' => array(
								'href'   => array(),
								'target' => array(),
							),
						)
					),
					'https://docs.privatecaptcha.com/docs/integrations/wordpress/',
					'https://portal.privatecaptcha.com/support'
				);
				?>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'private_captcha_settings_group' ); ?>

				<?php $this->render_settings_sections( array( 'private_captcha_account', 'private_captcha_forms' ) ); ?>
				<?php submit_button(); ?>

				<hr style="margin: 2rem 0; border: none; border-top: 1px solid #ddd;">
				<?php $this->render_settings_sections( array( 'private_captcha_widget', 'private_captcha_advanced' ) ); ?>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render required section callback.
	 */
	public function required_section_callback(): void {
		echo '<p>' . sprintf(
			// translators: %s is a link to create an account.
			esc_html__( "Don't have an account yet? %s to get started.", 'private-captcha' ),
			'<a href="https://portal.privatecaptcha.com/signup" target="_blank">' . esc_html__( 'Create one here', 'private-captcha' ) . '</a>'
		) .
		'</p>';
	}

	/**
	 * Render widget section callback.
	 */
	public function widget_section_callback(): void {
		echo '<p>' . esc_html__( 'Customize the appearance and behavior of the captcha widget.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render forms section callback.
	 */
	public function forms_section_callback(): void {
		echo '<p>' . esc_html__( 'Choose which forms should include Private Captcha protection.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render advanced section callback.
	 */
	public function advanced_section_callback(): void {
		echo '<p>' . esc_html__( 'Advanced configuration options. Not recommended to change by default.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Check WooCommerce availability using the integration's activation check.
	 *
	 * @return bool True when WooCommerce is active.
	 */
	private function is_woocommerce_available(): bool {
		foreach ( $this->integrations->get_all_integrations() as $integration ) {
			if ( $integration instanceof WooCommerce ) {
				return $integration->is_available();
			}
		}

		return false;
	}

	/**
	 * Check whether the WooCommerce Stripe Gateway supports the express-checkout
	 * exemption (helper class and method present, i.e. Stripe Gateway 9.6.0+).
	 *
	 * @return bool True when the Stripe gateway supports the express-checkout context check.
	 */
	private function is_stripe_express_checkout_supported(): bool {
		foreach ( $this->integrations->get_all_integrations() as $integration ) {
			if ( $integration instanceof WooCommerce ) {
				return $integration->is_stripe_express_checkout_supported();
			}
		}

		return false;
	}

	/**
	 * Sanitize the Stripe express checkout skip option.
	 *
	 * When WooCommerce is unavailable, preserve the previously stored value. When the
	 * option is being enabled but the Stripe gateway does not support the
	 * express-checkout context check (gateway missing or older than 9.6.0), force the
	 * value to false and emit a settings warning so the merchant understands the option
	 * is inactive until the gateway is installed or updated, rather than saving a
	 * silent no-op.
	 *
	 * @param array<string, mixed> $input The raw submitted settings input.
	 * @return bool The sanitized boolean value for the option.
	 */
	private function sanitize_stripe_express_checkout_skip( array $input ): bool {
		if ( ! $this->is_woocommerce_available() ) {
			return Settings::is_stripe_express_checkout_skip_enabled();
		}

		$enabled = '1' === ( $input['woocommerce_skip_stripe_express_checkout'] ?? null );

		if ( $enabled && ! $this->is_stripe_express_checkout_supported() ) {
			add_settings_error(
				'private_captcha_settings',
				'stripe_express_checkout_unsupported',
				sprintf(
					// translators: %s is a link to the WooCommerce Stripe Gateway plugin.
					__(
						'The WooCommerce Stripe Express Checkout option was not enabled because the %s is not installed or is older than version 9.6.0. Please install or update the gateway, then re-enable the option.',
						'private-captcha'
					),
					'<a href="https://wordpress.org/plugins/woocommerce-gateway-stripe/" target="_blank">' . __( 'WooCommerce Stripe Gateway', 'private-captcha' ) . '</a>'
				),
				'warning'
			);

			return false;
		}

		return $enabled;
	}

	/**
	 * Render API key field.
	 */
	public function api_key_callback(): void {
		$value = Settings::get_api_key();
		echo '<input type="password" id="api_key" name="private_captcha_settings[api_key]" value="' . esc_attr( $value ) . '" size="50" required />';
		echo '<p class="description">' .
			sprintf(
				// translators: %s is a link to account settings.
				esc_html__( 'Your Private Captcha API key, created in the %s.', 'private-captcha' ),
				'<a href="https://portal.privatecaptcha.com/settings?tab=apikeys" target="_blank">' . esc_html__( 'account settings', 'private-captcha' ) . '</a>'
			) .
		'</p>';
	}

	/**
	 * Render sitekey field.
	 */
	public function sitekey_callback(): void {
		$value = Settings::get_sitekey();
		echo '<input type="text" id="sitekey" name="private_captcha_settings[sitekey]" value="' . esc_attr( $value ) . '" size="32" placeholder="aaaaaaaabbbbccccddddeeeeeeeeeeee" required />';
		echo '<p class="description">' . esc_html__( 'Your Private Captcha property site key.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render EU isolation field.
	 */
	public function eu_isolation_callback(): void {
		$value = Settings::is_eu_isolation_enabled();
		echo '<input type="checkbox" id="eu_isolation" name="private_captcha_settings[eu_isolation]" value="1"' . checked( $value, true, false ) . ' />';
		echo '<label for="eu_isolation">' . esc_html__( 'Use EU-only endpoints 🇪🇺', 'private-captcha' ) . '</label>';
		echo '<p class="description">' .
			sprintf(
				// translators: %s is a link to EU-only endpoints documentation.
				esc_html__( 'Enable to use %s for GDPR compliance. Ignored if custom domain is set.', 'private-captcha' ),
				'<a href="https://docs.privatecaptcha.com/docs/reference/eu-isolation/" target="_blank">' . esc_html__( 'EU-only endpoints', 'private-captcha' ) . '</a>'
			) .
		'</p>';
	}

	/**
	 * Render custom domain field.
	 */
	public function custom_domain_callback(): void {
		$value = Settings::get_custom_domain();
		echo '<input type="text" id="custom_domain" name="private_captcha_settings[custom_domain]" value="' . esc_attr( $value ) . '" size="50" placeholder="privatecaptcha.com" />';
		echo '<p class="description">' . esc_html__( 'Custom root domain for Private Captcha API endpoints. Leave empty to use privatecaptcha.com.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render theme field.
	 */
	public function theme_callback(): void {
		$value   = Settings::get_theme();
		$options = array(
			'light' => esc_html__( 'Light', 'private-captcha' ),
			'dark'  => esc_html__( 'Dark', 'private-captcha' ),
			'auto'  => esc_html__( 'Auto', 'private-captcha' ),
		);

		echo '<select id="theme" name="private_captcha_settings[theme]">';
		foreach ( $options as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}


	/**
	 * Render language field.
	 */
	public function language_callback(): void {
		$value   = Settings::get_language();
		$options = array(
			'auto' => esc_html__( 'Auto', 'private-captcha' ),
			'en'   => esc_html__( 'English', 'private-captcha' ),
			'de'   => esc_html__( 'Deutsch', 'private-captcha' ),
			'es'   => esc_html__( 'Español', 'private-captcha' ),
			'fr'   => esc_html__( 'Français', 'private-captcha' ),
			'it'   => esc_html__( 'Italiano', 'private-captcha' ),
			'nl'   => esc_html__( 'Nederlands', 'private-captcha' ),
			'sv'   => esc_html__( 'Svenska', 'private-captcha' ),
			'no'   => esc_html__( 'Norsk', 'private-captcha' ),
			'pl'   => esc_html__( 'Polski', 'private-captcha' ),
			'fi'   => esc_html__( 'Suomi', 'private-captcha' ),
			'et'   => esc_html__( 'Eesti', 'private-captcha' ),
			'uk'   => esc_html__( 'Українська', 'private-captcha' ),
			'tr'   => esc_html__( 'Türkçe', 'private-captcha' ),
		);

		echo '<select id="language" name="private_captcha_settings[language]">';
		foreach ( $options as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Language for the captcha widget interface.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render start mode field.
	 */
	public function start_mode_callback(): void {
		$value   = Settings::get_start_mode();
		$options = array(
			'auto'  => esc_html__( 'Auto', 'private-captcha' ),
			'click' => esc_html__( 'On click', 'private-captcha' ),
			'load'  => esc_html__( 'On load', 'private-captcha' ),
		);

		echo '<select id="start_mode" name="private_captcha_settings[start_mode]">';
		foreach ( $options as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'When to start the captcha challenge. "Auto" starts when user starts filling in the form.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render debug mode field.
	 */
	public function debug_mode_callback(): void {
		$value = Settings::is_debug_enabled();
		echo '<input type="checkbox" id="debug_mode" name="private_captcha_settings[debug_mode]" value="1"' . checked( $value, true, false ) . ' />';
		echo '<label for="debug_mode">' . esc_html__( 'Enable debug mode', 'private-captcha' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Captcha widget prints verbose logs to browser console to help with debugging.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render script field.
	 */
	public function script_callback(): void {
		$value   = Settings::get_script();
		$options = array(
			'default'  => esc_html__( 'Default', 'private-captcha' ),
			'extended' => esc_html__( 'Extended (experimental)', 'private-captcha' ),
		);

		echo '<select id="script" name="private_captcha_settings[script]" aria-describedby="script_description">';
		foreach ( $options as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p id="script_description" class="description">' . esc_html__( 'Extended script adds support for memory-hard challenges (has to be enabled in the Private Captcha portal).', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render custom styles field.
	 */
	public function custom_styles_callback(): void {
		$value = Settings::get_custom_styles();
		echo '<textarea id="custom_styles" name="private_captcha_settings[custom_styles]" style="font-family: monospace;" cols="60" rows="3" placeholder="--border-radius: 0.25rem;">' . esc_textarea( $value ) . '</textarea>';
		echo '<p class="description">' .
			sprintf(
				// translators: %s is a link to custom CSS styles documentation.
				esc_html__( '%s for the captcha widget. Leave empty to use default styles.', 'private-captcha' ),
				'<a href="https://docs.privatecaptcha.com/docs/reference/widget-options/#data-styles" target="_blank">' . esc_html__( 'Custom CSS styles', 'private-captcha' ) . '</a>'
			) .
		'</p>';
	}

	/**
	 * Render the Stripe express checkout compatibility setting.
	 *
	 * The exemption relies on `WC_Stripe_Express_Checkout_Helper::is_express_checkout_context()`,
	 * which only exists in WooCommerce Stripe Gateway 9.6.0+. When the gateway is missing
	 * or too old, render a disabled control with a warning instead of a silent no-op checkbox.
	 */
	public function woocommerce_skip_stripe_express_checkout_callback(): void {
		if ( ! $this->is_stripe_express_checkout_supported() ) {
			echo '<input type="checkbox" id="woocommerce_skip_stripe_express_checkout" name="private_captcha_settings[woocommerce_skip_stripe_express_checkout]" value="1" disabled /> ';
			echo '<label for="woocommerce_skip_stripe_express_checkout">' . esc_html__( 'Skip captcha for express checkout via WooCommerce Stripe Gateway.', 'private-captcha' ) . '</label>';
			$warning = sprintf(
				// translators: %s is a link to the WooCommerce Stripe Gateway plugin.
				__(
					'This option requires %s version 9.6.0 or newer. Install or update the gateway to enable the Stripe express checkout exemption.',
					'private-captcha'
				),
				'<a href="https://wordpress.org/plugins/woocommerce-gateway-stripe/" target="_blank">' . esc_html__( 'WooCommerce Stripe Gateway', 'private-captcha' ) . '</a>'
			);
			echo '<p id="woocommerce_skip_stripe_express_checkout_description" class="description"><span style="color: #d63638;">' . esc_html__( 'Warning:', 'private-captcha' ) . '</span> ' . wp_kses_post( $warning ) . '</p>';
			return;
		}

		$value = Settings::is_stripe_express_checkout_skip_enabled();
		echo '<input type="checkbox" id="woocommerce_skip_stripe_express_checkout" name="private_captcha_settings[woocommerce_skip_stripe_express_checkout]" value="1" aria-describedby="woocommerce_skip_stripe_express_checkout_description"' . checked( $value, true, false ) . ' /> ';
		echo '<label for="woocommerce_skip_stripe_express_checkout">' . esc_html__( 'Skip captcha for express checkout via WooCommerce Stripe Gateway.', 'private-captcha' ) . '</label>';
		echo '<p id="woocommerce_skip_stripe_express_checkout_description" class="description">' . esc_html__( 'This reduces bot protection for Stripe express (Apple Pay, Google Pay, Amazon Pay, Link) checkout.', 'private-captcha' ) . '</p>';
	}

	/**
	 * Render integration field callback.
	 *
	 * @param array<string, mixed> $args Field arguments containing the integration instance and field.
	 */
	public function integration_field_callback( array $args ): void {
		if ( ! isset( $args['integration'] ) || ! $args['integration'] instanceof IntegrationInterface ) {
			return;
		}

		if ( ! isset( $args['field'] ) ) {
			return;
		}

		$integration = $args['integration'];
		$field       = $args['field'];

		if ( ! $field instanceof \PrivateCaptchaWP\SettingsField ) {
			return;
		}

		$field_name   = $field->get_setting_name();
		$is_enabled   = $field->is_enabled();
		$is_available = $integration->is_available();

		$disabled_attr = $is_available ? '' : ' disabled';
		$checked_attr  = $is_enabled ? checked( $is_enabled, true, false ) : '';

		echo '<input type="checkbox" id="' . esc_attr( $field_name ) . '" name="private_captcha_settings[' . esc_attr( $field_name ) . ']" value="1"' . esc_html( $checked_attr ) . esc_html( $disabled_attr ) . ' />';
		echo '<label for="' . esc_attr( $field_name ) . '">' . esc_html( $field->get_checkbox_text() ) . '</label>';

		// Get plugin URL and name from integration.
		$plugin_url  = $integration->get_plugin_url();
		$plugin_name = $integration->get_plugin_name();

		if ( $is_enabled && ! $is_available ) {
			// Show warning only if setting is enabled but plugin is not available.
			$warning_text = sprintf(
				// translators: %s is the plugin name with link.
				esc_html__( '%s is not installed or activated.', 'private-captcha' ),
				'<a href="' . esc_url( $plugin_url ) . '" target="_blank">' . esc_html( $plugin_name ) . '</a>'
			);
			echo '<p class="description"><span style="color: #d63638;">' . esc_html__( 'Warning:', 'private-captcha' ) . '</span> ' . wp_kses_post( $warning_text ) . '</p>';
		} elseif ( ! $is_available && ! empty( $plugin_url ) && ! empty( $plugin_name ) ) {
				// Plugin not available - show "Requires plugin_name" with link.
				$description = sprintf(
					// translators: %s is the plugin name with link.
					esc_html__( 'Requires %s plugin.', 'private-captcha' ),
					'<a href="' . esc_url( $plugin_url ) . '" target="_blank">' . esc_html( $plugin_name ) . '</a>'
				);
				echo '<p class="description">' . wp_kses_post( $description ) . '</p>';
		} elseif ( $field->has_description() ) {
			// Plugin available or no plugin URL - show standard description.
			echo '<p class="description">' . wp_kses_post( $field->get_description() ) . '</p>';
		}
	}

	/**
	 * Render reset settings field.
	 */
	public function reset_settings_callback(): void {
		echo '<input type="submit" name="private_captcha_reset" value="' . esc_attr__( 'Reset All Settings', 'private-captcha' ) . '" class="button button-secondary private-captcha-reset-button" formnovalidate />';
		echo '<p class="description" style="color: #d63638;">' . wp_kses( __( '<strong>Warning:</strong> This will reset your Private Captcha configuration to default values.', 'private-captcha' ), array( 'strong' => array() ) ) . '</p>';
	}

	/**
	 * Validate and sanitize settings input.
	 *
	 * @param array<string, mixed> $input The input data to validate.
	 * @return array<string, mixed> The validated and sanitized settings.
	 */
	public function validate_settings( array $input ): array {
		if ( isset( $_POST['private_captcha_reset'] ) ) {
			// Verify nonce for reset action.
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'private_captcha_settings_group-options' ) ) {
				wp_die( esc_html__( 'Security check failed.', 'private-captcha' ) );
			}

			delete_option( 'private_captcha_settings' );

			$this->client->reset();

			return Settings::get_default_settings();
		}

		$sanitized = array();

		$sanitized['api_key'] = sanitize_text_field( $input['api_key'] ?? '' );
		$sanitized['sitekey'] = sanitize_text_field( $input['sitekey'] ?? '' );

		$custom_domain = sanitize_text_field( $input['custom_domain'] ?? '' );

		if ( 0 === strpos( $custom_domain, 'https://' ) ) {
			$custom_domain = substr( $custom_domain, 8 );
		} elseif ( 0 === strpos( $custom_domain, 'http://' ) ) {
			$custom_domain = substr( $custom_domain, 7 );
		}

		// Remove well-known Private Captcha prefixes (assumed possible user error?).
		if ( 0 === strpos( $custom_domain, 'api.' ) ) {
			$custom_domain = substr( $custom_domain, 4 );
		} elseif ( 0 === strpos( $custom_domain, 'cdn.' ) ) {
			$custom_domain = substr( $custom_domain, 4 );
		} elseif ( 0 === strpos( $custom_domain, 'portal.' ) ) {
			$custom_domain = substr( $custom_domain, 7 );
		}

		$custom_domain              = rtrim( ltrim( $custom_domain ), '/' );
		$sanitized['custom_domain'] = $custom_domain;

		$sanitized['eu_isolation'] = isset( $input['eu_isolation'] ) && '1' === $input['eu_isolation'];

		$valid_themes       = array( 'light', 'dark', 'auto' );
		$sanitized['theme'] = in_array( $input['theme'] ?? '', $valid_themes, true ) ? $input['theme'] : 'light';

		$valid_languages       = array( 'auto', 'en', 'de', 'es', 'fr', 'it', 'nl', 'sv', 'no', 'pl', 'fi', 'et', 'uk', 'tr' );
		$sanitized['language'] = in_array( $input['language'] ?? '', $valid_languages, true ) ? $input['language'] : 'auto';

		$valid_start_modes       = array( 'auto', 'click', 'load' );
		$sanitized['start_mode'] = in_array( $input['start_mode'] ?? '', $valid_start_modes, true ) ? $input['start_mode'] : 'auto';

		$custom_styles = sanitize_textarea_field( $input['custom_styles'] ?? '' );
		if ( ! empty( $custom_styles ) ) {
			$custom_styles = str_replace( array( "\r", "\n", "\t" ), ' ', $custom_styles );
			// Collapse multiple consecutive spaces into single spaces.
			while ( false !== strpos( $custom_styles, '  ' ) ) {
				$custom_styles = str_replace( '  ', ' ', $custom_styles );
			}
			$custom_styles = trim( $custom_styles );
		}
		$sanitized['custom_styles'] = $custom_styles;

		$sanitized['debug_mode'] = isset( $input['debug_mode'] ) && '1' === $input['debug_mode'];

		$sanitized['woocommerce_skip_stripe_express_checkout'] = $this->sanitize_stripe_express_checkout_skip( $input );

		$valid_scripts       = array( 'default', 'extended' );
		$sanitized['script'] = in_array( $input['script'] ?? '', $valid_scripts, true ) ? $input['script'] : 'default';

		// Get old settings to preserve values for disabled (unavailable) integrations.
		$old_settings = Settings::get_all_settings();

		$any_form_integration    = false;
		$any_available_enabled   = false;
		$any_unavailable_enabled = false;
		foreach ( $this->integrations->get_all_integrations() as $integration ) {
			$fields = $integration->get_settings_fields();
			foreach ( $fields as $field ) {
				$field_name = $field->get_setting_name();

				// If integration is not available, preserve the old value (don't change it).
				if ( ! $integration->is_available() ) {
					$sanitized[ $field_name ] = $old_settings[ $field_name ] ?? false;
				} else {
					// Integration is available, so process the checkbox normally.
					$sanitized[ $field_name ] = isset( $input[ $field_name ] ) && '1' === $input[ $field_name ];
				}

				if ( ! $any_form_integration && $sanitized[ $field_name ] ) {
					$any_form_integration = true;
				}

				if ( $sanitized[ $field_name ] ) {
					if ( $integration->is_available() ) {
						$any_available_enabled = true;
					} else {
						$any_unavailable_enabled = true;
					}
				}
			}
		}

		if ( empty( $sanitized['api_key'] ) ) {
			add_settings_error(
				'private_captcha_settings',
				'api_key_required',
				__( 'API Key is required.', 'private-captcha' ),
				'error'
			);
		}

		if ( empty( $sanitized['sitekey'] ) ) {
			add_settings_error(
				'private_captcha_settings',
				'sitekey_required',
				__( 'Site Key is required.', 'private-captcha' ),
				'error'
			);
		}

		// Warning for stub/test sitekey.
		if ( 'aaaaaaaabbbbccccddddeeeeeeeeeeee' === $sanitized['sitekey'] ) {
			add_settings_error(
				'private_captcha_settings',
				'stub_sitekey_warning',
				sprintf(
					// translators: %s is a link to the Private Captcha portal.
					__( 'Demo site key is active. For live sites, please use a real site key from %s.', 'private-captcha' ),
					'<a href="https://portal.privatecaptcha.com" target="_blank">Private Captcha portal</a>'
				),
				'warning'
			);
		}

		$settings_valid = false;

		// Test settings if API key and sitekey are provided.
		$last_error = null;
		if ( ! empty( $sanitized['api_key'] ) && ! empty( $sanitized['sitekey'] ) ) {
			try {
				$client        = new Client();
				$api_key       = (string) $sanitized['api_key'];
				$custom_domain = (string) $sanitized['custom_domain'];
				$eu_isolation  = (bool) $sanitized['eu_isolation'];
				$client->update( $api_key, $custom_domain, $eu_isolation );
				$settings_valid = $client->test_current_settings();
				$last_error     = $client->get_last_error();
			} catch ( PrivateCaptchaException $e ) {
				$last_error = $e->getMessage();
				wp_debug_log( 'Private Captcha settings test error: ' . $e->getMessage() );
			}

			if ( ! $settings_valid ) {
				if ( $last_error && ! $sanitized['debug_mode'] ) {
					$error_msg = sprintf(
						/* translators: %s is the error tooltip for the failed test. */
						__( 'Private Captcha settings test <span style="border-bottom: 1px dotted currentColor; cursor: help;" title="%s">failed</span>.', 'private-captcha' ),
						esc_attr( $last_error )
					);
				} else {
					$error_msg = __( 'Private Captcha settings test failed.', 'private-captcha' );
				}

				$error_msg .= ' ' . __( 'Please verify your API Key, Site Key, and domain settings.', 'private-captcha' );

				if ( $any_available_enabled ) {
					$error_msg .= ' ' . __( 'Form integrations have been disabled to prevent lockout.', 'private-captcha' );
				}

				if ( $any_unavailable_enabled ) {
					$error_msg .= ' ' . __( 'Some enabled form integrations could not be disabled because their plugin is not currently active. Re-save your settings after correcting your credentials to prevent lockout.', 'private-captcha' );
				}

				add_settings_error(
					'private_captcha_settings',
					'settings_test_failed',
					$error_msg,
					'error'
				);

				if ( $last_error && $sanitized['debug_mode'] ) {
					// Separate error message when debug mode is enabled.
					add_settings_error(
						'private_captcha_settings',
						'settings_test_failed_debug',
						/* translators: %s is the error tooltip for the failed test. */
						sprintf( __( 'Private Captcha error details: %s', 'private-captcha' ), esc_html( $last_error ) ),
						'warning'
					);
				}
			}
		}

		// Disable form integrations to prevent lockout.
		if ( ! $settings_valid && $any_form_integration ) {
			foreach ( $this->integrations->get_all_integrations() as $integration ) {
				if ( ! $integration->is_available() ) {
					continue;
				}
				$fields = $integration->get_settings_fields();
				foreach ( $fields as $field ) {
					$sanitized[ $field->get_setting_name() ] = false;
				}
			}
		}

		// Recreate the client AFTER settings are saved to the database.
		add_action( 'update_option_private_captcha_settings', array( $this, 'recreate_client_after_settings_update' ) );

		return $sanitized;
	}

	/**
	 * Recreate the client after settings have been updated.
	 * This is called by the update_option_private_captcha_settings hook.
	 */
	public function recreate_client_after_settings_update(): void {
		if ( Settings::is_configured() ) {
			$this->client->update(
				Settings::get_api_key(),
				Settings::get_custom_domain(),
				Settings::is_eu_isolation_enabled()
			);
			$this->integrations->init();
		} else {
			$this->client->reset();
		}
	}

	/**
	 * Show admin notice when plugin is not configured.
	 */
	public function show_configuration_notice(): void {
		$screen = get_current_screen();
		if ( $screen && 'settings_page_private-captcha' === $screen->base ) {
			return;
		}

		if ( Settings::is_configured() ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings_url = admin_url( 'options-general.php?page=private-captcha' );

		echo '<div class="notice notice-warning is-dismissible">';
		echo '<p>';
		printf(
			wp_kses(
				// translators: %s is the URL to the settings page.
				__( '<strong>Private Captcha</strong> is installed but <strong>not configured</strong>. Please <a href="%s">configure your API Key and Site Key</a> to start protecting your forms.', 'private-captcha' ),
				array(
					'strong' => array(),
					'a'      => array(
						'href' => array(),
					),
				)
			),
			esc_url( $settings_url )
		);
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Render a specific settings section
	 *
	 * @param string $section_id The section ID to render.
	 */
	private function render_settings_section( string $section_id ): void {
		global $wp_settings_sections, $wp_settings_fields;

		if ( ! isset( $wp_settings_sections['private-captcha'][ $section_id ] ) ) {
			return;
		}

		$section = $wp_settings_sections['private-captcha'][ $section_id ];

		if ( $section['title'] ) {
			echo '<h2>' . esc_html( $section['title'] ) . "</h2>\n";
		}

		if ( $section['callback'] ) {
			call_user_func( $section['callback'], $section );
		}

		if ( isset( $wp_settings_fields['private-captcha'][ $section_id ] ) ) {
			echo '<table class="form-table" role="presentation">';
			do_settings_fields( 'private-captcha', $section_id );
			echo '</table>';
		}

		if ( 'private_captcha_forms' === $section_id ) {
			$all_integrations   = $this->integrations->get_all_integrations();
			$total_integrations = count( $all_integrations );
			$unavailable_count  = 0;

			foreach ( $all_integrations as $integration ) {
				if ( ! $integration->is_available() ) {
					++$unavailable_count;
				}
			}

			if ( $unavailable_count > 0 ) {
				/* translators: Number of hidden integrations. 1. Integrations count */
				$show_text = sprintf( esc_html__( 'Show all (%d)', 'private-captcha' ), $total_integrations );
				$hide_text = esc_html__( 'Hide unavailable', 'private-captcha' );
				echo '<p><button type="button" class="button button-secondary" id="private-captcha-toggle-integrations" data-expanded="false" data-show-text="' . esc_attr( $show_text ) . '" data-hide-text="' . esc_attr( $hide_text ) . '">' . esc_html( $show_text ) . '</button></p>';
			}
		}
	}

	/**
	 * Render multiple settings sections
	 *
	 * @param array<string> $section_ids Array of section IDs to render.
	 */
	private function render_settings_sections( array $section_ids ): void {
		foreach ( $section_ids as $section_id ) {
			$this->render_settings_section( $section_id );
		}
	}
}
