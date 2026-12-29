#!/usr/bin/env bash
# The same comparison on a real WooCommerce store.
#
# woocommerce.sh [WORDS]   WOOCOMMERCE_ZIP: path of the plugin package.

# shellcheck source=tests/acceptance/site.sh
source "$(dirname "$0")/site.sh"

: "${WOOCOMMERCE_ZIP:?Set WOOCOMMERCE_ZIP to the WooCommerce package}"

start_site
docker cp "$WOOCOMMERCE_ZIP" "$id-cli:/tmp/woocommerce.zip" >/dev/null
wp plugin install /tmp/woocommerce.zip --activate >/dev/null
seed_site woocommerce-seed.php
hook="$(wp db query 'SELECT MIN(webhook_id) FROM wp_wc_webhooks' --skip-column-names)"

trace=(verify --staging-host=staging.test)
confirm_site ''
wp stagetrace baseline >/dev/null
dump >"$work/clean.sql"

expect 'healthy store: nothing found' 0 "${trace[@]}" --

wp eval "\$hook = wc_get_webhook( $hook ); \$hook->set_status( 'disabled' ); \$hook->save();"
expect 'WooCommerce disabled a webhook' 2 "${trace[@]}" -- "^blocker webhooks WooCommerce webhook $hook "
reset_site

wp eval "\$hook = wc_get_webhook( $hook ); \$hook->set_delivery_url( 'https://staging.test/hook' ); \$hook->save();"
expect 'orders are sent to staging' 2 "${trace[@]}" -- '^blocker traces wc_webhooks\.delivery_url '
reset_site

# WooCommerce rebuilds the rules by itself when the one for its checkout links is gone, but not for products.
wp eval "update_option( 'rewrite_rules', array_filter( get_option( 'rewrite_rules' ), fn( \$to ) => ! str_contains( \$to, 'product=' ) ) );"
expect 'the rules for products are gone' 2 "${trace[@]}" -- '^blocker routing The saved permalink rules are out of date for .*the post type "product"'
reset_site

# In the admin context WooCommerce opens its setup page instead, and WP-CLI stops without an error.
wp plugin deactivate woocommerce --context=cli >/dev/null
expect 'WooCommerce is off' 2 "${trace[@]}" -- '^note versions ' '^blocker webhooks WooCommerce was active ' '^blocker routing No longer registered: .*the post type "product"'

finish
