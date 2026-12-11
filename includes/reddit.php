<?php
// Reddit ads tracking: the Reddit Pixel on store pages and the Conversions
// API (CAPI) for paid orders. Everything here is off while reddit.pixel_id
// is blank in the config. Shoppers with Do Not Track or Global Privacy
// Control on, bots and logged-in admins are never tracked.
//
// The CAPI access token is a secret: it is read from the config, sent only
// in the Authorization header, and never printed, logged or saved.

declare(strict_types=1);

require_once __DIR__ . '/activity.php';   // ACTIVITY_BOT_RE

const REDDIT_CAPI_HOST = 'https://ads-api.reddit.com';
const REDDIT_CAPI_PATH = '/api/v2.0/conversions/events/';
// The click id Reddit adds to ad links (?rdt_cid=...) and the pixel's
// first-party cookie (_rdt_uuid): kept short and to a safe set of characters.
const REDDIT_ID_RE = '/^[A-Za-z0-9._~-]{1,200}$/';
// The success page reports a Purchase only this soon after payment.
const REDDIT_PURCHASE_WINDOW = 3600;

// Config values with stray spaces or quotes from copy and paste removed.
function reddit_config(string $name): string
{
    return trim((string)config('reddit.' . $name, ''), " \t\n\r\0\x0B\"'");
}

function reddit_pixel_id(): string
{
    $id = reddit_config('pixel_id');
    return preg_match('/^[A-Za-z0-9_]{4,64}$/', $id) ? $id : '';
}

function reddit_enabled(): bool
{
    return reddit_pixel_id() !== '';
}

function reddit_capi_token(): string
{
    $t = reddit_config('capi_token');
    return $t !== '' && !str_contains($t, 'CHANGE_ME') && !preg_match('/\s/', $t) ? $t : '';
}

function reddit_capi_enabled(): bool
{
    return reddit_enabled() && reddit_capi_token() !== '';
}

function reddit_test_mode(): bool
{
    return (bool)config('reddit.capi_test_mode', false);
}

// True when this browser request may be tracked: the pixel is configured,
// the visitor isn't a bot or a logged-in admin, and the browser doesn't send
// Do Not Track or Global Privacy Control.
function reddit_tracking_allowed(): bool
{
    if (PHP_SAPI === 'cli' || !reddit_enabled()) {
        return false;
    }
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '' || preg_match(ACTIVITY_BOT_RE, $ua) === 1 || !empty($_SESSION['admin'])) {
        return false;
    }
    if (trim((string)($_SERVER['HTTP_DNT'] ?? '')) === '1' || trim((string)($_SERVER['HTTP_SEC_GPC'] ?? '')) === '1') {
        return false;
    }
    return true;
}

// Keeps the Reddit click id from an ad click for the rest of the visit.
function reddit_capture_click_id(): void
{
    $cid = $_GET['rdt_cid'] ?? null;
    if (is_string($cid) && preg_match(REDDIT_ID_RE, $cid) && reddit_tracking_allowed()) {
        $_SESSION['reddit_cid'] = $cid;
    }
}

// The pixel's first-party id cookie, when it looks right.
function reddit_uuid_cookie(): string
{
    $v = $_COOKIE['_rdt_uuid'] ?? '';
    return is_string($v) && preg_match(REDDIT_ID_RE, $v) ? $v : '';
}

// Events to fire on this page, after the base code's PageVisit.
function reddit_event(string $type, array $data = []): void
{
    $GLOBALS['reddit_events'][] = [$type, $data];
}

// Money in cents as the decimal dollars Reddit expects.
function reddit_dollars(int $cents): float
{
    return round($cents / 100, 2);
}

// One product as Reddit describes it: the product page's group slug, name
// and category.
function reddit_product(array $p): array
{
    return [
        'id'       => (string)(($p['group_slug'] ?? '') !== '' ? $p['group_slug'] : ($p['slug'] ?? '')),
        'name'     => (string)($p['name'] ?? ''),
        'category' => ($p['category'] ?? 'yarn') === 'accessory' ? 'accessory' : 'yarn',
    ];
}

// Remembers an add to cart (cart.php redirects) so the next page fires it.
function reddit_remember_add_to_cart(array $p, int $qty, int $valueCents): void
{
    if ($qty > 0 && reddit_tracking_allowed()) {
        $_SESSION['reddit_add'] = ['product' => reddit_product($p), 'qty' => $qty, 'value_cents' => $valueCents];
    }
}

// The products and item count of an order, for Purchase events.
function reddit_order_products(int $orderId): array
{
    $st = db()->prepare(
        'SELECT oi.quantity, oi.name AS line_name, p.name, p.slug, p.group_slug, p.category
         FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id'
    );
    $st->execute([$orderId]);
    $products = [];
    $count = 0;
    foreach ($st->fetchAll() as $r) {
        $count += (int)$r['quantity'];
        $prod = $r['slug'] !== null ? reddit_product($r) : ['id' => '', 'name' => (string)$r['line_name'], 'category' => 'yarn'];
        $key = $prod['id'] !== '' ? $prod['id'] : $prod['name'];
        $products[$key] = $prod;
    }
    return [array_values($products), $count];
}

// Queues the pixel Purchase for a paid order on the success page, once per
// order: not again on a reload, and not for an old order link.
function reddit_purchase_event(array $order): void
{
    if (!reddit_tracking_allowed() || !in_array($order['status'], ['paid', 'shipped'], true)) {
        return;
    }
    $paidAt = $order['paid_at'] ? strtotime((string)$order['paid_at']) : false;
    $done = (array)($_SESSION['reddit_purchases'] ?? []);
    if ($paidAt === false || $paidAt < time() - REDDIT_PURCHASE_WINDOW || in_array($order['public_id'], $done, true)) {
        return;
    }
    [$products, $count] = reddit_order_products((int)$order['id']);
    reddit_event('Purchase', [
        'value'        => reddit_dollars((int)$order['total_cents']),
        'currency'     => 'USD',
        'itemCount'    => $count,
        'conversionId' => (string)$order['public_id'],
        'products'     => $products,
    ]);
    $done[] = (string)$order['public_id'];
    $_SESSION['reddit_purchases'] = array_slice($done, -10);
}

function reddit_json($value): string
{
    return (string)json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

// The pixel: Reddit's base code with init and PageVisit, then this page's
// events. Called from page_header(); prints nothing when tracking is off.
function reddit_pixel_head(): void
{
    if (!reddit_tracking_allowed()) {
        unset($_SESSION['reddit_add']);
        return;
    }
    reddit_capture_click_id();
    $add = $_SESSION['reddit_add'] ?? null;
    unset($_SESSION['reddit_add']);
    if (is_array($add)) {
        reddit_event('AddToCart', [
            'value'     => reddit_dollars((int)$add['value_cents']),
            'currency'  => 'USD',
            'itemCount' => (int)$add['qty'],
            'products'  => [$add['product']],
        ]);
    }
    $GLOBALS['reddit_pixel_on'] = true;
    echo '<script>', "\n",
        '!function(w,d){if(!w.rdt){var p=w.rdt=function(){p.sendEvent?p.sendEvent.apply(p,arguments):p.callQueue.push(arguments)};p.callQueue=[];var t=d.createElement("script");t.src="https://www.redditstatic.com/ads/pixel.js",t.async=!0;var s=d.getElementsByTagName("script")[0];s.parentNode.insertBefore(t,s)}}(window,document);', "\n",
        'rdt(\'init\',', reddit_json(reddit_pixel_id()), ',{"optOut":false,"useDecimalCurrencyValues":true});', "\n",
        'rdt(\'track\',\'PageVisit\');', "\n";
    reddit_flush_events();
    echo '</script>', "\n";
}

// Events queued after the header (none today) go out at the end of the page.
function reddit_pixel_footer(): void
{
    if (!empty($GLOBALS['reddit_pixel_on']) && !empty($GLOBALS['reddit_events'])) {
        echo '<script>';
        reddit_flush_events();
        echo '</script>', "\n";
    }
}

function reddit_flush_events(): void
{
    foreach ((array)($GLOBALS['reddit_events'] ?? []) as [$type, $data]) {
        echo 'rdt(\'track\',', reddit_json($type), $data ? ',' . reddit_json($data) : '', ');', "\n";
    }
    $GLOBALS['reddit_events'] = [];
}

// True once schema_v11_reddit.sql has added the order columns.
function reddit_has_order_columns(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            db()->query('SELECT reddit_click_id, reddit_uuid, reddit_track FROM orders WHERE 1 = 0');
            $has = true;
        } catch (Throwable $ex) {
            $has = false;
        }
    }
    return $has;
}

// Marks a new order as one Reddit may hear about (the shopper allowed
// tracking) and saves the visit's click id and pixel id, for the server
// Purchase event. Never throws: checkout must not depend on it.
function reddit_attach_to_order(int $orderId): void
{
    try {
        if (!reddit_tracking_allowed() || !reddit_has_order_columns()) {
            return;
        }
        $cid = (string)($_SESSION['reddit_cid'] ?? '');
        $uuid = reddit_uuid_cookie();
        db()->prepare('UPDATE orders SET reddit_track = 1, reddit_click_id = ?, reddit_uuid = ? WHERE id = ?')
            ->execute([$cid !== '' ? $cid : null, $uuid !== '' ? $uuid : null, $orderId]);
    } catch (Throwable $ex) {
        error_log('Reddit order attribution skipped: ' . $ex->getMessage());
    }
}

// Lowercased, trimmed, SHA-256 hex: how Reddit takes an email address.
function reddit_hash_email(string $email): string
{
    $email = strtolower(trim($email));
    return $email === '' ? '' : hash('sha256', $email);
}

// The Conversions API Purchase for a newly paid order (same conversion id
// as the pixel's, so Reddit counts it once).
function reddit_purchase_capi_event(array $order): array
{
    [$products, $count] = reddit_order_products((int)$order['id']);
    $paidAt = $order['paid_at'] ? strtotime((string)$order['paid_at']) : time();
    $event = [
        'event_at'   => gmdate('Y-m-d\TH:i:s\Z', $paidAt ?: time()),
        'event_type' => ['tracking_type' => 'Purchase'],
        'event_metadata' => [
            'conversion_id' => (string)$order['public_id'],
            'currency'      => 'USD',
            'value_decimal' => reddit_dollars((int)$order['total_cents']),
            'item_count'    => $count,
            'products'      => $products,
        ],
        'user' => [],
    ];
    if (!empty($order['reddit_click_id'])) {
        $event['click_id'] = (string)$order['reddit_click_id'];
    }
    $email = reddit_hash_email((string)$order['email']);
    if ($email !== '') {
        $event['user']['email'] = $email;
    }
    if (!empty($order['reddit_uuid'])) {
        $event['user']['uuid'] = (string)$order['reddit_uuid'];
    }
    if (!$event['user']) {
        unset($event['user']);
    }
    return $event;
}

// Reports a paid order to Reddit, only when the shopper allowed tracking at
// checkout (orders.reddit_track, from schema_v11). Never throws.
function reddit_report_purchase(array $order): void
{
    try {
        if (reddit_capi_enabled() && (int)($order['reddit_track'] ?? 0) === 1) {
            reddit_capi_send(reddit_purchase_capi_event($order));
        }
    } catch (Throwable $ex) {
        error_log('Reddit purchase report skipped: ' . $ex->getMessage());
    }
}

// Sends one event to the Conversions API. Short timeouts; never throws;
// returns true when Reddit accepted it. The result (no token, no emails) is
// saved for admin > Visitors.
function reddit_capi_send(array $event): bool
{
    $token = reddit_capi_token();
    $pixel = reddit_pixel_id();
    if ($token === '' || $pixel === '') {
        return false;
    }
    $result = [
        'at'            => date('Y-m-d H:i:s'),
        'event'         => (string)($event['event_type']['tracking_type'] ?? ''),
        'conversion_id' => (string)($event['event_metadata']['conversion_id'] ?? ''),
        'test_mode'     => reddit_test_mode(),
        'ok'            => false,
        'http'          => 0,
        'error'         => '',
    ];
    try {
        // Local tests point this at a mock server. Never set on the live site.
        $base = rtrim(getenv('REDDIT_TEST_BASE') ?: REDDIT_CAPI_HOST, '/');
        $body = json_encode(['test_mode' => reddit_test_mode(), 'events' => [$event]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $ch = curl_init($base . REDDIT_CAPI_PATH . rawurlencode($pixel));
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_USERAGENT      => 'discount-yarn-store/1.0',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $resp = curl_exec($ch);
        $result['http'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($resp === false) {
            $result['error'] = 'Network: ' . curl_error($ch);
        } elseif ($result['http'] >= 200 && $result['http'] < 300) {
            $result['ok'] = true;
        } else {
            $result['error'] = 'HTTP ' . $result['http'] . ': ' . mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags((string)$resp))), 0, 200);
        }
        curl_close($ch);
    } catch (Throwable $ex) {
        $result['error'] = $ex->getMessage();
    }
    $result['error'] = str_replace($token, '[token]', $result['error']);
    if (!$result['ok']) {
        error_log('Reddit Conversions API: ' . $result['event'] . ' not accepted. ' . $result['error']);
    }
    reddit_save_last_result($result);
    return $result['ok'];
}

// The last Conversions API result, next to the config (outside public_html).
function reddit_state_file(): string
{
    return dirname(CONFIG_FILE) . '/discount-yarn-reddit.json';
}

function reddit_save_last_result(array $result): void
{
    try {
        @file_put_contents(reddit_state_file(), json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    } catch (Throwable $ex) {
        // Status display only.
    }
}

function reddit_last_result(): ?array
{
    $f = reddit_state_file();
    $data = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($data) ? $data : null;
}
