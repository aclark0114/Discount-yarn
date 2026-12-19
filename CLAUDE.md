# Discount Yarn store

PHP 8 + MySQL yarn shop on GoDaddy cPanel. Stripe Checkout (Leafwood Advisory's Stripe account) for payments, a dedicated Postmark server for email. The catalog is mirrored from the Stars Hollow Shopify store (read-only) into the products table; Shopify is never part of checkout. See README.md for setup.

## Deploy
- Push to GitHub, then in cPanel: Update from Remote, Deploy HEAD Commit. `.cpanel.yml` rsyncs into the document root and never deletes.
- Never push to main. Work on a branch and tell the owner what changed.
- Keep the `.cpanel.yml` excludes (`config.php`, `uploads/*`, `.sql`, zips, backups, `error_log`).

## Secrets (never commit or print)
- The config (`/home/<user>/discount-yarn-config.php`, or `config.php` in the document root) holds the Shopify client secret and Storefront token, DB password, Stripe key, webhook secret, Postmark token and admin hash. Only `config.sample.php` (placeholders) is in the repo.
- A changed admin password is a hash in `discount-yarn-admin.json` next to the config (`includes/admin_password.php`); always check passwords with `admin_password_verify()`, never `config('admin.password_hash')` directly.
- `uploads/` holds product photos on the server only. The cache folder (`cache_dir`, outside public_html) holds Shopify tokens; never print or log them.

## Code conventions
- No Composer. Stripe and Postmark are called with curl in `includes/stripe.php` and `includes/postmark.php`.
- Every page starts with `require __DIR__ . '/includes/bootstrap.php'`. Escape output with `e()`, money with `money()` (cents everywhere).
- Every POST form includes `csrf_field()` and its handler calls `csrf_check()`.
- Prices and stock are read from the database at checkout, never trusted from the browser. Shopify-synced rows (`shopify_variant_id` set) are read-only in admin; checkout re-checks them live with `shopify_revalidate_lines()`.
- Store pages never call Shopify; only cron, admin and checkout do.
- `products.admin_hidden` is the owner's hide switch (admin > Hide products, `products_set_hidden()`); the sync must never set `is_active = 1` on a hidden row. `meta_text` holds Shopify tags, SEO text and photo alt text for searching.
- `products.category` is `yarn` or `accessory` (set by the sync from Shopify's product type); weight pages, the weight menu and the home hero use yarn only.
- Admin API auth is the OAuth authorization code grant only (`shopify/install.php`, `shopify/callback.php`); the offline token lives in `shopify_token.json` next to the config, outside public_html, and is never printed or logged. Storefront calls use `shopify.storefront_token` from config.
- `shopify_storefront_only()` (no saved Admin token yet) routes sync and live checks through the Storefront API; `shopify_can_push_stock()` (token has write_inventory) gates the stock push. Keep both paths working.
- Checkout is Stripe Embedded Checkout (`ui_mode=embedded`, `assets/checkout.js`) when `stripe.publishable_key` is set, Stripe-hosted otherwise. Checkout Sessions carry `metadata.store = discount-yarn`; the webhook ignores sessions without it because the Stripe account is shared with Leafwood.
- CT sales tax: when `stripe.ct_tax_rate` (a Dashboard-made `txr_` rate, see `ct_tax_rate_id()`) is set and `automatic_tax` is off, every Checkout line item gets `dynamic_tax_rates` (Stripe applies it only to Connecticut shipping addresses), and paid shipping is sent as a "Shipping" line item (sku `SHIPPING`, not an order item) instead of `shipping_options`, with `metadata.shipping_line = 1` so `fulfill_from_session()` takes shipping from the order row and subtracts it from `amount_subtotal`.
- Schema changes go in a new `schema_vN_*.sql` file run by hand in phpMyAdmin. SQL in pages must also run on SQLite (used for local testing).
- Visitor activity goes through `activity_log()` (includes/activity.php), which never throws and skips bots and admins. Never store IP addresses; the visitor id is a daily hash.
- Visitor location: `geo_lookup()` (includes/geoip.php, pure-PHP reader for the DB-IP .mmdb that `cron/geo_update.php` downloads into `cache_dir`) turns REMOTE_ADDR into country, region and city, which `activity_log()` stores when the schema_v10 columns exist. Only those three are stored, never the IP. Keep the DB-IP credit on admin/visitors.php.
- Reddit ads tracking lives in `includes/reddit.php` and is off while `reddit.pixel_id` is blank. Gate every pixel event and click-id capture on `reddit_tracking_allowed()` (no bots, admins, DNT or GPC); the CAPI Purchase goes out only from `fulfill_from_session()` on the first paid transition and only for orders with `reddit_track = 1` (schema_v11). Pixel `conversionId` and CAPI `conversion_id` are both the order `public_id`. Never print or log `reddit.capi_token`; emails go to Reddit only SHA-256 hashed; never send IPs.
- Live carts (admin/carts.php, schema_v12): `live_cart_save()` runs from `cart_set()`/`cart_clear()` in includes/cart.php, `live_cart_touch()` from track.php, `live_cart_checkout()` / `live_cart_mark_ordered()` from checkout and `fulfill_from_session()`. Store only product ids, quantities, country/region and device under a random session key, never IPs; skip bots and admins; never throw; the daily cron deletes carts after 14 days.
- Shipping labels (schema_v13): `includes/shippo.php` (curl client, `SHIPPO_TEST_BASE` for mocks) and `includes/shippo_admin.php` (order page section). Never buy when `label_transaction_id` is set; take the `label_lock` (UPDATE ... WHERE label_transaction_id IS NULL AND label_lock IS NULL) before calling Shippo and release it only on a definite failure. A bought label marks the order shipped through `order_mark_shipped()`, the same path as Mark as shipped. Never print or log `shippo.api_token`.
- Order emails to customers (schema_v14): `includes/order_messages.php`. Every contact or refund email goes through `order_email_customer()`, which logs the attempt in `order_messages` (sent_ok, short error, never a token). Sends are one-time: the preview stores a token in the session and the send consumes it first.
- Refunds (schema_v14): `includes/refunds.php`. Never trust posted amounts: `refund_plan()` recomputes items, shipping and tax from the DB (custom amounts are validated against `total_cents - refunded_cents`). The `order_refunds` row with a unique `idempotency_key` (from a one-time session token) is inserted before calling Stripe, and the same key is sent as Stripe's Idempotency-Key; never call POST /v1/refunds without one. Refunds carry `metadata.store = discount-yarn` and `metadata.order`; the webhook only touches refunds with that metadata. `refunded_cents` changes only through `refund_adjust_totals()`, once per row (guarded by its status). Never show Stripe errors unredacted (`stripe_redact_keys()`).
- Customer emails use `email_wrap($heading, $inner, $signoff)` and `email_signature_text($signoff)`: 'team' (default), 'personal' (contact and refund emails) or 'none' (owner emails). Blasts keep their own footer.
- Pick list ticks are kept only in the browser (`pl_ticks` in localStorage, keyed by item plus order ids); they never change an order.
- Cron scripts run under `php -q` and exit if called over the web (see `cron/expire_pending.php`).
- Bump `ASSET_VERSION` in `includes/layout.php` when `assets/styles.css` or `assets/script.js` changes.

## Design and copy
- Colors are CSS variables on `:root` in `assets/styles.css` (cream, paper, evergreen, berry, mustard, oat). Fonts: Lora (headings), Nunito Sans (body). Radius `--r: 6px`. Respect `prefers-reduced-motion`.
- Copy: no em-dashes.

## Before committing
- `php -l` every changed PHP file.
- Preview changed pages at desktop and phone width.
