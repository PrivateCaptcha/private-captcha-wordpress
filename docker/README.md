## Local development with Docker

With Docker Compose and `make`, you can run any target in `private-captcha/Makefile` without installing PHP or Composer on your computer. From the repository root:

```bash
make docker-plugin TARGET=install-dev
make docker-plugin TARGET=check
make docker-plugin TARGET=wpcs-fix
```

Replace `TARGET` with any plugin Makefile target (for example, `install`, `lint`, `analyze`, `validate`, or `clean`). Omitting `TARGET` runs `check`. Dependencies installed by Composer are written to `private-captcha/vendor/` on your computer, so they persist between commands. The tools container runs independently of the WordPress stack; `make run-docker` is only needed to run WordPress locally.

## Form integration end-to-end tests

The minimal Playwright suite uses real WordPress, WPForms Lite 2.0.2.1, Contact Form 7 6.1.7, Forminator 1.57.3, Formidable Forms 7.0, and WooCommerce 10.9.4 in Docker, with Playwright/Chromium running on the host. Its separate Compose project (`private-captcha-wordpress-e2e`), volumes, and port (`18081`) allow it to run alongside the manual-testing stack started by `make run-docker` on port `18080`. WooCommerce 10.9.4 supports the stack's WordPress 6.9.

WPForms, Contact Form 7, Forminator, and Formidable Forms each have one fixture page with one form containing a required Email field:

- WPForms: **http://localhost:18081/**
- Contact Form 7: **http://localhost:18081/?pagename=contact-form-7-e2e**
- Forminator: **http://localhost:18081/?pagename=forminator-e2e**
- Formidable Forms: **http://localhost:18081/?pagename=formidable-e2e**

Private Captcha uses its default settings with these form integrations and WooCommerce guest checkout enabled. All four forms submit via AJAX. WPForms, Forminator, and Formidable Forms have email notifications disabled; CF7 uses [`skip_mail: on`](https://contactform7.com/additional-settings/) to skip email delivery while retaining validation and CAPTCHA verification, so no SMTP setup is needed. Provisioning updates the same forms and pages when repeated and reinstalls the pinned WPForms Lite, Forminator, and Formidable Forms versions if they are missing or a different version is installed. Formidable's seeder also finishes its deferred database installation before creating the fixture. Run `make run-e2e` again to install and provision a newly added integration.

WooCommerce fixtures include:

- Product: **http://localhost:18081/?product=woocommerce-e2e-product**
- Block checkout: **http://localhost:18081/?pagename=checkout**
- Legacy checkout: **http://localhost:18081/?pagename=woocommerce-legacy-checkout-e2e**

The store uses one $10 virtual product, no shipping or taxes, guest checkout, and the built-in [Direct bank transfer (BACS)](https://woocommerce.com/document/bacs/) payment method. Orders are accepted pending payment (`on-hold`); no money is collected and no bank account, card, or external payment service is needed. WooCommerce order emails are disabled. Each browser test starts with its own empty cart and adds the product through the storefront.

### Setup

Requires Docker Compose with `--wait` support, Node.js 20+, and the plugin's Composer dependencies. If `private-captcha/vendor/` is missing, install them once with `make docker-plugin TARGET=install-dev`.

1. Copy the separate e2e environment file:

   ```bash
   cp docker/.env.e2e.example docker/.env.e2e
   ```

2. Set `PC_API_KEY` and `PC_SITEKEY` in `docker/.env.e2e` using a dedicated development property with **Allow localhost** enabled. For both local and CI credentials, set the lowest [**Base difficulty**](https://docs.privatecaptcha.com/docs/reference/property-settings/#base-difficulty) and set **Difficulty growth** to **Constant**. Check that no [difficulty rule](https://docs.privatecaptcha.com/docs/reference/rules/) raises the difficulty or growth for automated browsers or cloud runners on this property. Both browser-side solving and server-side verification use the real Private Captcha service and require internet access.

   The [public dummy sitekey](https://docs.privatecaptcha.com/docs/reference/testing/) is currently unsuitable: its verification code `10` is rejected by the PHP SDK's `isOK()` method. Provisioning rejects that sitekey explicitly.

3. Install the host-side test dependencies and start/provision the e2e stack:

   ```bash
   npm ci
   PLAYWRIGHT_BROWSERS_PATH=0 npx playwright install chromium
   make run-e2e
   ```

### Run

```bash
make test-e2e
```

WPForms, Contact Form 7, Forminator, and Formidable Forms each cover:

- Server-side rejection of an unsolved CAPTCHA even when Submit is manually re-enabled.
- Successful AJAX submission and CAPTCHA reset after confirmation.
- An empty required Email field after CAPTCHA is already solved.
- An invalid email address after CAPTCHA is already solved.

The validation-error cases check that the error is displayed, CAPTCHA resets and disables submission, and correcting the field and completing a fresh CAPTCHA allows a successful retry. CF7's and Forminator's success tests also verify that the Email field clears and a second submission succeeds on the same page without reloading.

Formidable Forms uses its default server-side validation with AJAX submission enabled. Its invalid-email tests bypass native browser validation so the real backend validation and CAPTCHA reset are exercised. Successful submissions use unique email addresses because Formidable stores entries and rejects duplicates across test runs.

WooCommerce has one happy-path test for the block checkout and one for the legacy shortcode checkout. Both fill billing details, solve a real CAPTCHA, verify the solution is sent with checkout, and assert successful order creation and the order confirmation page using bank transfer. The block test also checks the Store API order status and payment result. Checkout responses are captured from the real server before being forwarded unchanged to the browser, avoiding a Chrome response-body race during the confirmation redirect. Each checkout also covers server-side rejection of an unsolved CAPTCHA even when Place Order is manually re-enabled.

Default auto mode prepares the challenge when the form gains focus, but the visible widget still requires a "Click to verify" click. WPForms and Formidable Forms replace the form with a confirmation message on success; the tests retain the documented widget object to check the reset after that replacement. Screenshots and Playwright traces are retained in `test-results/` on failure.

If the widget stays on **Verifying** and Submit never enables, check the e2e property's challenge difficulty. In CI, Playwright stops after the first failed test or when its 12-minute suite deadline expires. The 20-minute job limit also accounts for setup, diagnostics, and Docker cleanup.

Chromium is installed inside the ignored `node_modules/` directory rather than a shared browser cache. The test command sets `PLAYWRIGHT_BROWSERS_PATH=0` to use that installation.

The e2e admin login is `admin` / `e2e-password`. To remove the e2e containers and their data:

```bash
make stop-e2e
```
