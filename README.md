# Discount Yarn store

A small PHP + MySQL yarn shop for GoDaddy cPanel. Shoppers browse, fill a cart, and pay in Stripe's Embedded Checkout form on the site's own checkout page (the Leafwood Advisory Stripe account). Stock drops automatically when Stripe confirms payment. Order emails go out through a dedicated Postmark server. Products, photos, prices and stock are copied from the Stars Hollow Shopify store every 15 minutes; Shopify is never involved in checkout. A password-protected admin lives at `/admin/`.

## What's here

| Path | What it does |
| --- | --- |
| `index.php`, `shop.php`, `product.php` | Home, catalog (search, weight/brand filters, sale filter, sorting), product page |
| `cart.php`, `checkout.php`, `success.php` | Session cart, checkout page with Stripe's embedded payment form, thank-you page |
| `webhook.php` | Stripe webhook: marks orders paid, takes stock, sends emails |
| `about.php`, `shipping.php`, `privacy.php`, `sitemap.php`, `robots.txt` | Info pages (including the privacy page) and SEO |
| `admin/` | Login, products (quick stock edits), add/edit product with photo, CSV import, orders, mark shipped |
| `includes/` | Config, DB, cart, Stripe and Postmark clients (no Composer needed) |
| `cron/expire_pending.php` | Daily cleanup of checkouts that never paid, and of visitor data older than 180 days |
| `track.php`, `includes/activity.php`, `admin/visitors.php` | First-party visitor activity and the admin Visitors page |
| `includes/reddit.php` | Reddit ads tracking: the Reddit Pixel and the Conversions API (off until configured) |
| `includes/geoip.php`, `cron/geo_update.php` | Visitor locations: a small reader for the DB-IP city database, and the monthly download of it |
| `cron/shopify_sync.php`, `includes/shopify_sync.php` | Copies the Shopify catalog into the products table (every 15 minutes) |
| `includes/shopify.php`, `cron/shopify_check.php`, `admin/shopify.php` | Shopify login, token caching, connection test, Sync now |
| `schema.sql`, `schema_v2_shopify.sql`, `schema_v3_pricing_groups.sql`, `schema_v4_images.sql`, `schema_v5_visitors.sql`, `schema_v6_categories.sql`, `schema_v7_email.sql`, `schema_v8_consent.sql`, `schema_v9_hide.sql`, `schema_v10_geo.sql`, `schema_v11_reddit.sql`, `schema_v12_carts.sql`, `schema_v13_shipping.sql`, `schema_v14_order_admin.sql` | Database tables, run once each in phpMyAdmin, in order |
| `admin/pricing.php`, `includes/pricing.php` | Discount tiers for Shopify yarn |
| `includes/catalog.php` | Grouped catalog: one card and one page per product, with a colorway picker |
| `config.sample.php` | Template for `config.php` (server only, never committed) |

## One-time setup

1. **Domain.** In cPanel, add `discount-yarn.com` as an addon domain with document root `public_html/discount-yarn.com` (the path `.cpanel.yml` deploys to). Turn on AutoSSL so it serves over https.
2. **Same cPanel account.** `.cpanel.yml` uses the same cPanel home folder as Leafwood. If the store is on a different hosting account, change the path in `DEPLOYPATH`.
3. **Database.** cPanel > MySQL Databases: create a database and a user, give the user all privileges on it. Open phpMyAdmin, select the database, and run `schema.sql`.
4. **Git deploy.** cPanel > Git Version Control: clone this repo, then Update from Remote and Deploy HEAD Commit (same flow as Leafwood).
5. **Config.** In cPanel File Manager, copy `config.sample.php` to `config.php` in the document root and fill it in:
   - `base_url` (`https://discount-yarn.com`), `support_email`, `owner_email`, store name and tagline. The sample already has discount-yarn.com addresses; change them if you use different mailboxes.
   - `db`: the database name, user and password from step 3.
   - `admin.password_hash`: run `php -r 'echo password_hash("your-password", PASSWORD_DEFAULT), "\n";'` (cPanel Terminal works) and paste the result.
6. **Stripe (Leafwood account).**
   - Developers > API keys > Create restricted key. Give it **Write** on *Checkout Sessions* and nothing else. Put it in `stripe.secret_key`.
   - **Check it:** `/admin/stripe.php` reports whether each key looks right: the right kind, not the masked dashboard copy, both keys in the same mode. It also checks that Stripe accepts the secret key. Only each key's type, mode and last 4 characters are shown. Stray spaces, line breaks or quotes pasted around a key are ignored.
   - Copy the **publishable key** (`pk_live_...`, same page) into `stripe.publishable_key`. With it, the payment form appears on discount-yarn.com/checkout.php (Stripe Embedded Checkout). Without it, shoppers are sent to Stripe's own hosted page instead.
   - Developers > Webhooks > Add endpoint: `https://discount-yarn.com/webhook.php`, events `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.expired`. Copy the signing secret into `stripe.webhook_secret`.
   - Every store payment is tagged with `metadata.store = discount-yarn` and described as "Discount Yarn order #...", so it's easy to tell apart from Leafwood client invoices in Stripe. The webhook ignores anything without that tag.
   - Optional: set `statement_descriptor_suffix` so card statements read e.g. `LEAFWOOD* DISCOUNT YARN`.
   - Optional: Connecticut sales tax, see **Sales tax** below.
7. **Postmark.** Create a new server for the store. Under Sender Signatures, verify the `discount-yarn.com` domain (add the DKIM and Return-Path DNS records in cPanel Zone Editor). Copy the server's API token into `postmark.server_token`.
8. **Cron.** cPanel > Cron Jobs, once a day: `php -q /home/xwy78w88pv1w/public_html/discount-yarn.com/cron/expire_pending.php`
9. **Test.** Use a Stripe test key and test webhook secret first, buy something with card `4242 4242 4242 4242`, and confirm the order shows in `/admin/orders.php` and the emails arrive. Then switch to live keys.

## Shopify connection (Stars Hollow inventory)

Shopify supplies the catalog only: products, photos, prices and stock. Shoppers still pay on Stripe Checkout here, so the Stars Hollow store never sees the checkout.

- **Where config lives.** Put the config at `/home/xwy78w88pv1w/discount-yarn-config.php`, outside `public_html`. The store loads it first and falls back to `config.php` in the document root. Copy the `shopify` and `cache_dir` blocks from `config.sample.php`.
- **Shopify settings.**
  - `shop_domain`: the store's `something.myshopify.com` address (Shopify admin > Settings > Domains), not starshollowyarns.com.
  - `client_id` and `client_secret`: from Dev Dashboard > the app > Settings.
  - `storefront_token`: the Headless sales channel's public token (Shopify admin > Sales channels > Headless > your storefront). Used for every Storefront API call. A private `shpss_` token also works; `storefront_token_type` picks the header if the guess is wrong.
  - `scopes` (default `read_products,read_inventory`) and `redirect_uri` (default `https://discount-yarn.com/shopify/callback.php`, which must match the app exactly).
- **Connect the Admin API (OAuth).** The app lives in a different Shopify organization from the store, so the store connects with the authorization code grant:
  1. Open `https://discount-yarn.com/shopify/install.php`. It sends you to Shopify for the store in `shop_domain`, and no other.
  2. A Stars Hollow staff member with permission to install apps approves it.
  3. Shopify returns to `/shopify/callback.php`. That page checks the state and the hmac, trades the code for an offline token, and shows "Connected to …".
  - **Where the token goes:** `shopify_token.json`, next to the config file, with permissions 600. That folder must be outside `public_html`, or connecting is refused.
  - **Reconnecting:** a `shopify_connected.lock` file is written beside the token. While it exists, both pages refuse to run until the admin password is entered on the install page. To start over completely, delete the lock and token files.
  - **Before connecting:** every admin page shows a "Connect to Shopify" message, and the catalog syncs through the Storefront token only.
- **Cache folder.** `cache_dir` defaults to `/home/xwy78w88pv1w/discount-yarn-cache`, next to the config file. It holds the sync status and lock files. It must be writable and outside `public_html`.
- **Test it.** Open `/admin/shopify.php` and click Run connection test, or in cPanel Terminal run `php -q /home/xwy78w88pv1w/public_html/discount-yarn.com/cron/shopify_check.php`. It shows the shop name, the product count from the Storefront API, the Admin connection and scopes, and stock for three products from the Admin API. Tokens are never shown.
- **Database.** Run `schema_v2_shopify.sql`, then `schema_v3_pricing_groups.sql`, then `schema_v4_images.sql`, in phpMyAdmin once each, after `schema.sql`. Run them **before** deploying the code that needs them.
- **App scopes.** The connection asks for `scopes` from the config, `read_products,read_inventory` by default. To have sales lower Shopify stock automatically, add `write_inventory` to the app and to `scopes`, then reconnect. Without it, lower stock in Shopify by hand when you ship. Until an order is marked shipped, its skeins are held back on this site.
- **Sync.** Add a cron job every 15 minutes: `php -q /home/xwy78w88pv1w/public_html/discount-yarn.com/cron/shopify_sync.php`. To refresh right away, use Sync catalog now on `/admin/shopify.php`. Pages always read the local copy, so the site stays up if Shopify is slow or down.
- **How it maps.**
  - Each Shopify product gets one card in the shop and one page, with a picker for its colorways (variants). Sold-out colorways are shown but can't be picked. Vendor becomes brand.
  - **Photos.** All photos come from Shopify and load from Shopify's image servers (resized with `?width=`), so nothing is copied onto this server. Each colorway uses its own photo, falling back to the product's main photo. The product page also shows up to 10 product photos as thumbnails, in Shopify's order and with Shopify's alt text. Videos and 3D models are skipped. Photo changes in Shopify appear after the next sync.
  - Weight is guessed from the product type, tags or a "Weight" option, and fiber from a tag such as `100% merino` or `fiber: alpaca`.
  - **Yarn or accessory.** Shopify product types such as Book, Bag, Notions, Needles, Kit or Pattern are accessories, even if a tag mentions a weight (a pattern book tagged "worsted", for example). Otherwise a product is yarn if a weight is found, or if its type or tags say yarn. Accessories appear under Accessories in the menu, never on weight pages or in the home page photos.
  - **Menu.** The row of weights under the header lists every weight that has yarn in the catalog, from Lace to Super Bulky.
  - Only active Shopify products are copied. Products that are deleted, archived or set to draft disappear from the store on the next sync.
- **Prices (discount tiers).** In admin > Pricing, choose a tier for the whole store, for each brand, and for any single product. A product's own tier beats its brand's, and a brand's beats the store default. Shoppers pay Shopify's price less the tier. The struck-through price is the higher of Shopify's price and its compare-at price. Changes apply immediately. The tiers on offer come from `discount_buckets` in the config (default 10, 25 and 50 percent; "No discount" is always available).
- **Stock.** With `write_inventory` granted, the store subtracts the skeins from Shopify when Stripe confirms a payment, so Stars Hollow can't sell them again.
  - **Which location:** the one in `shopify.location_id`, or the location with the most stock if that's blank.
  - **Duplicates:** each order is sent with an idempotency key and only once.
  - **If Shopify refuses or can't be reached:** the order page shows why, with a Retry now button, and the sync cron retries every 15 minutes. Until it succeeds, those skeins are held back on this site.
  - **Before Stripe:** right before sending a shopper to Stripe, checkout asks Shopify for the live count and price. If either changed, the shopper goes back to the cart to review it. If Shopify can't be reached, checkout uses the last sync.
- **Editing.** Synced yarn can't be edited in admin or by CSV import, because the next sync would overwrite it. Change it in Shopify instead. Featuring a yarn on the home page still works here.
- **Before the Admin API is connected.** The catalog sync and the live stock check use the Storefront token alone.
  - **Storefront permissions:** in the Headless channel, turn on product listings and **Read product inventory** (`unauthenticated_read_product_inventory`), and make the products available to that channel.
  - **Once connected:** the sync switches to the Admin API.

## Email list and blasts

- **Signing up:** shoppers sign up in the footer of every page or at `/subscribe.php`. They're only added once they click the link in a confirmation email (double opt-in).
  - **Spam protection:** a hidden trap field and a limit of 5 sign-ups an hour per visitor.
  - **Privacy:** the form gives the same answer whether or not an address is already on the list, so it can't be used to check who's subscribed.
- **Admin > Email** (`/admin/email.php`):
  - **Writing:** plain text, with a blank line between paragraphs. Web addresses become links and `{first_name}` fills in each person's name.
  - **Product cards:** a line with just `[product:slug]` (the part after `slug=` in a product link) becomes a card with that product's photo, current price including any discount tier, and a Shop now button, filled in at send time.
  - **Bright blocks:** `[banner:Last call]` is a bold headline strip. `[lastchance]` is a grid of four yarns showing how many skeins are left, with colorway photos that each open that colorway. On its own it picks the four in-stock yarns with the fewest skeins left, checked at send time; `[lastchance:slug, slug, slug, slug]` picks them yourself.
  - **Tracking:** every link to the store in a blast gets `utm_source=newsletter&utm_medium=email&utm_campaign=<date>-<subject>`, and the sign-up confirmation email uses `utm_source=list-confirm`. Tests and previews use `utm_source=test-email` so they don't count. Admin > Visitors > Campaigns shows visitors, adds to cart and checkouts for each (same day, since the visitor id changes daily). Links you write that already have `utm_` tags are left as they are.
  - **Tests:** a test goes to any one address (your order email by default), isn't added to the list, and has a placeholder unsubscribe link.
  - **Images:** upload an image on the same page, then put the `[image:https://...|description]` line it gives you on its own line. The description shows in the plain-text version and to screen readers.
  - **Preview and checks:** Preview shows the email before you test or send. A misspelled product or a non-https image stops the test or send with a message.
  - **Sending:** send yourself a test, then tick the confirm box and send to everyone confirmed. Blasts go through Postmark's **broadcast** stream in batches of 500. Past blasts are listed with delivered and failed counts.
  - **Invites:** each invited person gets one confirmation email and only receives blasts if they click it. Only invite people who'd expect to hear from you.
  - **Add as confirmed:** adds people with no confirmation email, for people who already agreed to your email (signed up in person, by phone, on a paper form). You must tick the permission box and say how they agreed; that note is saved with each person and shows when you hover "Added by hand". People who unsubscribed are never added back.
- **Every blast includes** the store name, the `mailing_address` from the config (required by US law; sending is blocked until it's set) and an unsubscribe link. It also carries the one-click unsubscribe headers that Gmail and Yahoo require.
- **Unsubscribing:** the unsubscribe page asks for a click, so email security scanners that open links can't unsubscribe people by accident. Mail apps' one-click unsubscribe works directly.
- **Setup:**
  1. Run `schema_v7_email.sql`, then `schema_v8_consent.sql`, in phpMyAdmin.
  2. In Postmark, add a **Broadcast** message stream to the store's server, named `broadcast` or whatever is in `postmark.broadcast_stream`.
  3. Set `mailing_address` in the config.

## Hiding products

Admin > **Hide products** searches every product for a phrase ("Stars Hollow" by default) in its name, brand, colorway, type, description, and in Shopify's tags, SEO title and description and photo alt text. Matching ignores case, spacing and apostrophes, so it also finds StarsHollow, starshollowyarns.com and Star's Hollow. Each match shows where the phrase appears.
- **Hide or Show** one product with its button, or tick several and use Hide selected or Show selected. It works on the whole product, every colorway.
- **Hidden stays hidden:** the Shopify sync keeps hidden products out of the store until you click Show. Products show "Hidden by you" on the Products page. Tick "List every product" to see and hide anything, matching or not.
- **Showing a Shopify product** only puts it back live if the last sync still found it in Shopify.
- **Hide a list:** open "Hide a list of products" on the same page and paste product addresses, store product links or Stars Hollow product links (`/products/handle`), one per line. Ones not found in the store are listed.
- **Photos:** Admin > Hide products > **Review photos** shows every photo of every product (30 products a page), with a Hide or Show button on each, for things the text search can't see, such as a logo or shop bag in the picture. Click a photo to open it full size.
- **Setup:** run `schema_v9_hide.sql` in phpMyAdmin, deploy, then run a Shopify sync (admin > Shopify, or wait for the cron) so tags and SEO text are saved. Until that sync, only names and descriptions are searched.

## Admin password

Admin > **Change password** asks for the current password and a new one (at least 12 characters, typed twice). The new password is saved as a hash in `discount-yarn-admin.json` next to the config, outside public_html, and from then on it's the one that works; the config's `admin.password_hash` is ignored while that file exists. Changing it logs out every other browser signed into admin. It's also the password for reconnecting Shopify.

**Forgot it?** In cPanel File Manager, delete `discount-yarn-admin.json` from your home folder (next to `discount-yarn-config.php`). The password from the config works again.

## Contact page and order emails

- **Contact page** (`/contact.php`, linked from About and the footer): name, email, optional shop name and phone, a topic and a message. The message goes to `support_email` (hello@), and replying to it answers the sender directly. The sender gets a short confirmation that doesn't repeat their message. `contact.php?topic=sell` opens it set to "Selling yarn", which the About page's section for yarn shops links to. A hidden bot trap and a limit of 5 messages an hour per visitor keep spam down. It stays open while the store is under construction.
- **Order emails:** when an order is paid, the customer gets their confirmation and `owner_email` (orders@) gets a packing email with the shipping address, customer name and email, every item with quantity, SKU and price, and the totals. Replying to it writes to the customer.

## Under construction

Admin > **Store status** closes the store to shoppers while you make changes, and opens it again. No deploy is needed either way.
- **Shoppers** see a "We'll be back soon" page with your message (optional), an email sign-up box and the support email. It answers with a 503 and Retry-After, which search engines treat as temporary.
- **You**, while logged into admin, see the real store with a red reminder bar, so you can check changes. To see what shoppers see, use a private window.
- **Still working:** the Stripe webhook, the order success page, sign-up, confirm and unsubscribe links, the Shopify connection and cron jobs.
- The switch is a file, `discount-yarn-maintenance.json`, saved next to the config (outside public_html), so deploys don't change it. If admin can't be reached, `'maintenance' => true` in the config closes the store too.

## Logo and favicon

The header shows `assets/logo.png` and the browser tab shows `assets/favicon-32.png` and `assets/apple-touch-icon.png` when those files exist. If they're missing, the store name is shown as text and the old SVG favicon is used. To change them, replace the files in the repo, or upload them to the same paths in cPanel File Manager:
- `logo.png`: about 88px tall, transparent background.
- `favicon-32.png`: 32 by 32.
- `apple-touch-icon.png`: 180 by 180.

## Visitor activity

`/admin/visitors.php` shows, for today or the last 7, 30 or 90 days:
- **Summary:** who is on the site now, visitors, page views, and orders with revenue.
- **Shopper funnel:** visited, viewed a product, added to cart, started checkout, ordered.
- **Breakdowns:** visitors per day, most viewed products with add-to-cart counts, top pages, where visitors came from (referring site and UTM campaign tags), and devices.
- **Recent activity:** a list of the latest events.

How it works:
- **Recording:** page views come from a small first-party ping in `assets/script.js` to `track.php`. Add-to-cart and checkout are recorded by the server.
- **Who's left out:** bots, browsers with Do Not Track on, and logged-in admins.
- **Privacy:** no IP addresses are stored and the visitor stats set no cookies (the only first-party cookie is the session cookie that holds the cart). A visitor is an anonymous ID that changes daily, so "visitors" means people per day. Data older than 180 days is deleted by the daily cron.
- **Setup:** run `schema_v5_visitors.sql` in phpMyAdmin first. Until then, the page says so.
- **Time zone:** times use `timezone` from the config (default `America/New_York`).

## Visitor locations

`/admin/visitors.php` also shows where visitors are, for the selected range: **Countries**, the top 10 **States and regions**, the top 10 **Cities** (each counting visitors, not page views), plus a **Where** column in Recent activity. Visitors whose location can't be found are grouped as Unknown.

- **Setup:** run `schema_v10_geo.sql` in phpMyAdmin. Until then the page says so, and visitor logging keeps working without locations.
- **Download the database.** Add a cron job once a month: `php -q /home/xwy78w88pv1w/public_html/discount-yarn.com/cron/geo_update.php`. Then run it once by hand: in cPanel > Cron Jobs set it to run in a minute, check that the Visitors page no longer says "Location lookup starts once cron/geo_update.php has run", and change the schedule back to monthly (or run the command in cPanel Terminal). It downloads DB-IP's free "IP to City Lite" file into `cache_dir` (outside public_html, as `dbip-city-lite.mmdb`, or wherever the optional `geoip_db` setting points), checks it, and only then replaces the old copy. If this month's file isn't published yet it uses last month's. A failed run leaves the current file alone and prints why.
- **Only new visits get a location.** Events recorded before the database was installed stay Unknown.
- **Privacy:** the IP address is looked up while the page view is recorded and is never stored. Only country, region and city are kept, and they're deleted with the rest of the visitor data after 180 days.
- **Credit:** IP geolocation by [DB-IP](https://db-ip.com), licensed CC BY 4.0. The credit is shown on the Visitors page.

## Live carts

`/admin/carts.php` (nav: Live carts) shows what shoppers currently have in their carts: carts active now (seen in the last 10 minutes), the last 24 hours, abandoned carts (no activity for 60+ minutes, within 7 days) and carts that became orders. Each row lists the products with photos and quantities, the value at today's prices (hidden, sold out or removed products are called out and not counted), device and rough location. A checkbox reloads the page every 30 seconds.

- **Setup:** run `schema_v12_carts.sql` in phpMyAdmin. Until then the page says so and the store works as before.
- **How it works:** `live_cart_save()` (includes/live_carts.php) mirrors the session cart whenever it changes; the page-view beacon (`track.php`) refreshes "last seen" at most once a minute; checkout marks the cart "At checkout" and payment marks it "Ordered".
- **Privacy:** only product ids, quantities, device and country/region are kept, under a random id held in the session. No name, email or IP address. Bots and logged-in admins are skipped. Rows are deleted 14 days after their last change by `cron/expire_pending.php`.

## Pick list

`/admin/picklist.php` (nav: Pick list, also "Print pick list" on the Orders page) is a printable sheet for every paid order that is not yet shipped, oldest first. The first part combines all items into one tick-box list sorted by brand, name and colorway, with photo, SKU, total quantity and which orders need each item. After it come packing slips, one per order, with the ship-to address, tick-box items, admin notes and a "Check stock" flag for oversold orders. Prices are off by default; "Show prices" on the screen adds them. Use Print (US Letter or A4); slips start on their own page unless that option is unchecked. On a tablet, tap a row to tick it: ticked rows grey out, the top shows "3 of 8 picked", and ticks are remembered in that browser (they survive a reload or the iPad sleeping) for the same set of orders until you use Clear ticks. `?ids=1,2` prints just those orders, and "Print packing slip" on an order page does this for one. Ticking boxes on screen is only a visual aid and changes no order; use Mark as shipped (or buy a label) on the order page to fulfil.

## Shipping labels (Shippo)

Buy USPS, UPS and other carrier labels from the order page, without leaving admin. Off until a Shippo API token is in the config.

**On an order** (`/admin/order.php`, paid orders, section "Shipping label"):
1. Pick the box. The weight fills in from the yarn (each product's grams per skein, or `default_skein_grams` when a product has none) plus the empty box weight. Change it if you weigh the parcel.
2. Check the ship-to fields. Orders paid after `schema_v13` is run have the address in separate fields from Stripe; older orders are read from the address text, so check them. Corrections are saved on the order for its label; the "Ship to" address the customer entered stays as it was.
3. **Get rates** lists the carriers' prices, cheapest first (services in `preferred_services` are marked Preferred). Rates are good for about 10 minutes.
4. **Buy this label**, then confirm ("Buy USPS Ground Advantage for $4.87? This charges your Shippo account."). The store saves the label and tracking number and marks the order shipped the same way "Mark as shipped" does, and emails the customer the tracking number and a tracking link (untick "Email the customer" to skip).
5. **Print label** opens the PDF in a new tab.

- **Never twice:** an order with a label can't buy another, and a lock on the order stops two clicks (or two browser tabs) from buying two labels. If Shippo can't be reached mid-purchase, the order stays locked and the page tells you to check Shippo > Transactions before clearing it.
- **Void label** asks Shippo for a refund of an unused label. Refunds are reviewed by the carrier and can take a couple of weeks; the status shows "Void requested". After voiding you can buy a replacement (the old label is noted in the order notes).
- **Pick list and Orders:** each packing slip shows whether the order has a label, with a link to it, and the Orders list shows a "Label" badge.

Setup:
1. Create an account at goshippo.com and add a payment method (Shippo bills the postage to it).
2. In Shippo, open **Settings > API** (sometimes under Settings > Advanced > API) and generate a **test token** (starts `shippo_test_`) and a **live token** (starts `shippo_live_`). Tokens are secrets: put them only in the server config, never in the repo, email or chat.
3. Add to the server config (see `config.sample.php`; placeholders shown):
   ```php
   'shippo' => [
       'api_token'    => 'shippo_test_...',
       'label_format' => 'PDF_4x6',      // or 'PDF' for US Letter paper
       'from' => ['name' => 'Your name', 'company' => 'Discount Yarn', 'street1' => '...', 'street2' => '',
                  'city' => '...', 'state' => 'CT', 'zip' => '...', 'country' => 'US', 'phone' => '...', 'email' => '...'],
       'packages' => [
           'box_s'  => ['label' => 'Box 8 x 6 x 4 in',  'length' => 8,  'width' => 6, 'height' => 4, 'weight_oz' => 4],
           'box_m'  => ['label' => 'Box 9 x 6 x 4 in',  'length' => 9,  'width' => 6, 'height' => 4, 'weight_oz' => 4.5],
           'box_l'  => ['label' => 'Box 10 x 7 x 5 in', 'length' => 10, 'width' => 7, 'height' => 5, 'weight_oz' => 6],
           'box_xl' => ['label' => 'Box 11 x 6 x 6 in', 'length' => 11, 'width' => 6, 'height' => 6, 'weight_oz' => 7],
       ],
       'default_package'     => 'box_s',
       'default_skein_grams' => 100,
       'preferred_services'  => ['usps_ground_advantage'],
   ],
   ```
   The box weights are estimates: weigh an empty box of each size and update `weight_oz`.
4. Run `schema_v13_shipping.sql` in phpMyAdmin. Until then the order page says so and everything else works as before.
5. Deploy (Update from Remote, Deploy HEAD Commit).
6. With the **test** token, open a paid order, get rates and buy a label. The page says "Test label, not valid for shipping"; nothing is charged. Note that this marks the order shipped and emails the customer, so use a test order (or untick "Email the customer" and fix the order status afterwards).
7. Switch `api_token` to the **live** token. Labels are now real and charged to your Shippo account.

Possible next step: buy labels for several orders at once from the pick list.

## Contacting customers

Each order page has a **Contact customer** section (orders with an email address).

1. Run `schema_v14_order_admin.sql` in phpMyAdmin once (it also turns on Refunds below).
2. Pick a starting text: "An item is out of stock", "Shipping delay", "Question about your order" or "Blank". Replace anything in [brackets], such as [item name].
3. **Preview email** shows the exact email, then **Send email** sends it through Postmark to the order's email. Replies go to `support_email`. Each preview can be sent once, so a double click or a refresh never sends twice.
4. Every attempt (sent or failed, with a short reason) is listed under "Sent from this page". Refund emails are listed there too.

The store signature (logo, tagline, website and support email) is added to every customer email. Contact and refund emails sign off "Warmly," with `email_signature.name` from the config, or "The Discount Yarn team" when it is blank; `email_signature.phone` adds a phone number. Owner emails (new order, website messages) have no signature. Email blasts keep their own footer.

## Refunds

Paid or shipped orders have a **Refund** section that refunds through Stripe to the card the customer used.

Setup: the store's Stripe key needs permission to refund. With a restricted key (rk_...), go to Stripe > Developers > API keys, edit the key, set **Refunds** to **Write** and save. Admin > Stripe check shows whether the key can read refunds; Write can only be tested by making one. Without it the order page says so and nothing is recorded as refunded. Optional: add `refund.updated`, `refund.failed` and `charge.refund.updated` to the webhook endpoint so a refund Stripe lists as pending is marked refunded or failed later.

How the amount is worked out (always on the server, from the order in the database):
- **Items**: unit price times the skeins chosen (up to what is not refunded yet), plus shipping if ticked. When the order had sales tax, its share is added on its own line: tax x (items + shipping refunded) / (subtotal + shipping), rounded to the cent and never more than the tax not refunded yet. A refund that takes everything left gets all the remaining tax, so the cents always add up.
- **Whole order**: everything not refunded yet.
- **Custom amount**: any amount up to what is left, with a short "what it's for" line the customer sees.
- Reasons: "Customer request" and "Damaged or wrong item" are sent to Stripe as requested_by_customer; "Item unavailable" and "Other" send no Stripe reason (Stripe only knows duplicate, fraudulent and requested_by_customer).

You review the refund on the page ("Refund $12.76 to the customer's card? This can't be undone.") before it is sent. Each review can be confirmed once, and the refund is saved with its own idempotency key before Stripe is called, so a double click or replay can't refund twice. If Stripe doesn't answer, the page offers "Try again", which is safe for the same reason.

The customer email (on by default) lists what was refunded and says it usually shows up in 5 to 10 business days.

Stock is not changed. "Put refunded items back in stock" adds the skeins back only for products added by hand; Shopify items take their stock from Shopify, so change those in Shopify if the yarn goes back on the shelf.

Fully refunded orders drop out of Orders > To ship and the pick list. On a partly refunded order the pick list and packing slip leave out the refunded skeins (the slip says "Partly refunded: N skeins removed"), and an order with only its shipping left to refund drops off the pick list.

Refunds made in the Stripe Dashboard are not copied into admin: the order page, the Orders badges ("Refunded", "Partly refunded") and the Visitors revenue (which subtracts refunds) only know about refunds made from the order page.

## Adding inventory

- One at a time: `/admin/` > Add product. Photos can be JPG, PNG or WebP up to 8 MB.
- In bulk: `/admin/import.php`. Download the template, fill it in, upload. Rows match on SKU, so the same file updates existing yarn. Blank cells keep current values. Choose "Add to current stock" when a new shipment arrives.
- Weights are Lace, Fingering, Sport, DK, Worsted, Aran, Bulky, Super Bulky.
- A sale price lower than the regular price shows as "X% off" and is what Stripe charges.

## Sales tax

The store charges Connecticut sales tax (6.35%) on orders shipping to Connecticut. Other states pay no tax. Confirm with your CPA that the business is registered and holds a Connecticut sales tax permit, and whether you need to collect anywhere else, before turning it on.

1. **Create the rate in Stripe** (Leafwood account, live mode; repeat in test mode for testing): Product catalog > Tax rates > New (or Settings > Tax > Tax rates, depending on the dashboard version):
   - Display name: `CT Sales Tax`
   - Description: `Connecticut sales tax` (optional)
   - Rate: `6.35` %
   - Type: **Exclusive** (added on top of the price, not included in it)
   - Country: `United States`, State: `Connecticut`
   - Jurisdiction: `Connecticut`
2. **Put the id in the config.** Copy the rate's id (`txr_...`) into the `stripe` section: `'ct_tax_rate' => 'txr_...',`. The store's restricted key doesn't need any new permission; the store never creates or changes the rate.
3. **Check it** on `/admin/stripe.php` (row "CT sales tax"). It shows whether tax is on and the first characters of the rate id. If the key can't read tax rates it says so; that's fine.

What shoppers see: Stripe's checkout adds a "CT Sales Tax" line once a Connecticut shipping address is entered. Shipping is taxable in Connecticut, so while the rate is set, paid shipping appears as a "Shipping" line item in checkout (Stripe can't put a manual tax rate on a shipping option) and is taxed along with the yarn for Connecticut addresses. Free shipping still shows as "Free shipping". The order emails, the thank-you page and the admin order page show a "Sales tax (CT)" row when tax was charged. The shipping page mentions the tax.

Stripe Tax is the alternative: set `automatic_tax` to `true` after setting up Stripe Tax on the account and Stripe works out the tax for every state you register in. It overrides `ct_tax_rate` (the two can't be combined in Stripe), and shipping goes back to a normal shipping option.

## Reddit ads tracking

The Reddit Pixel and Reddit's Conversions API (CAPI) measure which Reddit ads lead to sales. Both are off until `reddit.pixel_id` is set in the config.

- **Pixel (in the browser):** every store page loads Reddit's base code and fires `PageVisit`. Product pages fire `ViewContent`; a search on the shop page fires `Search` (the search words are not sent); an add to cart fires `AddToCart` on the next page; a confirmed email sign-up fires `SignUp`; a sent contact message fires `Lead`; the thank-you page for a paid order fires `Purchase` once, with the total, item count, products and the order number as the conversion id.
- **Conversions API (from the server):** when an order is first marked paid (webhook or thank-you page), the store sends the same `Purchase` to Reddit with the same conversion id, so Reddit counts it once. It carries the order total, item count, products, the Reddit click id (`rdt_cid`) if the shopper came from an ad, the pixel's `_rdt_uuid` cookie, and the shopper's email lowercased and SHA-256 hashed. No IP address or browser details are sent. A Reddit outage never holds up the order, emails or the webhook.
- **Who's left out:** browsers sending Do Not Track or Global Privacy Control (no pixel, no click id kept, the order is never reported), bots, and logged-in admins.
- **Privacy page:** `/privacy.php` (linked in the footer) describes the Reddit tracking only while it is on.
- **Status:** admin > Visitors, at the bottom, shows whether the pixel and CAPI are on, test mode, and the last server event's result (never the token). The result is kept in `discount-yarn-reddit.json` next to the config.

Setup:
1. In Reddit Ads, open **Events Manager** and copy the pixel id (starts with `a2_`).
2. In Events Manager, open **Conversions API** and **generate an access token**. It is a secret: put it only in the server config, never in the repo, email or chat.
3. Add to the server config (see `config.sample.php`):
   ```php
   'reddit' => [
       'pixel_id'       => 'a2_xxxxxxxxxxxx',
       'capi_token'     => 'the access token',
       'capi_test_mode' => true,   // for the first test order
   ],
   ```
4. Run `schema_v11_reddit.sql` in phpMyAdmin (adds the click id, pixel id and tracking flag to orders). Until it is run the pixel works, but no purchases go to the Conversions API.
5. Deploy (Update from Remote, Deploy HEAD Commit).
6. Check: open the store with Reddit's **Pixel Helper** browser extension (in a browser without Do Not Track or Global Privacy Control, and logged out of admin) and look for PageVisit and ViewContent. Place a test order; Events Manager's **Events overview / Test events** should show the pixel Purchase and the server Purchase, and admin > Visitors should say the last server event was accepted.
7. Set `capi_test_mode` to `false` so server events count.

## How an order flows

1. Checkout re-reads prices and stock from the database (never from the browser), saves a `pending` order, and shows Stripe's payment form on `/checkout.php`. If the cart changes before paying, the shopper is sent back to the cart and a fresh checkout starts.
   - **If checkout can't start:** shoppers see a generic message. A logged-in admin sees Stripe's exact error in the same message, and it's also written to the server's error_log.
2. When Stripe reports payment, `webhook.php` (or the thank-you page, if it lands first) marks the order `paid`, subtracts stock and emails the shopper and `owner_email`. Duplicate Stripe events are ignored.
3. If two people buy the last skein at the same moment, the order is flagged **oversold** in admin and in the owner email so you can email the customer and refund the short item from the order page.
4. In admin, open the order and either buy a label (Shipping labels, above) or add tracking and click Mark as shipped. Both email the shopper.

## Security notes

- `config.php` and `uploads/*` are gitignored and excluded from deploy. Never commit them.
- `.htaccess` blocks `config.php`, `includes/`, `cron/` and `.sql` files from the web, and `uploads/.htaccess` stops scripts running from the photo folder.
- Card data never touches this server.
- Admin login is a single username and password from `config.php`, with CSRF protection and a short delay on each attempt.
