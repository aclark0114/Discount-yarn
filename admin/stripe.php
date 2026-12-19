<?php
require __DIR__ . '/_auth.php';
require __DIR__ . '/../includes/stripe.php';

// Describes a key without revealing it: its type, mode and last 4 characters.
function key_shape(string $key, array $allowed): array
{
    if ($key === '' || str_contains($key, 'CHANGE_ME')) {
        return [false, 'Not set (still the placeholder).'];
    }
    if (preg_match('/\s/', $key)) {
        return [false, 'Contains a space or line break in the middle. Copy it again.'];
    }
    if (str_contains($key, '...') || str_contains($key, '…') || str_contains($key, '*')) {
        return [false, 'Looks like the masked version shown in the dashboard, not the full key. Create a new key and copy it right away.'];
    }
    foreach ($allowed as $prefix => $label) {
        if (str_starts_with($key, $prefix)) {
            return [true, $label . ', ending ' . substr($key, -4) . ', ' . strlen($key) . ' characters'];
        }
    }
    $seen = preg_match('/^([a-z]+_(live|test)_)/', $key, $m) ? $m[1] : substr($key, 0, 3) . '...';
    return [false, 'Starts with "' . $seen . '", which is the wrong kind of key here.'];
}

$secret = stripe_key('secret_key');
$pk = stripe_key('publishable_key');
$whsec = stripe_key('webhook_secret');

$rows = [['Config file', true, CONFIG_FILE . ' (the store reads this file; edit this one)']];
[$ok, $msg] = key_shape($secret, [
    'rk_live_' => 'Restricted live key', 'sk_live_' => 'Secret live key',
    'rk_test_' => 'Restricted test key', 'sk_test_' => 'Secret test key',
]);
if (str_starts_with($secret, 'pk_')) {
    [$ok, $msg] = [false, 'This is the publishable key. secret_key needs the secret or restricted key (sk_... or rk_...).'];
}
$rows[] = ['Secret key', $ok, $msg];
[$pkOk, $pkMsg] = key_shape($pk, ['pk_live_' => 'Publishable live key', 'pk_test_' => 'Publishable test key']);
$rows[] = ['Publishable key', $pkOk, $pkOk ? $pkMsg : $pkMsg . ' Without it, checkout uses Stripe\'s hosted page.'];
if ($ok && $pkOk) {
    $secretLive = str_contains(substr($secret, 0, 8), '_live_');
    $pkLive = str_starts_with($pk, 'pk_live_');
    $rows[] = ['Same mode', $secretLive === $pkLive, $secretLive === $pkLive
        ? 'Both ' . ($secretLive ? 'live' : 'test') . '.'
        : 'One key is live and the other is test. Use both live or both test.'];
}
[$whOk, $whMsg] = key_shape($whsec, ['whsec_' => 'Webhook signing secret']);
$rows[] = ['Webhook secret', $whOk, $whMsg];

if ($ok) {
    try {
        stripe_request('GET', 'checkout/sessions', ['limit' => 1]);
        $rows[] = ['Stripe accepts the key', true, 'Checkout Sessions can be read with this key.'];
    } catch (Throwable $ex) {
        $m = $ex->getMessage();
        $hint = stripos($m, 'Invalid API Key') !== false
            ? ' Stripe does not recognize this key at all: it was mistyped, copied from the masked dashboard view, or rolled/deleted. Create a new restricted key (Write on Checkout Sessions), copy it the moment it appears, and paste it into the config file above.'
            : (stripos($m, 'permission') !== false ? ' The key works but is missing a permission: give it Write on Checkout Sessions.' : '');
        $rows[] = ['Stripe accepts the key', false, $m . $hint];
    }
}

// Refunds from the order page need Refunds: Write on a restricted key. Only a
// read is tried here (it creates nothing); Write can't be tested without
// making a refund.
if ($ok) {
    $full = str_starts_with($secret, 'sk_');
    try {
        stripe_request('GET', 'refunds', ['limit' => 1]);
        $rows[] = ['Refunds', true, $full
            ? 'A full secret key can make refunds. (A restricted key would need Refunds: Write.)'
            : 'Reading refunds works (Refunds: Read or Write). Making refunds from the order page needs Refunds: Write; this check can\'t test Write without making a refund. If a refund says the key lacks permission: Stripe > Developers > API keys, edit the restricted key, set Refunds to Write.'];
    } catch (Throwable $ex) {
        $rows[] = ['Refunds', false, stripe_is_permission_error($ex)
            ? 'This key can\'t read refunds, so it can\'t make them either. In Stripe > Developers > API keys, edit the restricted key and set Refunds to Write.'
            : 'Could not check refunds: ' . stripe_redact_keys($ex->getMessage())];
    }
}

// Connecticut sales tax: a Tax Rate made in the Stripe Dashboard, applied
// by Checkout only to Connecticut shipping addresses.
$rateId = stripe_key('ct_tax_rate');
$rateShown = substr($rateId, 0, 8) . '...';
if (config('stripe.automatic_tax')) {
    $rows[] = ['CT sales tax', true, 'Stripe Tax (automatic_tax) is on and works out tax itself'
        . ($rateId !== '' ? ', so the ct_tax_rate (' . $rateShown . ') is not used.' : '. ct_tax_rate is not used.')];
} elseif ($rateId === '' || str_contains($rateId, 'CHANGE_ME')) {
    $rows[] = ['CT sales tax', true, 'Off. No sales tax is charged. To charge Connecticut sales tax, set stripe.ct_tax_rate (see README, Sales tax).'];
} elseif (!str_starts_with($rateId, 'txr_')) {
    $rows[] = ['CT sales tax', false, 'stripe.ct_tax_rate should be a Tax Rate id starting with txr_. Tax is off until it is fixed.'];
} else {
    $detail = 'On: ' . $rateShown . ' is added to every item and to shipping; Stripe charges it only for Connecticut shipping addresses.';
    $good = true;
    if ($ok) {
        try {
            $rate = stripe_request('GET', 'tax_rates/' . rawurlencode($rateId));
            $detail .= ' Stripe says: ' . ($rate['display_name'] ?? '') . ', ' . ($rate['percentage'] ?? '?') . '%, '
                . ($rate['country'] ?? '?') . '-' . ($rate['state'] ?? '?') . ', '
                . (!empty($rate['inclusive']) ? 'inclusive' : 'exclusive') . (empty($rate['active']) ? ', ARCHIVED' : '') . '.';
            if (!empty($rate['inclusive']) || empty($rate['active']) || ($rate['country'] ?? '') !== 'US' || ($rate['state'] ?? '') !== 'CT') {
                $good = false;
                $detail .= ' It should be active, exclusive, country US, state CT.';
            }
        } catch (Throwable $ex) {
            $detail .= ' Its settings could not be checked with this key (' . str_replace($rateId, $rateShown, $ex->getMessage()) . '). That is fine for a restricted key; check the rate in the Stripe Dashboard.';
        }
    }
    $rows[] = ['CT sales tax', $good, $detail];
}

admin_header('Stripe check');
?>
<div class="head"><h1>Stripe check</h1></div>
<p>Checks the Stripe settings in the config without showing the keys. Only the type, mode and last 4 characters are shown.</p>
<div class="table-wrap">
<table class="report">
  <tbody>
  <?php foreach ($rows as [$label, $good, $detail]): ?>
    <tr>
      <th style="width:190px"><?= e($label) ?></th>
      <td><?= $good ? '<span style="color:#2f5d50;font-weight:700">OK</span>' : '<span class="flag">Problem</span>' ?></td>
      <td><?= e($detail) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php admin_footer();
