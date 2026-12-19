<?php
// Shipping labels through Shippo (admin > order > Shipping label).
// Minimal curl client, no Composer. The API token is read from config and is
// never printed or logged. Off while shippo.api_token is blank; hidden until
// schema_v13_shipping.sql has been run. Nothing here throws into page code:
// failures come back as ['ok' => false, 'error' => '...'].

declare(strict_types=1);

const SHIPPO_RATES_TTL = 600;          // rates kept in the session for 10 minutes
const SHIPPO_LOCK_STALE_SECONDS = 120; // after this an unfinished buy can be cleared by hand
const GRAMS_PER_OZ = 28.349523125;
const SHIPPO_CUSTOM_MAX_IN = 108;        // one side, inches
const SHIPPO_CUSTOM_MAX_GIRTH_IN = 165;  // length + 2 x (width + height), carrier limit
const SHIPPO_CUSTOM_MAX_EMPTY_OZ = 320;  // empty box weight

function shippo_token(): string
{
    return trim((string)config('shippo.api_token', ''), " \t\n\r\0\x0B\"'");
}

function shippo_enabled(): bool
{
    $t = shippo_token();
    return $t !== '' && !str_contains($t, 'CHANGE_ME');
}

// Test tokens (shippo_test_...) make test labels that can't be mailed.
function shippo_test_mode(): bool
{
    return str_starts_with(shippo_token(), 'shippo_test_');
}

// True once schema_v13_shipping.sql has been run. Checked once per request.
function shippo_columns_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT ship_line1, label_transaction_id, label_lock, label_status FROM orders WHERE 1 = 0');
            $ready = true;
        } catch (Throwable $ex) {
            $ready = false;
        }
    }
    return $ready;
}

// Calls Shippo. Returns ['ok' => bool, 'status' => http status, 'data' => array|null,
// 'error' => string, 'network' => true when no answer came back (outcome unknown)].
function shippo_request(string $method, string $path, ?array $body = null): array
{
    // Local tests point this at a mock server. Never set on the live site.
    $base = rtrim(getenv('SHIPPO_TEST_BASE') ?: 'https://api.goshippo.com', '/');
    $ch = curl_init($base . '/' . ltrim($path, '/'));
    $headers = [
        'Authorization: ShippoToken ' . shippo_token(),
        'Accept: application/json',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $status === 0) {
        error_log('Shippo ' . $path . ' failed: ' . $curlError);
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Could not reach Shippo (' . $curlError . ').', 'network' => true];
    }
    $data = json_decode((string)$raw, true);
    if ($status >= 400 || !is_array($data)) {
        $msg = is_array($data) ? shippo_error_text($data) : '';
        error_log('Shippo ' . $path . ' HTTP ' . $status . ($msg !== '' ? ': ' . $msg : ''));
        return ['ok' => false, 'status' => $status, 'data' => is_array($data) ? $data : null,
            'error' => 'Shippo said no (HTTP ' . $status . ')' . ($msg !== '' ? ': ' . $msg : '.'), 'network' => $status >= 500];
    }
    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => '', 'network' => false];
}

// Flattens Shippo's error shapes (detail, messages[], field => [errors]) into one line.
function shippo_error_text(array $data): string
{
    $parts = [];
    if (isset($data['detail']) && is_string($data['detail'])) {
        $parts[] = $data['detail'];
    }
    foreach (shippo_messages($data) as $m) {
        $parts[] = $m;
    }
    if (!$parts) {
        array_walk_recursive($data, function ($v, $k) use (&$parts) {
            if (is_string($v) && count($parts) < 3) {
                $parts[] = (is_string($k) ? $k . ': ' : '') . $v;
            }
        });
    }
    return substr(implode(' ', array_unique($parts)), 0, 400);
}

// The text of a Shippo messages array ([{source, code, text}] or strings).
function shippo_messages(array $data): array
{
    $out = [];
    foreach ((array)($data['messages'] ?? []) as $m) {
        $text = is_array($m) ? trim((string)($m['text'] ?? '')) : trim((string)$m);
        if ($text !== '') {
            $src = is_array($m) ? trim((string)($m['source'] ?? '')) : '';
            $out[] = ($src !== '' ? $src . ': ' : '') . $text;
        }
    }
    return array_values(array_unique($out));
}

// Box presets from config: key => [label, length, width, height, weight_oz].
function shippo_packages(): array
{
    $out = [];
    foreach ((array)config('shippo.packages', []) as $key => $p) {
        // "custom" is the Manual entry choice on the label form, not a preset.
        if (!is_array($p) || (string)$key === 'custom') {
            continue;
        }
        $out[(string)$key] = [
            'label'     => (string)($p['label'] ?? $key),
            'length'    => (float)($p['length'] ?? 0),
            'width'     => (float)($p['width'] ?? 0),
            'height'    => (float)($p['height'] ?? 0),
            'weight_oz' => (float)($p['weight_oz'] ?? 0),
        ];
    }
    if (!$out) {
        $out['box'] = ['label' => 'Box 8 x 6 x 4 in', 'length' => 8.0, 'width' => 6.0, 'height' => 4.0, 'weight_oz' => 4.0];
    }
    return $out;
}

function shippo_default_package(): string
{
    $packages = shippo_packages();
    $key = (string)config('shippo.default_package', '');
    return isset($packages[$key]) ? $key : (string)array_key_first($packages);
}

// A number typed into a form field ("4,5" counts as 4.5), or null when it is not one.
function shippo_form_num($raw): ?float
{
    $t = trim(str_replace(',', '.', (string)$raw));
    return $t !== '' && is_numeric($t) ? (float)$t : null;
}

// "12", "10.5": a size without trailing zeros.
function shippo_num_text(float $v): string
{
    return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
}

// "Custom box 12 x 10 x 6 in" for a manual-entry box.
function shippo_custom_label(array $p): string
{
    return 'Custom box ' . shippo_num_text($p['length']) . ' x ' . shippo_num_text($p['width'])
        . ' x ' . shippo_num_text($p['height']) . ' in';
}

// Reads the Manual entry box from the label form ($_POST). Returns
// ['package' => array|null, 'errors' => [...]]; the package has the same keys
// as a preset, with weight_oz set to the empty box weight.
function shippo_custom_package(array $post): array
{
    $errors = [];
    $dims = [];
    $missing = false;
    foreach (['length' => 'custom_length', 'width' => 'custom_width', 'height' => 'custom_height'] as $k => $field) {
        $v = shippo_form_num($post[$field] ?? '');
        if ($v === null) {
            $missing = true;
            continue;
        }
        $dims[$k] = round($v, 1);
    }
    if ($missing) {
        $errors[] = 'Enter the box length, width and height in inches.';
    } elseif ($dims['length'] <= 0 || $dims['width'] <= 0 || $dims['height'] <= 0
        || max($dims) > SHIPPO_CUSTOM_MAX_IN) {
        $errors[] = 'Each box dimension must be more than 0 and at most ' . SHIPPO_CUSTOM_MAX_IN . ' inches.';
    } elseif ($dims['length'] + 2 * ($dims['width'] + $dims['height']) > SHIPPO_CUSTOM_MAX_GIRTH_IN) {
        $errors[] = 'That box is larger than carriers accept (length plus girth over ' . SHIPPO_CUSTOM_MAX_GIRTH_IN . ' inches).';
    }

    $empty = shippo_form_num($post['custom_empty_oz'] ?? '') ?? 0.0;
    if ($empty < 0 || $empty > SHIPPO_CUSTOM_MAX_EMPTY_OZ) {
        $errors[] = 'The empty box weight must be from 0 to ' . SHIPPO_CUSTOM_MAX_EMPTY_OZ . ' oz.';
    }
    if ($errors) {
        return ['package' => null, 'errors' => $errors];
    }
    $pkg = [
        'label'     => '',
        'length'    => $dims['length'],
        'width'     => $dims['width'],
        'height'    => $dims['height'],
        'weight_oz' => round($empty, 1),
    ];
    $pkg['label'] = shippo_custom_label($pkg);
    return ['package' => $pkg, 'errors' => []];
}

// Grams of yarn in the order: each item's grams per skein (or
// default_skein_grams when the product has none or is gone) times quantity.
function shippo_order_grams(int $orderId): int
{
    $default = max(1, (int)config('shippo.default_skein_grams', 100));
    $st = db()->prepare('SELECT i.quantity, p.grams FROM order_items i LEFT JOIN products p ON p.id = i.product_id WHERE i.order_id = ?');
    $st->execute([$orderId]);
    $grams = 0;
    foreach ($st->fetchAll() as $r) {
        $g = (int)($r['grams'] ?? 0);
        $grams += (int)$r['quantity'] * ($g > 0 ? $g : $default);
    }
    return $grams;
}

// Parcel weight in ounces (yarn plus packaging), rounded up to 0.1 oz.
// For the manual-entry box the packaging is $customEmptyOz.
function shippo_order_weight_oz(int $orderId, string $packageKey, ?float $customEmptyOz = null): float
{
    if ($packageKey === 'custom') {
        $packagingOz = (float)($customEmptyOz ?? 0);
    } else {
        $pkg = shippo_packages()[$packageKey] ?? ['weight_oz' => 0];
        $packagingOz = (float)$pkg['weight_oz'];
    }
    $oz = shippo_order_grams($orderId) / GRAMS_PER_OZ + $packagingOz;
    return ceil($oz * 10) / 10;
}

const SHIPPO_ADDRESS_FIELDS = ['name', 'line1', 'line2', 'city', 'state', 'zip', 'country', 'phone'];

// The ship-to address as fields. Uses the order's saved label address
// (schema_v13 columns, filled at payment or when you correct it here);
// older orders fall back to a best-effort read of the formatted address.
function shippo_order_address(array $order): array
{
    if (trim((string)($order['ship_line1'] ?? '')) !== '') {
        $a = [];
        foreach (SHIPPO_ADDRESS_FIELDS as $f) {
            $a[$f] = (string)($order['ship_' . $f] ?? '');
        }
        if ($a['name'] === '') {
            $a['name'] = (string)$order['name'];
        }
        $a['country'] = $a['country'] !== '' ? $a['country'] : 'US';
        $a['parsed'] = false;
        return $a;
    }
    return shippo_parse_address((string)($order['shipping_address'] ?? ''), (string)($order['name'] ?? ''));
}

// Best-effort read of the formatted address fulfill_from_session saves:
// name, line1, line2, "City, ST 12345", country (each on its own line,
// blank lines dropped). Anything it can't place goes in line2 for review.
function shippo_parse_address(string $formatted, string $name): array
{
    $a = array_fill_keys(SHIPPO_ADDRESS_FIELDS, '');
    $a['name'] = $name;
    $a['country'] = 'US';
    $a['parsed'] = true;
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $formatted) ?: []), fn($l) => $l !== ''));
    if (!$lines) {
        return $a;
    }
    $last = end($lines);
    if (preg_match('/^[A-Z]{2}$/', $last) || preg_match('/^(united states( of america)?|usa?)$/i', $last)) {
        $a['country'] = strlen($last) === 2 ? strtoupper($last) : 'US';
        array_pop($lines);
    }
    foreach ($lines as $i => $l) {
        if (preg_match('/^(.+?),?\s+([A-Za-z]{2})\s+(\d{5}(?:-\d{4})?)$/', $l, $m)) {
            $a['city'] = rtrim(trim($m[1]), ',');
            $a['state'] = strtoupper($m[2]);
            $a['zip'] = $m[3];
            unset($lines[$i]);
            break;
        }
    }
    $lines = array_values($lines);
    if ($lines && $name !== '' && strcasecmp($lines[0], $name) === 0) {
        array_shift($lines);
    } elseif ($lines && count($lines) >= 2 && !preg_match('/\d/', $lines[0])) {
        // A first line without digits above a street line is usually the name.
        $a['name'] = $lines[0];
        array_shift($lines);
    }
    $a['line1'] = (string)array_shift($lines);
    $a['line2'] = implode(', ', $lines);
    return $a;
}

// Cleans address fields from the label form. Returns [address, errors].
function shippo_address_from_post(array $post): array
{
    $a = [];
    foreach (SHIPPO_ADDRESS_FIELDS as $f) {
        $a[$f] = substr(trim(preg_replace('/\s+/', ' ', (string)($post['ship_' . $f] ?? ''))), 0, $f === 'line1' || $f === 'line2' || $f === 'name' ? 200 : 80);
    }
    $a['state'] = strtoupper($a['state']);
    $a['country'] = strtoupper($a['country'] ?: 'US');
    $errors = [];
    foreach (['name' => 'Name', 'line1' => 'Street', 'city' => 'City', 'zip' => 'ZIP'] as $f => $label) {
        if ($a[$f] === '') {
            $errors[] = $label . ' is required.';
        }
    }
    if (!preg_match('/^[A-Z]{2}$/', $a['country'])) {
        $errors[] = 'Country must be a 2-letter code such as US.';
    }
    if ($a['country'] === 'US' && !preg_match('/^[A-Z]{2}$/', $a['state'])) {
        $errors[] = 'State must be a 2-letter code such as CT.';
    }
    return [$a, $errors];
}

// Saves the label address on the order (the formatted shipping_address the
// customer entered is left as it was).
function shippo_save_order_address(int $orderId, array $a): void
{
    db()->prepare('UPDATE orders SET ship_name = ?, ship_line1 = ?, ship_line2 = ?, ship_city = ?, ship_state = ?, ship_zip = ?, ship_country = ?, ship_phone = ? WHERE id = ?')
        ->execute([$a['name'], $a['line1'], $a['line2'], $a['city'], $a['state'], $a['zip'], $a['country'], $a['phone'], $orderId]);
}

// The structured address from a Stripe Checkout Session, for fulfill_from_session().
function shippo_address_from_stripe(?array $ship, array $customer): array
{
    $addr = is_array($ship) ? ($ship['address'] ?? []) : [];
    return [
        'name'    => (string)($ship['name'] ?? $customer['name'] ?? ''),
        'line1'   => (string)($addr['line1'] ?? ''),
        'line2'   => (string)($addr['line2'] ?? ''),
        'city'    => (string)($addr['city'] ?? ''),
        'state'   => (string)($addr['state'] ?? ''),
        'zip'     => (string)($addr['postal_code'] ?? ''),
        'country' => (string)($addr['country'] ?? ''),
        'phone'   => (string)($ship['phone'] ?? $customer['phone'] ?? ''),
    ];
}

function shippo_address_payload(array $a, ?string $email = null): array
{
    $out = [
        'name'    => $a['name'],
        'street1' => $a['line1'],
        'city'    => $a['city'],
        'state'   => $a['state'],
        'zip'     => $a['zip'],
        'country' => $a['country'] ?: 'US',
    ];
    foreach (['company' => $a['company'] ?? '', 'street2' => $a['line2'] ?? '', 'phone' => $a['phone'] ?? '', 'email' => $email ?? ''] as $k => $v) {
        if (trim((string)$v) !== '') {
            $out[$k] = (string)$v;
        }
    }
    return $out;
}

function shippo_from_address(): array
{
    $f = (array)config('shippo.from', []);
    return [
        'name'    => (string)($f['name'] ?? ''),
        'company' => (string)($f['company'] ?? ''),
        'line1'   => (string)($f['street1'] ?? ''),
        'line2'   => (string)($f['street2'] ?? ''),
        'city'    => (string)($f['city'] ?? ''),
        'state'   => (string)($f['state'] ?? ''),
        'zip'     => (string)($f['zip'] ?? ''),
        'country' => (string)($f['country'] ?? 'US'),
        'phone'   => (string)($f['phone'] ?? ''),
        'email'   => (string)($f['email'] ?? ''),
    ];
}

function shippo_from_ready(): bool
{
    $f = shippo_from_address();
    return $f['line1'] !== '' && $f['city'] !== '' && $f['zip'] !== '' && ($f['name'] !== '' || $f['company'] !== '');
}

// Rate amount in cents ("4.87" => 487).
function shippo_amount_cents($amount): int
{
    return (int)round((float)$amount * 100);
}

// Asks Shippo for rates. Returns ['ok', 'error', 'shipment_id', 'rates' => [...], 'messages' => [...]].
// Each rate: id, carrier, service, token, cents, currency, days, terms.
// A manual-entry box comes in as $customPackage (see shippo_custom_package()).
function shippo_get_rates(array $order, string $packageKey, float $weightOz, array $to, ?array $customPackage = null): array
{
    if ($customPackage === null) {
        $packages = shippo_packages();
        if (!isset($packages[$packageKey])) {
            return ['ok' => false, 'error' => 'Unknown package.'];
        }
    }
    if (!shippo_from_ready()) {
        return ['ok' => false, 'error' => 'Add the ship-from address (shippo.from) to the config first.'];
    }
    $pkg = $customPackage ?? $packages[$packageKey];
    $from = shippo_from_address();
    $body = [
        'address_from' => shippo_address_payload($from, $from['email']),
        'address_to'   => shippo_address_payload($to),
        'parcels'      => [[
            'length'        => (string)$pkg['length'],
            'width'         => (string)$pkg['width'],
            'height'        => (string)$pkg['height'],
            'distance_unit' => 'in',
            'weight'        => (string)$weightOz,
            'mass_unit'     => 'oz',
        ]],
        'metadata' => 'Order ' . strtoupper((string)$order['public_id']),
        'async'    => false,
    ];
    $res = shippo_request('POST', 'shipments', $body);
    if (!$res['ok']) {
        return ['ok' => false, 'error' => $res['error']];
    }
    $data = $res['data'];
    $rates = [];
    foreach ((array)($data['rates'] ?? []) as $r) {
        if (!is_array($r) || empty($r['object_id'])) {
            continue;
        }
        $rates[] = [
            'id'       => (string)$r['object_id'],
            'carrier'  => (string)($r['provider'] ?? ''),
            'service'  => (string)($r['servicelevel']['name'] ?? ''),
            'token'    => (string)($r['servicelevel']['token'] ?? ''),
            'cents'    => shippo_amount_cents($r['amount'] ?? 0),
            'currency' => strtoupper((string)($r['currency'] ?? 'USD')),
            'days'     => isset($r['estimated_days']) && $r['estimated_days'] !== null ? (int)$r['estimated_days'] : null,
            'terms'    => (string)($r['duration_terms'] ?? ''),
        ];
    }
    usort($rates, fn($a, $b) => $a['cents'] <=> $b['cents']);
    $messages = shippo_messages($data);
    if (!$rates) {
        return ['ok' => false, 'error' => 'Shippo returned no rates.' . ($messages ? ' ' . implode(' ', $messages) : ' Check the address and package.')];
    }
    return [
        'ok'          => true,
        'error'       => '',
        'shipment_id' => (string)($data['object_id'] ?? ''),
        'rates'       => $rates,
        'messages'    => $messages,
    ];
}

// Display name for a rate: "USPS Ground Advantage".
function shippo_rate_name(array $rate): string
{
    $service = $rate['service'];
    if ($rate['carrier'] !== '' && stripos($service, $rate['carrier']) !== 0) {
        $service = $rate['carrier'] . ' ' . $service;
    }
    return trim($service);
}

function shippo_rate_price(array $rate): string
{
    return $rate['currency'] === 'USD' ? money($rate['cents']) : number_format($rate['cents'] / 100, 2) . ' ' . $rate['currency'];
}

function shippo_preferred(array $rate): bool
{
    return in_array($rate['token'], (array)config('shippo.preferred_services', []), true);
}

// Session cache of the last rates fetched for each order.
function shippo_rates_cache_put(int $orderId, array $result, string $packageKey, float $weightOz, ?array $customPackage = null): void
{
    $_SESSION['shippo_rates'][$orderId] = [
        'nonce'       => bin2hex(random_bytes(16)),
        'at'          => time(),
        'shipment_id' => $result['shipment_id'],
        'rates'       => $result['rates'],
        'messages'    => $result['messages'],
        'package'     => $packageKey,
        'weight_oz'   => $weightOz,
        'custom'      => $customPackage,
    ];
}

function shippo_rates_cache_get(int $orderId): ?array
{
    $c = $_SESSION['shippo_rates'][$orderId] ?? null;
    if (!is_array($c) || time() - (int)($c['at'] ?? 0) > SHIPPO_RATES_TTL) {
        unset($_SESSION['shippo_rates'][$orderId]);
        return null;
    }
    return $c;
}

function shippo_rates_cache_clear(int $orderId): void
{
    unset($_SESSION['shippo_rates'][$orderId]);
}

// Takes the buy lock. Only one request can hold it, and never once the order
// has a label. Returns the lock token, or null.
function shippo_lock(int $orderId): ?string
{
    $token = bin2hex(random_bytes(8));
    $st = db()->prepare('UPDATE orders SET label_lock = ?, label_lock_at = ? WHERE id = ? AND label_transaction_id IS NULL AND label_lock IS NULL');
    $st->execute([$token, date('Y-m-d H:i:s'), $orderId]);
    return $st->rowCount() === 1 ? $token : null;
}

function shippo_unlock(int $orderId, string $token): void
{
    db()->prepare('UPDATE orders SET label_lock = NULL, label_lock_at = NULL WHERE id = ? AND label_lock = ?')->execute([$orderId, $token]);
}

// Buys the label for a rate. The caller has checked the rate came from this
// order's last rates. Returns ['ok', 'error', 'kept_lock' => bool].
// On success the label fields are saved; the caller marks the order shipped.
function shippo_buy_label(array $order, array $rate): array
{
    $id = (int)$order['id'];
    if (!empty($order['label_transaction_id'])) {
        return ['ok' => false, 'error' => 'This order already has a label. It was not bought again.', 'kept_lock' => false];
    }
    $lock = shippo_lock($id);
    if ($lock === null) {
        return ['ok' => false, 'error' => 'A label for this order is already bought or being bought. Nothing was charged again.', 'kept_lock' => false];
    }
    $res = shippo_request('POST', 'transactions', [
        'rate'            => $rate['id'],
        'label_file_type' => (string)config('shippo.label_format', 'PDF_4x6'),
        'metadata'        => 'Order ' . strtoupper((string)$order['public_id']),
        'async'           => false,
    ]);
    if (!$res['ok']) {
        if ($res['network']) {
            // No clear answer: Shippo may have made the label. Keep the lock
            // so it can't be bought twice; the order page explains what to check.
            return ['ok' => false, 'error' => $res['error'] . ' Shippo may or may not have made the label. Check Shippo > Transactions before trying again.', 'kept_lock' => true];
        }
        shippo_unlock($id, $lock);
        return ['ok' => false, 'error' => $res['error'], 'kept_lock' => false];
    }
    $t = $res['data'];
    $status = strtoupper((string)($t['status'] ?? ''));
    if ($status !== 'SUCCESS' || empty($t['object_id'])) {
        shippo_unlock($id, $lock);
        $msgs = shippo_messages($t);
        return ['ok' => false, 'error' => 'Shippo could not make the label' . ($status !== '' ? ' (' . $status . ')' : '') . ($msgs ? ': ' . implode(' ', $msgs) : '.'), 'kept_lock' => false];
    }
    $labelUrl = shippo_safe_url((string)($t['label_url'] ?? ''));
    $trackUrl = shippo_safe_url((string)($t['tracking_url_provider'] ?? ''));
    $st = db()->prepare(
        "UPDATE orders SET label_transaction_id = ?, label_url = ?, label_tracking_url = ?, label_carrier = ?, label_service = ?,
         label_cost_cents = ?, label_created_at = ?, label_status = 'purchased', label_test = ?, label_lock = NULL, label_lock_at = NULL,
         tracking_number = ? WHERE id = ? AND label_lock = ?"
    );
    $st->execute([
        (string)$t['object_id'], $labelUrl, $trackUrl, $rate['carrier'], $rate['service'],
        $rate['cents'], date('Y-m-d H:i:s'), shippo_test_mode() ? 1 : 0,
        substr((string)($t['tracking_number'] ?? ''), 0, 120), $id, $lock,
    ]);
    return ['ok' => true, 'error' => '', 'kept_lock' => false, 'tracking_number' => (string)($t['tracking_number'] ?? ''), 'tracking_url' => $trackUrl];
}

// Asks Shippo to refund (void) an unused label. Refunds are reviewed by the
// carrier and can take days; only labels that were never scanned qualify.
function shippo_refund_label(array $order): array
{
    $id = (int)$order['id'];
    if (empty($order['label_transaction_id']) || ($order['label_status'] ?? '') !== 'purchased') {
        return ['ok' => false, 'error' => 'There is no active label to void.'];
    }
    $res = shippo_request('POST', 'refunds', ['transaction' => (string)$order['label_transaction_id'], 'async' => false]);
    if (!$res['ok']) {
        return ['ok' => false, 'error' => $res['error']];
    }
    $status = strtoupper((string)($res['data']['status'] ?? ''));
    if ($status === 'ERROR') {
        $msgs = shippo_messages($res['data']);
        return ['ok' => false, 'error' => 'Shippo refused the refund' . ($msgs ? ': ' . implode(' ', $msgs) : '.')];
    }
    $new = $status === 'SUCCESS' ? 'refunded' : 'refund_pending';
    db()->prepare("UPDATE orders SET label_status = ? WHERE id = ? AND label_status = 'purchased'")->execute([$new, $id]);
    return ['ok' => true, 'error' => '', 'status' => $new];
}

// After a void: notes the old label in admin notes and clears the label
// fields so a replacement can be bought. The tracking number is left alone.
function shippo_clear_voided_label(array $order): bool
{
    if (!in_array($order['label_status'] ?? '', ['refund_pending', 'refunded'], true)) {
        return false;
    }
    $note = 'Voided label ' . date('M j, Y') . ': ' . trim($order['label_carrier'] . ' ' . $order['label_service'])
        . ', ' . money((int)$order['label_cost_cents']) . ', tracking ' . ($order['tracking_number'] ?: 'none')
        . ', Shippo transaction ' . $order['label_transaction_id'] . ' (' . str_replace('_', ' ', $order['label_status']) . ').';
    $notes = trim((string)$order['admin_notes']);
    $st = db()->prepare(
        'UPDATE orders SET admin_notes = ?, label_transaction_id = NULL, label_url = NULL, label_tracking_url = NULL, label_carrier = NULL,
         label_service = NULL, label_cost_cents = NULL, label_created_at = NULL, label_status = NULL, label_test = 0
         WHERE id = ? AND label_transaction_id = ?'
    );
    $st->execute([$notes === '' ? $note : $notes . "\n" . $note, (int)$order['id'], $order['label_transaction_id']]);
    return $st->rowCount() === 1;
}

// Only http(s) links are kept (they are shown as links in admin and email).
function shippo_safe_url(string $url): string
{
    return preg_match('#^https?://#i', $url) ? substr($url, 0, 500) : '';
}
