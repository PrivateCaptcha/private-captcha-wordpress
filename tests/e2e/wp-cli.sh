#!/bin/sh

# WP-CLI loads WooCommerce and the active form plugins during e2e runs.
exec php -d memory_limit=512M /usr/local/bin/wp "$@"
