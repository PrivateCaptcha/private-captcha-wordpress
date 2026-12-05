<?php
/**
 * Contact Form 7 integration for Private Captcha WordPress plugin.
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

/**
 * Contact Form 7 integration class
 */
class ContactForm7 extends AbstractIntegration {

	/**
	 * Contact Form 7 settings field.
	 *
	 * @var SettingsField
	 */
	private SettingsField $cf7_field;

	/**
	 * Data name for the captcha field.
	 */
	private const CF7_FIELD_NAME = 'cf7-private-captcha';

	/**
	 * Regex matching the opening of an HTML submit button: an <input> or <button> start tag, captured from "<" up to
	 * and including its type attribute with the value "submit".
	 *
	 * The pattern tolerates the markup variants that Contact Form 7 preserves verbatim from a hand-written form
	 * template: multiline start tags (the `s` modifier lets `.` cross newlines and the tempered token never leaves the
	 * start tag), spaces around "=" (`type\s*=\s*`), and quoted OR unquoted attribute values. The tempered token is
	 * quote-aware (`"[^"]*"|'[^']*'` consumed as a unit before the `(?!["'>]).` fallback) so a ">" that appears inside a
	 * quoted attribute such as `title="Next >"` does not end the start tag prematurely. Excluding `"` and `'` from
	 * the fallback also makes the alternatives non-overlapping, so scanning many quoted attributes cannot exhaust
	 * PHP's backtrack limit. The negative lookahead keeps the historical guard added for attributes such as
	 * `data-puzzle-type="submit"` by refusing a match that is followed by another standalone `type=` attribute, so
	 * the LAST real submit type is the one that matches.
	 */
	private const SUBMIT_BUTTON_REGEX = '/(<(?:input|button)\b(?:(?:"[^"]*"|\'[^\']*\'|(?!["\'>]).))*?type\s*=\s*(?:"submit"|\'submit\'|submit\b))(?![^>]*\stype\s*=\s*)/is';

	/**
	 * Constructor to initialize the integration.
	 *
	 * @param \PrivateCaptchaWP\Client $client The Private Captcha client instance.
	 */
	public function __construct( \PrivateCaptchaWP\Client $client ) {
		parent::__construct( $client );

		$this->plugin_url  = 'https://wordpress.org/plugins/contact-form-7/';
		$this->plugin_name = 'Contact Form 7';

		$this->cf7_field = new SettingsField(
			'contactform7_enable',
			'Contact Form 7 plugin',
			'Protect Contact Form 7 submissions from spam.',
			'Add captcha to forms created with Contact Form 7 plugin'
		);
	}

	/**
	 * Get all settings fields for this integration.
	 *
	 * @return array<\PrivateCaptchaWP\SettingsField> Array of SettingsField instances.
	 */
	public function get_settings_fields(): array {
		return array(
			$this->cf7_field,
		);
	}

	/**
	 * Check if Contact Form 7 plugin is active.
	 *
	 * @return bool True if Contact Form 7 is active.
	 */
	public function is_available(): bool {
		return is_plugin_active( 'contact-form-7/wp-contact-form-7.php' );
	}

	/**
	 * Check if Contact Form 7 integration is enabled.
	 *
	 * @return bool True if Contact Form 7 integration is enabled.
	 */
	public function is_enabled(): bool {
		return $this->cf7_field->is_enabled();
	}

	/**
	 * Register hooks to neutralize the [privatecaptcha] form-tag when the
	 * Contact Form 7 integration is available but not enabled.
	 *
	 * Contact Form 7 only replaces *registered* tag types; an unregistered
	 * tag such as [privatecaptcha] is left in the rendered form as literal
	 * text. Because the regular init() is gated on is_enabled(), this
	 * method keeps the wpcf7_init hook attached even while disabled so the
	 * existing disabled-branch in add_form_tag_privatecaptcha() can register
	 * the tag as an empty string and collapse any stray [privatecaptcha]
	 * (and [privatecaptcha*]) tags to nothing.
	 */
	public function register_neutralization(): void {
		add_action( 'wpcf7_init', array( $this, 'add_form_tag_privatecaptcha' ), 10, 0 );
	}

	/**
	 * Initialize Contact Form 7 integration hooks.
	 */
	public function init(): void {
		$this->write_log( 'Initializing Contact Form 7 integration' );

		// Enqueue scripts.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ), 20, 0 );

		// Add hidden field for captcha response.
		add_filter( 'wpcf7_form_hidden_fields', array( $this, 'add_hidden_fields' ), 100, 1 );

		// Register form-tag.
		add_action( 'wpcf7_init', array( $this, 'add_form_tag_privatecaptcha' ), 10, 0 );

		// Auto-inject widget if not present in form.
		add_filter( 'wpcf7_form_elements', array( $this, 'add_widget' ), 10, 1 );

		// NOTE: we don't use wpcf7_validate_{type} for our types because users
		// not always add [privatecaptcha] element (sadly) and when we just plug the widget into the form
		// there's no tag type indeed.
		add_filter( 'wpcf7_validate', array( $this, 'validate_captcha' ), 20, 2 );

		// Verify captcha solution during form processing.
		add_filter( 'wpcf7_spam', array( $this, 'verify_response_cf7' ), 9, 2 );
	}

	/**
	 * Enqueue frontend scripts for Private Captcha.
	 */
	public function enqueue_scripts(): void {
		$cf7_custom_js = '
        const events = ["wpcf7mailsent", "wpcf7invalid", "wpcf7spam", "wpcf7mailfailed", "wpcf7submit", "wpcf7reset"];
        const wpcf7Elements = document.querySelectorAll(".wpcf7");
        let anyAdded = false;

        wpcf7Elements.forEach(function(wpcf7Element) {
            anyAdded = true;
            events.forEach(function(eventName) {
                wpcf7Element.addEventListener(eventName, function(event) {
                    pcResetCaptchaWidgetWP(event.target);
                });
            });

            wpcf7Element.addEventListener("wpcf7init", function(event) {
                if (!event.target || !pcHasCaptchaWidgetWP(event.target)) return;
                const submit = event.target.querySelector(".wpcf7-submit");
                if (submit) submit.disabled = true;
            });
        });

        if (!anyAdded) {
            events.forEach(function(eventName) {
                document.addEventListener(eventName, function(event) {
                    pcResetCaptchaWidgetWP(event.target);
                });
            });
        }';

		$cf7_custom_css = '
            div[data-name="cf7-private-captcha"] .private-captcha {
                margin-bottom: 0;
            }

            div[data-name="cf7-private-captcha"] ~ input[type="submit"],
            div[data-name="cf7-private-captcha"] ~ button[type="submit"] {
                margin-top: 1rem;
            }
        ';

		Assets::enqueue( 'private-captcha-widget', $cf7_custom_js, $cf7_custom_css );
	}

	/**
	 * Add hidden form field for Private Captcha.
	 *
	 * @param array<string, mixed> $fields Existing hidden fields.
	 * @return array<string, mixed> Modified hidden fields.
	 */
	public function add_hidden_fields( array $fields ): array {
		if ( ! $this->is_enabled() ) {
			$this->write_log( 'Skipping adding hidden fields as Contact Form 7 integration is not enabled' );
			return $fields;
		}

		return array_merge(
			$fields,
			array(
				\PrivateCaptchaWP\Client::FORM_FIELD => '',
			)
		);
	}

	/**
	 * Register form-tag types for Private Captcha.
	 */
	public function add_form_tag_privatecaptcha(): void {
		$this->write_log( 'About to register [privatecaptcha] tag' );

		if ( ! $this->is_enabled() ) {
			$this->write_log( 'Skipping form tag registration as Contact Form 7 integration is not enabled' );
			if ( function_exists( 'wpcf7_add_form_tag' ) ) {
				$this->write_log( 'Registering [privatecaptcha] tag as empty string' );
				wpcf7_add_form_tag(
					array( 'privatecaptcha', 'privatecaptcha*' ),
					'__return_empty_string',
					array(
						'display-block' => true,
					)
				);
			}
			return;
		}

		if ( function_exists( 'wpcf7_add_form_tag' ) ) {
			$this->write_log( 'Registering real [privatecaptcha] tag' );
			wpcf7_add_form_tag(
				array( 'privatecaptcha', 'privatecaptcha*' ),
				array( $this, 'form_tag_handler' ),
				array(
					'display-block' => true,
					'singular'      => true,
					'theme'         => true,
				)
			);
		}
	}

	/**
	 * Get error message for the captcha field if validation failed.
	 *
	 * @return string Error message or empty string.
	 */
	private function get_error_message(): string {
		if ( ! class_exists( 'WPCF7_Submission' ) ) {
			return '';
		}

		$submission = \WPCF7_Submission::get_instance();

		if ( ! $submission ) {
			return '';
		}

		if ( ! is_object( $submission ) || ! method_exists( $submission, 'get_invalid_field' ) ) {
			return '';
		}

		$invalid_field = $submission->get_invalid_field( self::CF7_FIELD_NAME );

		return $invalid_field['reason'] ?? '';
	}

	/**
	 * The Private Captcha form-tag handler.
	 *
	 * @param mixed $tag The form tag object.
	 * @return string The widget HTML.
	 */
	public function form_tag_handler( $tag ): string {
		if ( ! $this->is_enabled() ) {
			$this->write_log( 'Skipping form tag handler as Contact Form 7 integration is not enabled' );
			return '';
		}

		// Check if theme option is specified in the form-tag.
		$theme_override = null;
		if ( is_object( $tag ) && method_exists( $tag, 'get_option' ) ) {
			$theme_option = $tag->get_option( 'theme', '(light|dark|auto)', true );
			if ( ! empty( $theme_option ) ) {
				$theme_override = $theme_option;
				$this->write_log( 'Using tag theme override:' . $theme_option );
			}
		}

		ob_start();
		Widget::render( '--border-radius: 0.25rem;', 'wpcf7-form-control', $theme_override );
		$widget = ob_get_clean();
		$widget = false !== $widget ? $widget : '';

		$error_message = $this->get_error_message();
		$not_valid_tip = $error_message ? '<span class="wpcf7-not-valid-tip" aria-hidden="true">' . esc_html( $error_message ) . '</span>' : '';

		return '<div class="wpcf7-form-control-wrap" data-name="' . self::CF7_FIELD_NAME . '">' . $widget . '</div>' .
				$not_valid_tip;
	}

	/**
	 * Prepend a Private Captcha widget to the form content if the form template
	 * does not include a Private Captcha form-tag.
	 *
	 * @param string $content The form content.
	 * @return string Modified form content.
	 */
	public function add_widget( string $content ): string {
		if ( ! $this->is_enabled() ) {
			$this->write_log( 'Skipping prepending widget as Contact Form 7 integration is not enabled' );
			return $content;
		}

		if ( ! function_exists( 'wpcf7_get_current_contact_form' ) ) {
			$this->write_log( 'wpcf7_get_current_contact_form function not found' );
			return $content;
		}

		$contact_form = wpcf7_get_current_contact_form();

		if ( ! $contact_form ) {
			$this->write_log( 'Contact Form 7 form is not valid' );
			return $content;
		}

		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'scan_form_tags' ) ) {
			return $content;
		}

		// Check if form already has a [privatecaptcha] tag.
		$tags = $contact_form->scan_form_tags(
			array(
				'type' => 'privatecaptcha',
			)
		);

		if ( ! empty( $tags ) ) {
			return $content;
		}

		// Check if form content already contains a div with class="private-captcha".
		if ( preg_match( '/<div[^>]+class=["\'][^"\']*private-captcha[^"\']*["\'][^>]*>/i', $content ) ) {
			$this->write_log( 'Contact Form 7 form already contains a div with class="private-captcha"' );
			return $content;
		}

		$this->write_log( 'Contact Form 7 form does not have [privatecaptcha] tag' );
		ob_start();
		Widget::render( '--border-radius: 0.25rem;', 'wpcf7-form-control' );
		$widget = ob_get_clean();
		$widget = false !== $widget ? $widget : '';

		$error_message = $this->get_error_message();
		$not_valid_tip = $error_message ? '<span class="wpcf7-not-valid-tip" aria-hidden="true">' . esc_html( $error_message ) . '</span>' : '';

		$widget_with_wrapper = '<div class="wpcf7-form-control-wrap" data-name="' . self::CF7_FIELD_NAME . '">' .
				$widget . '</div>' . $not_valid_tip;

		$result = preg_replace(
			self::SUBMIT_BUTTON_REGEX,
			$widget_with_wrapper . '$1',
			$content,
			1 // inject at most one widget per form.
		);

		return null !== $result ? $result : $content;
	}

	/**
	 * Get the captcha solution from POST data.
	 *
	 * @return string The captcha solution or empty string if not found.
	 */
	private function get_captcha_solution(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Contact Form 7 handles nonce verification
		$solution = isset( $_POST[ \PrivateCaptchaWP\Client::FORM_FIELD ] )
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Contact Form 7 handles nonce verification
			? sanitize_text_field( wp_unslash( $_POST[ \PrivateCaptchaWP\Client::FORM_FIELD ] ) )
			: '';

		return $solution;
	}

	/**
	 * Determine whether the given HTML content contains a submit button that add_widget() would inject the captcha
	 * widget before.
	 *
	 * @param string $content HTML content (rendered form or raw template).
	 * @return bool True if a matching submit button start tag is present.
	 */
	private function content_has_submit_button( string $content ): bool {
		return 1 === preg_match( self::SUBMIT_BUTTON_REGEX, $content );
	}

	/**
	 * Determine whether the current Contact Form 7 form is expected to render a Private Captcha widget on submission.
	 *
	 * This mirrors the injection decision made by add_widget(): a widget is present when the form has an explicit
	 * [privatecaptcha] form-tag, or when Contact Form 7's own [submit] form-tag (rendered to a single-line
	 * <input type="submit" ...> the injection regex matches), a raw HTML submit button matched by the injection
	 * regex, or a hand-embedded `<div class="private-captcha">` widget exists in the form template.
	 *
	 * Used to gate validation and spam checks so that a missed injection (for example, a future submit-button markup
	 * variant the regex does not handle yet) degrades to "captcha skipped" instead of rejecting every submission of
	 * a form the visitor cannot complete (see bug: CF7 forms can render without captcha widget but still reject all
	 * submissions).
	 *
	 * @return bool True if the form is expected to render a Private Captcha widget.
	 */
	private function form_should_have_captcha(): bool {
		if ( ! function_exists( 'wpcf7_get_current_contact_form' ) ) {
			return false;
		}

		$contact_form = wpcf7_get_current_contact_form();

		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'scan_form_tags' ) ) {
			return false;
		}

		// Explicit [privatecaptcha] form-tag (plain or required): the widget is rendered by form_tag_handler()
		// regardless of any submit button. scan_form_tags() matches `type` exactly, so it would miss the required
		// `privatecaptcha*` variant that this integration also registers; `basetype` matches both.
		$captcha_tags = $contact_form->scan_form_tags(
			array(
				'basetype' => 'privatecaptcha',
			)
		);

		if ( ! empty( $captcha_tags ) ) {
			return true;
		}

		// Contact Form 7's [submit] form-tag renders to a single-line, double-quoted <input type="submit" ...> that
		// the injection regex always matches, so auto-injection succeeds for it.
		$submit_tags = $contact_form->scan_form_tags(
			array(
				'type' => 'submit',
			)
		);

		if ( ! empty( $submit_tags ) ) {
			return true;
		}

		// A hand-written submit button authored in the form template is preserved verbatim by Contact Form 7, so
		// checking the template with the same injection regex tells us whether add_widget() would inject a widget
		// before it.
		$form_body = '';
		if ( method_exists( $contact_form, 'prop' ) ) {
			$prop      = $contact_form->prop( 'form' );
			$form_body = is_string( $prop ) ? $prop : '';
		}

		// A widget that was hand-embedded into the form template as raw HTML (rather than produced by the
		// [privatecaptcha] form-tag) is preserved verbatim by add_widget(), which detects and skips re-injection for
		// an existing `<div class="private-captcha">`. Mirror that detection here so validation and verification
		// still run when such a widget is present even if no capturable submit button is.
		if ( preg_match( '/<div[^>]+class=["\'][^"\']*private-captcha[^"\']*["\'][^>]*>/i', $form_body ) ) {
			return true;
		}

		return $this->content_has_submit_button( $form_body );
	}

	/**
	 * Validate Private Captcha solution field.
	 *
	 * @param mixed        $result Validation result object.
	 * @param array<mixed> $tags Form tag object.
	 * @return mixed Modified validation result.
	 */
	public function validate_captcha( $result, $tags ) {
		if ( ! $this->is_enabled() ) {
			$this->write_log( 'Skipping captcha validation as Contact Form 7 integration is not enabled' );
			return $result;
		}

		// Defense-in-depth: do not invalidate a submission when the form did not actually render (and could not have
		// rendered) a Private Captcha widget. This keeps a missed auto-injection (a submit button markup variant the
		// regex does not match) from bricking the form: the captcha is simply skipped instead of every submission
		// being rejected with no widget to complete.
		if ( ! $this->form_should_have_captcha() ) {
			$this->write_log( 'Skipping captcha validation as the form did not render a Private Captcha widget' );
			return $result;
		}

		$solution = $this->get_captcha_solution();

		// NOTE: we only check if solution is present here, we actually verify it in spam callback.
		if ( empty( $solution ) ) {
			$this->write_log( 'Private Captcha solution is empty' );

			$target_tag = array(
				'type' => 'privatecaptcha',
				'name' => self::CF7_FIELD_NAME,
			);

			if ( is_object( $result ) && method_exists( $result, 'invalidate' ) ) {
				$result->invalidate(
					$target_tag,
					__( 'Please complete Private Captcha.', 'private-captcha' )
				);
				$this->write_log( 'Called invalidate on result object' );
			}
		} else {
			$this->write_log( 'Private Captcha solution is present' );
		}

		return $result;
	}

	/**
	 * Verify Private Captcha token on the server side.
	 *
	 * @param bool  $spam The spam/ham status inherited from preceding callbacks.
	 * @param mixed $submission The submission object.
	 * @return bool True if the submitter is a bot, false if a human.
	 */
	public function verify_response_cf7( bool $spam, $submission ): bool {
		if ( $spam ) {
			$this->write_log( 'Skipping captcha verification as submission is already spam' );
			return $spam;
		}

		if ( ! $this->is_enabled() ) {
			$this->write_log( 'Skipping captcha verification as Contact Form 7 integration is not enabled' );
			return $spam;
		}

		if ( ! $this->client->is_available() ) {
			$this->write_log( 'Captcha service is currently unavailable for Contact Form 7' );

			if ( is_object( $submission ) && method_exists( $submission, 'add_spam_log' ) ) {
				$submission->add_spam_log(
					array(
						'agent'  => 'privatecaptcha',
						'reason' => __( 'Captcha service is currently unavailable.', 'private-captcha' ),
					)
				);
			}

			return $spam;
		}

		// Defense-in-depth: keep the spam gate consistent with validation. When the form did not render a Private
		// Captcha widget there is no solution to verify, so do not flag the submission as spam. This mirrors the
		// guard in validate_captcha() and prevents a missed auto-injection from turning into a hard spam rejection.
		if ( ! $this->form_should_have_captcha() ) {
			$this->write_log( 'Skipping captcha verification as the form did not render a Private Captcha widget' );
			return $spam;
		}

		$solution = $this->get_captcha_solution();

		if ( $this->verify_captcha_solution( $solution ) ) {
			// Human.
			$spam = false;
		} else {
			// Bot.
			$spam = true;

			if ( '' === $solution ) {
				if ( is_object( $submission ) && method_exists( $submission, 'add_spam_log' ) ) {
					$submission->add_spam_log(
						array(
							'agent'  => 'privatecaptcha',
							'reason' => __( 'Private Captcha token is empty.', 'private-captcha' ),
						)
					);
				}
			} elseif ( is_object( $submission ) && method_exists( $submission, 'add_spam_log' ) ) {
					$submission->add_spam_log(
						array(
							'agent'  => 'privatecaptcha',
							'reason' => parent::verification_error_text(),
						)
					);
			}
		}

		return $spam;
	}
}
