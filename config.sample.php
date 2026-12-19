<?php
// Copy this file to the server and fill in real values. Preferred location
// is outside the web root: /home/<cpaneluser>/discount-yarn-config.php
// (config.php in the document root still works as a fallback).
// Neither copy is committed or deployed. Never commit real values.

return [
    // Shopify (Stars Hollow store).
    // Admin API: OAuth authorization code grant. Open /shopify/install.php once
    // to connect; the token is saved as shopify_token.json next to this file.
    'shopify' => [
        'shop_domain'      => 'REPLACE.myshopify.com', // the *.myshopify.com handle, NOT starshollowyarns.com
        'api_version'      => '2026-10',
        'client_id'        => '',                      // Dev Dashboard > app > Settings
        'client_secret'    => '',                      // Dev Dashboard > app > Settings
        'scopes'           => 'read_products,read_inventory', // add ,write_inventory to lower Shopify stock after sales
        'redirect_uri'     => 'https://discount-yarn.com/shopify/callback.php', // must match the app exactly
        // Storefront API: the Headless sales channel token.
        'storefront_token' => '',
        'storefront_token_type' => 'auto',             // auto, public or private (private tokens start shpss_)
        // Optional: the Shopify location to take sold stock from, e.g.
        // gid://shopify/Location/123. Blank picks the location with the most stock.
        'location_id'      => '',
    ],

    // Discount tiers offered in admin > Pricing (percent off Shopify's price).
    'discount_buckets' => [10, 25, 50],

    // Tokens and the catalog cache. Must be writable and outside public_html.
    'cache_dir' => __DIR__ . '/discount-yarn-cache',

    // Optional: where cron/geo_update.php keeps the DB-IP city database used for
    // visitor locations. Leave unset to use dbip-city-lite.mmdb inside cache_dir.
    // 'geoip_db' => __DIR__ . '/discount-yarn-cache/dbip-city-lite.mmdb',

    // Store identity
    'store_name'    => 'Discount Yarn',
    'tagline'       => 'Good yarn. Better prices.',
    'base_url'      => 'https://discount-yarn.com',  // no trailing slash
    'timezone'      => 'America/New_York',           // times in admin, emails and visitor stats
    'support_email' => 'hello@discount-yarn.com',         // shown to shoppers, reply-to on emails
    'owner_email'   => 'orders@discount-yarn.com',        // gets a copy of every new order
    // Optional: the signature under customer emails. name signs contact and
    // refund emails ("Warmly, <name>"); blank means "The Discount Yarn team".
    // phone is shown next to the website and support email when set.
    // 'email_signature' => ['name' => '', 'phone' => ''],
    // Postal address printed in every email blast (required by US law, CAN-SPAM).
    'mailing_address' => '',

    // Under construction: normally switched in admin > Store status. Set to
    // true here only if admin can't be reached.
    // 'maintenance' => true,

    // MySQL (create the database and user in cPanel > MySQL Databases)
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=CHANGE_ME;charset=utf8mb4',
        'user' => 'CHANGE_ME',
        'pass' => 'CHANGE_ME',
    ],

    // Stripe (Leafwood Advisory account). Use a restricted key with write
    // access to Checkout Sessions only. The webhook secret comes from the
    // endpoint you add in Stripe for https://discount-yarn.com/webhook.php
    'stripe' => [
        'secret_key'     => 'rk_live_CHANGE_ME',
        // Publishable key (pk_live_... or pk_test_...) for the payment form on
        // our checkout page. Blank sends shoppers to Stripe's hosted page instead.
        'publishable_key' => 'pk_live_CHANGE_ME',
        'webhook_secret' => 'whsec_CHANGE_ME',
        // Shown on the shopper's card statement (max 22 chars, letters/numbers/spaces).
        'statement_descriptor_suffix' => 'DISCOUNT YARN',
        // Connecticut sales tax (6.35%): the id of a Tax Rate made in the Stripe
        // Dashboard (Product catalog > Tax rates: "CT Sales Tax", 6.35%,
        // exclusive, country US, state CT). Checkout charges it only when the
        // shipping address is in Connecticut, on items and shipping. Blank = no tax.
        // 'ct_tax_rate' => 'txr_CHANGE_ME',
        // Turn on only after Stripe Tax is set up on the account. Overrides
        // ct_tax_rate (Stripe works out the tax itself).
        'automatic_tax'  => false,
    ],

    // Postmark: the new server for this store. Server API token, not the account token.
    'postmark' => [
        'server_token'   => 'CHANGE_ME',
        'from'           => 'Discount Yarn <orders@discount-yarn.com>',  // must be a verified sender signature or domain
        'message_stream' => 'outbound',          // order and sign-up confirmation emails
        'broadcast_stream' => 'broadcast',       // email blasts (create a Broadcast stream in Postmark)
    ],

    // Reddit ads tracking (see README, Reddit ads tracking). Everything is off
    // while pixel_id is blank. pixel_id is public (it shows in page source);
    // capi_token is a SECRET: the Conversions API access token generated in
    // Reddit Events Manager. Blank token = pixel only, no server events.
    // capi_test_mode sends server events as tests that don't count; turn it
    // off once Events Manager shows them arriving.
    'reddit' => [
        'pixel_id'       => '',      // e.g. a2_xxxxxxxxxxxx, Events Manager > your pixel
        'capi_token'     => '',      // Events Manager > Conversions API > Generate access token
        'capi_test_mode' => false,
    ],

    // Shipping labels through Shippo (see README, Shipping labels). Off while
    // api_token is blank. api_token is a SECRET (Shippo > Settings > API).
    // A token starting shippo_test_ makes free test labels that can't be
    // mailed; use it first, then switch to the live token.
    'shippo' => [
        'api_token'    => '',
        'label_format' => 'PDF_4x6',   // 4x6 thermal labels; 'PDF' for US Letter paper
        // Printed as the return address on every label.
        'from' => [
            'name'    => '',
            'company' => 'Discount Yarn',
            'street1' => '',
            'street2' => '',
            'city'    => '',
            'state'   => 'CT',
            'zip'     => '',
            'country' => 'US',
            'phone'   => '',   // some carriers require one
            'email'   => '',
        ],
        // Package presets on the label form: inches, and the empty box weight in
        // ounces (added to the yarn weight). The weights are estimates: weigh an
        // empty box and update. Add or remove presets as needed.
        'packages' => [
            'box_s'  => ['label' => 'Box 8 x 6 x 4 in',  'length' => 8,  'width' => 6, 'height' => 4, 'weight_oz' => 4],
            'box_m'  => ['label' => 'Box 9 x 6 x 4 in',  'length' => 9,  'width' => 6, 'height' => 4, 'weight_oz' => 4.5],
            'box_l'  => ['label' => 'Box 10 x 7 x 5 in', 'length' => 10, 'width' => 7, 'height' => 5, 'weight_oz' => 6],
            'box_xl' => ['label' => 'Box 11 x 6 x 6 in', 'length' => 11, 'width' => 6, 'height' => 6, 'weight_oz' => 7],
        ],
        'default_package'     => 'box_s',
        // Used for the parcel weight when a product has no grams per skein.
        'default_skein_grams' => 100,
        // Optional: Shippo service level tokens to highlight, e.g. ['usps_ground_advantage'].
        'preferred_services'  => [],
    ],

    // Shipping (US only to start). Amounts in cents.
    'shipping' => [
        'countries'        => ['US'],
        'flat_rate_cents'  => 695,
        'free_over_cents'  => 7500,
    ],

    // Admin login. After the first login you can change the password in
    // admin > Change password; it's then kept in discount-yarn-admin.json next
    // to this file, and deleting that file brings back this one. Generate a hash with:
    //   php -r 'echo password_hash("your-password", PASSWORD_DEFAULT), "\n";'
    'admin' => [
        'username'      => 'admin',
        'password_hash' => 'CHANGE_ME',
    ],
];
