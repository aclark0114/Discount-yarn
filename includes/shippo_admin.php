<?php
// The "Shipping label" section of admin/order.php: get Shippo rates, buy a
// label, print it, void it. Loaded only by admin pages (after _auth.php).

declare(strict_types=1);

require_once __DIR__ . '/shippo.php';

function shippo_label_error(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['shippo_label_error'] = $message;
        return null;
    }
    $m = $_SESSION['shippo_label_error'] ?? null;
    unset($_SESSION['shippo_label_error']);
    return $m;
}

// True while the order can get a (first or replacement) label here.
function shippo_can_buy(array $order): bool
{
    return in_array($order['status'], ['paid', 'shipped'], true) && empty($order['label_transaction_id']);
}

// Handles the label forms. The caller has run csrf_check(). Never throws.
function shippo_admin_post(array $order, string $action): void
{
    if (!shippo_enabled() || !shippo_columns_ready()) {
        shippo_label_error('Shipping labels are not set up yet.');
        return;
    }
    $id = (int)$order['id'];
    try {
        switch ($action) {
            case 'rates':
                shippo_admin_rates($order);
                return;
            case 'buy':
                shippo_admin_buy($order);
                return;
            case 'void':
                $r = shippo_refund_label($order);
                if ($r['ok']) {
                    flash($r['status'] === 'refunded'
                        ? 'Label voided. Shippo accepted the refund.'
                        : 'Refund requested. Shippo and the carrier review it, which can take a couple of weeks. Do not use this label.');
                } else {
                    shippo_label_error($r['error']);
                }
                return;
            case 'replace':
                if (shippo_clear_voided_label($order)) {
                    flash('The voided label was noted in the order notes. You can buy a new label below.');
                }
                return;
            case 'unlock':
                $at = strtotime((string)($order['label_lock_at'] ?? '')) ?: 0;
                if (!empty($order['label_lock']) && time() - $at >= SHIPPO_LOCK_STALE_SECONDS) {
                    db()->prepare('UPDATE orders SET label_lock = NULL, label_lock_at = NULL WHERE id = ? AND label_transaction_id IS NULL')->execute([$id]);
                    flash('Cleared. You can get rates and buy a label again.');
                }
                return;
        }
    } catch (Throwable $ex) {
        error_log('Shipping label ' . $action . ' failed: ' . $ex->getMessage());
        shippo_label_error('Something went wrong (' . $ex->getMessage() . ').');
    }
}

function shippo_admin_rates(array $order): void
{
    $id = (int)$order['id'];
    if (!shippo_can_buy($order)) {
        shippo_label_error('This order already has a label.');
        return;
    }
    $packages = shippo_packages();
    $package = (string)($_POST['package'] ?? '');
    if (!isset($packages[$package])) {
        shippo_label_error('Choose a package.');
        return;
    }
    $weight = round((float)str_replace(',', '.', (string)($_POST['weight_oz'] ?? '')), 1);
    if ($weight <= 0 || $weight > 1120) {
        shippo_label_error('Enter the weight in ounces (more than 0, at most 1120 oz / 70 lb).');
        return;
    }
    [$address, $errors] = shippo_address_from_post($_POST);
    // Corrections are kept on the order even when Shippo then says no.
    shippo_save_order_address($id, $address);
    if ($errors) {
        shippo_label_error(implode(' ', $errors));
        return;
    }
    $result = shippo_get_rates($order, $package, $weight, $address);
    if (!$result['ok']) {
        shippo_rates_cache_clear($id);
        shippo_label_error($result['error']);
        return;
    }
    shippo_rates_cache_put($id, $result, $package, $weight);
}

function shippo_admin_buy(array $order): void
{
    $id = (int)$order['id'];
    if (!shippo_can_buy($order)) {
        shippo_label_error('This order already has a label. Nothing was bought.');
        return;
    }
    $cache = shippo_rates_cache_get($id);
    $nonce = (string)($_POST['rates_nonce'] ?? '');
    if (!$cache || $nonce === '' || !hash_equals((string)$cache['nonce'], $nonce)) {
        shippo_label_error('Those rates are out of date. Get rates again, then buy.');
        return;
    }
    $rateId = (string)($_POST['rate_id'] ?? '');
    $rate = null;
    foreach ($cache['rates'] as $r) {
        if (hash_equals($r['id'], $rateId)) {
            $rate = $r;
        }
    }
    if ($rate === null) {
        shippo_label_error('That rate is not one of the rates fetched for this order. Get rates again.');
        return;
    }
    // One use per fetch: a replayed or double-submitted form finds no rates.
    shippo_rates_cache_clear($id);
    $buy = shippo_buy_label($order, $rate);
    if (!$buy['ok']) {
        shippo_label_error($buy['error']);
        return;
    }
    $notify = !empty($_POST['notify']);
    $tracking = substr($buy['tracking_number'], 0, 120);
    $msg = 'Label bought: ' . shippo_rate_name($rate) . ', ' . shippo_rate_price($rate) . '.';
    if ($order['status'] === 'paid') {
        $msg .= ' ' . order_mark_shipped($id, $tracking, null, $notify, $buy['tracking_url'] ?: null);
    } elseif ($notify) {
        // A replacement label on an order already marked shipped.
        $msg .= send_shipping_notice(order_by_id($id), $buy['tracking_url'] ?: null)
            ? ' New tracking emailed to the customer.'
            : ' The shipping email did not send. Check the Postmark settings and error_log.';
    }
    flash(trim($msg));
}

// Renders the section. Shows nothing while Shippo is not configured.
function shippo_admin_section(array $order): void
{
    if (!shippo_enabled() || !in_array($order['status'], ['paid', 'shipped'], true)) {
        return;
    }
    $id = (int)$order['id'];
    echo '<section class="label-box" id="label"><h2>Shipping label</h2>';
    if (!shippo_columns_ready()) {
        echo '<p class="notice">Run <code>schema_v13_shipping.sql</code> in phpMyAdmin to turn on shipping labels.</p></section>';
        return;
    }
    if (shippo_test_mode()) {
        echo '<p class="label-test">Shippo test mode: labels bought here are test labels, not valid for shipping, and nothing is charged.</p>';
    }
    $error = shippo_label_error();
    if ($error !== null) {
        echo '<p class="error" role="alert">' . e($error) . '</p>';
    }

    if (!empty($order['label_transaction_id'])) {
        shippo_admin_label_view($order);
        echo '</section>';
        return;
    }
    if (!empty($order['label_lock'])) {
        $at = strtotime((string)$order['label_lock_at']) ?: time();
        echo '<div class="error"><p>A label purchase started ' . e(date('M j, g:ia', $at)) . ' and has not finished.</p>';
        if (time() - $at >= SHIPPO_LOCK_STALE_SECONDS) {
            echo '<p>Open Shippo &gt; Transactions and look for a label for order #' . e(strtoupper($order['public_id']))
                . '. If there is one, use it there (print it and add the tracking number below). If there is none, clear this and buy again.</p>'
                . '<form method="post" action="/admin/order.php?id=' . $id . '">' . csrf_field()
                . '<button type="submit" name="label_action" value="unlock" class="danger">No label in Shippo: clear and allow buying</button></form>';
        } else {
            echo '<p>Refresh this page in a minute.</p>';
        }
        echo '</div></section>';
        return;
    }
    if ($order['status'] === 'shipped') {
        echo '<details class="label-later"><summary>Buy a label for this order (already marked shipped)</summary>';
        shippo_admin_buy_form($order);
        echo '</details></section>';
        return;
    }
    shippo_admin_buy_form($order);
    echo '</section>';
}

function shippo_admin_label_view(array $order): void
{
    $id = (int)$order['id'];
    $status = (string)$order['label_status'];
    $name = trim($order['label_carrier'] . ' ' . (stripos((string)$order['label_service'], (string)$order['label_carrier']) === 0 ? substr((string)$order['label_service'], strlen((string)$order['label_carrier'])) : $order['label_service']));
    echo '<div class="label-done">';
    if ((int)$order['label_test']) {
        echo '<p class="label-test">Test label, not valid for shipping.</p>';
    }
    echo '<dl class="label-facts">'
        . '<dt>Service</dt><dd>' . e($name) . '</dd>'
        . '<dt>Cost</dt><dd>' . money((int)$order['label_cost_cents']) . '</dd>'
        . '<dt>Tracking</dt><dd>' . ($order['tracking_number']
            ? ($order['label_tracking_url'] ? '<a href="' . e($order['label_tracking_url']) . '" target="_blank" rel="noopener">' . e($order['tracking_number']) . '</a>' : e($order['tracking_number']))
            : 'None yet') . '</dd>'
        . '<dt>Bought</dt><dd>' . e(date('M j, Y g:ia', strtotime((string)$order['label_created_at']))) . '</dd>'
        . '<dt>Status</dt><dd>' . e(['purchased' => 'Ready to use', 'refund_pending' => 'Void requested (refund pending)', 'refunded' => 'Voided (refunded)'][$status] ?? $status) . '</dd>'
        . '</dl>';
    echo '<div class="actions">';
    if ($status === 'purchased' && $order['label_url']) {
        echo '<a class="btn" href="' . e($order['label_url']) . '" target="_blank" rel="noopener">Print label</a>';
    }
    echo '</div>';
    if ($status === 'purchased') {
        echo '<details class="label-void"><summary>Void label</summary>'
            . '<form method="post" action="/admin/order.php?id=' . $id . '">' . csrf_field()
            . '<p>Only for a label that was never used or scanned. Shippo asks the carrier for a refund of '
            . money((int)$order['label_cost_cents']) . '; that can take a couple of weeks and can be refused. Do not mail the package with this label after voiding.</p>'
            . '<button type="submit" name="label_action" value="void" class="danger">Yes, void this label</button></form></details>';
    } else {
        echo '<form method="post" action="/admin/order.php?id=' . $id . '" class="label-replace">' . csrf_field()
            . '<button type="submit" name="label_action" value="replace">Buy a replacement label</button>'
            . ' <span class="muted-note">The voided label is noted in the order notes.</span></form>';
    }
    echo '</div>';
}

// "Box 8 x 6 x 4 in, about 4 oz empty"; the size is added when the label lacks it.
function shippo_package_text(array $p): string
{
    $n = fn(float $v) => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    $size = $n($p['length']) . ' x ' . $n($p['width']) . ' x ' . $n($p['height']) . ' in';
    $text = str_contains($p['label'], $size) ? $p['label'] : $p['label'] . ' (' . $size . ')';
    return $text . ', ' . $n($p['weight_oz']) . ' oz empty';
}

function shippo_admin_buy_form(array $order): void
{
    $id = (int)$order['id'];
    $cache = shippo_rates_cache_get($id);
    $packages = shippo_packages();
    $package = $cache['package'] ?? shippo_default_package();
    $weight = $cache['weight_oz'] ?? shippo_order_weight_oz($id, $package);
    $a = shippo_order_address($order);
    $grams = shippo_order_grams($id);
    // Package weights for the script that updates the weight when the package changes.
    $yarnOz = $grams / GRAMS_PER_OZ;

    if (!shippo_from_ready()) {
        echo '<p class="error">Add the ship-from address (<code>shippo.from</code>) to the config before buying labels.</p>';
    }
    echo '<form method="post" action="/admin/order.php?id=' . $id . '#label" class="edit label-form" id="label-form">' . csrf_field();
    echo '<div class="cols"><label>Package <select name="package" id="label-package">';
    foreach ($packages as $key => $p) {
        echo '<option value="' . e($key) . '" data-oz="' . e((string)$p['weight_oz']) . '"' . ($key === $package ? ' selected' : '') . '>'
            . e(shippo_package_text($p)) . '</option>';
    }
    echo '</select></label>';
    echo '<label>Weight (oz) <input name="weight_oz" id="label-weight" inputmode="decimal" value="' . e(rtrim(rtrim(number_format((float)$weight, 1, '.', ''), '0'), '.')) . '" data-yarn-oz="' . e((string)round($yarnOz, 3)) . '">'
        . '<small class="muted-note">Yarn ' . (int)$grams . ' g (' . e(number_format($yarnOz, 1)) . ' oz) plus the package. Weigh the parcel if you can.</small></label></div>';

    echo '<fieldset class="label-address"><legend>Ship to</legend>';
    if (!empty($a['parsed'])) {
        echo '<p class="muted-note">Read from the order\'s address text. Check each field.</p>';
    }
    $fields = [
        'name' => ['Name', 'name'], 'line1' => ['Street', 'address-line1'], 'line2' => ['Apt, suite (optional)', 'address-line2'],
        'city' => ['City', 'address-level2'], 'state' => ['State', 'address-level1'], 'zip' => ['ZIP', 'postal-code'],
        'country' => ['Country', 'country'], 'phone' => ['Phone (optional)', 'tel'],
    ];
    echo '<div class="label-grid">';
    foreach ($fields as $f => [$label, $ac]) {
        echo '<label class="lf-' . $f . '">' . e($label) . ' <input name="ship_' . $f . '" value="' . e($a[$f] ?? '') . '" autocomplete="off"></label>';
    }
    echo '</div><p class="muted-note">Changes are saved on this order for its label. The address under Ship to stays as the customer entered it.</p></fieldset>';
    echo '<div class="actions"><button type="submit" name="label_action" value="rates">' . ($cache ? 'Get new rates' : 'Get rates') . '</button></div>';
    echo '</form>';

    if ($cache) {
        echo '<div class="rates" id="label-rates"><h3>Rates for ' . e($packages[$cache['package']]['label'] ?? $cache['package']) . ', ' . e(number_format((float)$cache['weight_oz'], 1)) . ' oz</h3>';
        foreach ($cache['messages'] as $m) {
            echo '<p class="muted-note">Shippo: ' . e($m) . '</p>';
        }
        echo '<ul class="rate-list">';
        foreach ($cache['rates'] as $r) {
            $pref = shippo_preferred($r);
            $name = shippo_rate_name($r);
            $price = shippo_rate_price($r);
            $days = $r['days'] !== null ? $r['days'] . ($r['days'] === 1 ? ' day' : ' days') : ($r['terms'] !== '' ? $r['terms'] : 'No estimate');
            echo '<li class="rate' . ($pref ? ' preferred' : '') . '">'
                . '<div class="rate-info"><strong>' . e($name) . '</strong>' . ($pref ? ' <span class="rate-pref">Preferred</span>' : '')
                . '<small>' . e($days) . '</small></div>'
                . '<div class="rate-price">' . e($price) . '</div>'
                . '<details class="rate-buy"><summary class="btn">Buy this label</summary>'
                . '<form method="post" action="/admin/order.php?id=' . $id . '" class="rate-confirm">' . csrf_field()
                . '<input type="hidden" name="label_action" value="buy">'
                . '<input type="hidden" name="rate_id" value="' . e($r['id']) . '">'
                . '<input type="hidden" name="rates_nonce" value="' . e($cache['nonce']) . '">'
                . '<p>Buy ' . e($name) . ' for ' . e($price) . '? This charges your Shippo account' . (shippo_test_mode() ? ' (test mode: no charge)' : '') . '.</p>'
                . ($order['status'] === 'paid' ? '<p class="muted-note">The order is then marked shipped with the tracking number.</p>' : '')
                . '<label class="check"><input type="checkbox" name="notify" value="1" checked> Email the customer</label>'
                . '<div class="actions"><button type="submit">Yes, buy label</button> <button type="button" class="secondary rate-cancel">Cancel</button></div>'
                . '</form></details></li>';
        }
        echo '</ul><p class="muted-note">Rates are good for about 10 minutes. Get new rates after changing the package, weight or address.</p></div>';
    }
    ?>
<script>
(function () {
  var pkg = document.getElementById('label-package');
  var w = document.getElementById('label-weight');
  if (pkg && w) {
    pkg.addEventListener('change', function () {
      var oz = parseFloat(w.getAttribute('data-yarn-oz')) + parseFloat(pkg.options[pkg.selectedIndex].getAttribute('data-oz') || '0');
      w.value = (Math.ceil(oz * 10) / 10).toString();
    });
  }
  // One open confirmation at a time; a submitted buy can't be clicked twice.
  var boxes = document.querySelectorAll('.rate-buy');
  boxes.forEach(function (d) {
    d.addEventListener('toggle', function () {
      if (d.open) { boxes.forEach(function (o) { if (o !== d) { o.open = false; } }); }
    });
  });
  document.querySelectorAll('.rate-cancel').forEach(function (c) {
    c.addEventListener('click', function () { c.closest('details').open = false; });
  });
  document.querySelectorAll('.rate-confirm').forEach(function (f) {
    f.addEventListener('submit', function () {
      document.querySelectorAll('.rate-confirm button').forEach(function (b) { b.disabled = true; });
      var b = f.querySelector('button[type="submit"]');
      b.textContent = 'Buying...';
    });
  });
})();
</script>
<?php
}
