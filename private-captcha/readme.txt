=== Private Captcha ===
Contributors: ribtoks
Tags: captcha, security, spam, protection, private
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.49
License: MIT
License URI: https://opensource.org/licenses/MIT

Private Captcha protects your WordPress website from spam and abuse with a privacy-first, independent CAPTCHA solution made in EU.

== Description ==

Private Captcha WordPress Plugin integrates Private Captcha with your WordPress site to protect forms from spam and abuse.

**Features:**
* Protect login, registration, password reset, and comment forms
* Flexible widget configuration (theme, language, start mode)
* EU compliance with EU-only endpoints and custom domains
* WP-CLI commands for emergency management
* No tracking, privacy-focused captcha solution

**Supported Forms:**
* WordPress (Login, Registrations, Password reset, Comment forms for logged-in/guests)
* WPForms
* Contact Form 7
* Gravity Forms
* Elementor Pro
* WooCommerce (Login, Registration, Password reset, Checkout guest/logged-in)
* Fluent Forms
* Forminator
* Formidable
* Ultimate Member (Login, Registration, Password reset)
* (more forms support is currently in progress)

More forms (including popular plugins) are currently in progress of being added.


== Installation ==

1. Upload the plugin files to `/wp-content/plugins/private-captcha/` or install through WordPress admin
2. Activate the plugin through the 'Plugins' menu
3. Go to Settings → Private Captcha
4. Add your API Key and Site Key from [Private Captcha Portal](https://portal.privatecaptcha.com)
5. Enable desired form integrations
6. Customize widget appearance as needed

== External services ==

This plugin uses [Private Captcha](https://privatecaptcha.com) API to request and verify captcha challenges and their solutions, when protection is enabled on user-configured forms.

When solving of the captcha widget challenge begins, a new challenge is requested from Private Captcha API. When submitting the relevant form (e.g. Comment Form or Login Form), challenge solution is sent to Private Captcha API.

During requesting challenges or verifying solutions, no Personal Data (within meaning of Art. 4 (1) GDPR) is neither collected, nor sent. Check all relevant information in the Private Captcha's [Privacy Policy](https://privatecaptcha.com/legal/privacy/).

== Frequently Asked Questions ==

= Do I need a Private Captcha account? =

Yes, you need to create a free account at [Private Captcha Portal](https://portal.privatecaptcha.com/signup) to get your API Key and Site Key.

= What if I get locked out of my site? =

Use WP-CLI commands to recover access:
* `wp private-captcha update-api-key "your-new-key"`
* `wp private-captcha disable-login`

== Changelog ==

= 1.0.49 =
* Fix WooCommerce Stripe express checkout exemption for Amazon Pay and Link wallets

= 1.0.48 =
* Add option to exclude Google Pay and Apple Pay for WooCommerce

= 1.0.47 =
* Bugfixes

= 1.0.46 =
* Fix auto theme in ContactForm7

= 1.0.45 =
* Add support for 'auto' theme and 'load' click mode in widget
* Multiple bugfixes

= 1.0.44 =
* Bugfixes

= 1.0.43 =
* Update dependencies

= 1.0.42 =
* Fix additional fields sync in WooCommerce

= 1.0.41 =
* Fix edge cases of CF7 integration
* Fix next button for Forminator

= 1.0.40 =
* Fix captcha reset for Elementor

= 1.0.39 =
* Bugfixes

= 1.0.38 =
* Fix conflict between Woo registration during checkout

= 1.0.37 =
* Improvements for WooCommerce blocks checkout

= 1.0.36 =
* Reset captcha on block checkout errors

= 1.0.35 =
* Improve WooCommerce block checkout

= 1.0.34 =
* Improve Forminator concurrent request handling

= 1.0.33 =
* More fixes for WooCommerce classic checkout

= 1.0.32 =
* Fix WooCommerce Classic integration

= 1.0.31 =
* WooCommerce Block integration improvements

= 1.0.30 =
* Bug fixes

= 1.0.29 =
* Cosmetic improvements

= 1.0.28 =
* Fix WooCommerce checkout integration

= 1.0.27 =
* Stability improvements

= 1.0.26 =
* More WooCommerce bugfixes

= 1.0.25 =
* WooCommerce bugfixes

= 1.0.24 =
* UI bugfixes

= 1.0.23 =
* Backend bugfixes

= 1.0.22 =
* Bugfixes and improvements

= 1.0.21 =
* Add detailed error message and update languages

= 1.0.20 =
* Add Ultimate Member integration

= 1.0.19 =
* Add Formidable integration

= 1.0.18 =
* Relax minimum required PHP version to 8.1

= 1.0.17 =
* Add Forminator integration

= 1.0.16 =
* Add WooCommerce and Fluent Forms integration

= 1.0.15 =
* Add Elementor Pro integration

= 1.0.14 =
* Add Gravity Forms integration

= 1.0.13 =
* Fix testing credentials under tighter security

= 1.0.12 =
* Improve Private Captcha API use for improved verification security

= 1.0.11 =
* Add 'auto' language support for widget

= 1.0.10 =
* Add form pre-validation support for Contact Form 7 integration

= 1.0.9 =
* Fix Conditional Fields plugin's influence on Contact Form 7 integration
* Reset captcha widget on internal 3rdparty form plugins events

= 1.0.8 =
* Add missing file

= 1.0.7 =
* Add Contact Form 7 support

= 1.0.6 =
* Add WPForms support

= 1.0.5 =
* Fix settings test

= 1.0.4 =
* Cleanup distribution package

= 1.0.3 =
* Updated contributors list

= 1.0.2 =
* Fix cosmetic review comments

= 1.0.1 =
* Fix cosmetic review issues

= 1.0.0 =
* Initial release
* Support for login, registration, password reset, and comment forms
* EU isolation and custom domain support
* WP-CLI emergency commands
