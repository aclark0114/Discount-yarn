<?php
// Stripe refunds from the order page: selected items, the whole order or a
// custom amount (schema_v14). Every amount is worked out here from the
// database; the browser's total is only a preview. Loaded by admin pages and
// by webhook.php (refund_webhook_update only).

declare(strict_types=1);

require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/order_messages.php';

// Our reason => [label, Stripe reason or null]. Stripe accepts only
// duplicate, fraudulent and requested_by_customer; the others send none.
const REFUND_REASONS = [
    'unavailable' => ['Item unavailable', null],
    'customer'    => ['Customer request', 'requested_by_customer'],
    'damaged'     => ['Damaged or wrong item', 'requested_by_customer'],
    'other'       => ['Other', null],
];

const REFUND_PERMISSION_HELP = 'Stripe refused: the API key in the config is not allowed to make refunds. Nothing was refunded. '
    . 'In Stripe, go to Developers > API keys, edit the restricted key the store uses, set Refunds to Write and save. Then try again.';

function refunds_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT refunded_cents, refund_status FROM orders WHERE 1 = 0');
            db()->query('SELECT id, order_id, stripe_refund_id, amount_cents, items, shipping_cents, tax_cents, reason, description, note, status, error, idempotency_key, created_at, updated_at FROM order_refunds WHERE 1 = 0');
            $ready = true;
        } catch (Throwable $ex) {
            $ready = false;
        }
    }
    return $ready;
}

function refund_allowed(array $order): bool
{
    return in_array($order['status'], ['paid', 'shipped'], true) && trim((string)$order['stripe_payment_intent']) !== '';
}

function refunds_for(int $orderId): array
{
    $st = db()->prepare('SELECT * FROM order_refunds WHERE order_id = ? ORDER BY id DESC');
    $st->execute([$orderId]);
    return $st->fetchAll();
}

// What is already refunded and what is left. Rows Stripe accepted (pending
// or succeeded) and a row still waiting for Stripe's answer both count, so
// nothing can be refunded twice while an answer is outstanding.
function refund_state(array $order): array
{
    $id = (int)$order['id'];
    $items = order_items_for($id);
    $rows = refunds_for($id);
    $qtyDone = [];
    $ship = 0;
    $tax = 0;
    $inflight = null;
    foreach ($rows as $r) {
        if (!in_array($r['status'], ['pending', 'succeeded'], true)) {
            continue;
        }
        if ($r['status'] === 'pending' && $r['stripe_refund_id'] === null) {
            $inflight = $r;
        }
        foreach ((array)json_decode((string)$r['items'], true) as $line) {
            $iid = (int)($line['order_item_id'] ?? 0);
            $qtyDone[$iid] = ($qtyDone[$iid] ?? 0) + (int)($line['qty'] ?? 0);
        }
        $ship += (int)$r['shipping_cents'];
        $tax += (int)$r['tax_cents'];
    }
    $lines = [];
    $itemsLeftCents = 0;
    foreach ($items as $it) {
        $left = max(0, (int)$it['quantity'] - ($qtyDone[(int)$it['id']] ?? 0));
        $lines[(int)$it['id']] = $it + ['qty_left' => $left, 'qty_done' => $qtyDone[(int)$it['id']] ?? 0];
        $itemsLeftCents += $left * (int)$it['unit_price_cents'];
    }
    $total = (int)$order['total_cents'];
    $refunded = (int)($order['refunded_cents'] ?? 0);
    return [
        'items'          => $lines,
        'items_left'     => $itemsLeftCents,
        'ship_left'      => max(0, (int)$order['shipping_cents'] - $ship),
        'tax_left'       => max(0, (int)$order['tax_cents'] - $tax),
        'refunded'       => $refunded,
        'remaining'      => max(0, $total - $refunded),
        'inflight'       => $inflight,
        'rows'           => $rows,
    ];
}

// The tax share for refunded items and shipping, capped at the tax left.
function refund_tax_share(array $order, int $itemsCents, int $shipCents, int $taxLeft): int
{
    $tax = (int)$order['tax_cents'];
    $base = (int)$order['subtotal_cents'] + (int)$order['shipping_cents'];
    if ($tax <= 0 || $base <= 0) {
        return 0;
    }
    return min($taxLeft, (int)round($tax * ($itemsCents + $shipCents) / $base));
}

// Reads the refund form into a plain array (kept in the session between
// the review and the confirm step).
function refund_input_from_post(array $post): array
{
    $qty = [];
    foreach ((array)($post['qty'] ?? []) as $k => $v) {
        $qty[(int)$k] = is_scalar($v) ? (string)$v : '';
    }
    return [
        'mode'       => in_array($post['mode'] ?? '', ['items', 'whole', 'custom'], true) ? $post['mode'] : 'items',
        'qty'        => $qty,
        'shipping'   => !empty($post['refund_shipping']),
        'amount'     => mb_substr(trim((string)($post['custom_amount'] ?? '')), 0, 20),
        'custom_for' => mb_substr(trim((string)($post['custom_for'] ?? '')), 0, 200),
        'reason'     => (string)($post['reason'] ?? ''),
        'note'       => mb_substr(trim((string)($post['note'] ?? '')), 0, 2000),
        'restock'    => !empty($post['restock']),
        'notify'     => !empty($post['notify']),
        'email_note' => mb_substr(trim(str_replace("\r\n", "\n", (string)($post['email_note'] ?? ''))), 0, 2000),
    ];
}

// Works out the refund from the database. Returns ['ok' => false, 'error']
// or ['ok' => true, 'amount', 'items' => [[order_item_id, qty, amount_cents,
// name, product_id]], 'shipping', 'tax', 'description', 'custom' => bool].
function refund_plan(array $order, array $state, array $in): array
{
    $fail = fn(string $m) => ['ok' => false, 'error' => $m];
    if (!isset(REFUND_REASONS[$in['reason']])) {
        return $fail('Choose a reason.');
    }
    $remaining = $state['remaining'];
    if ($remaining <= 0) {
        return $fail('Nothing is left to refund on this order.');
    }
    $plan = ['ok' => true, 'items' => [], 'shipping' => 0, 'tax' => 0, 'custom' => false];

    if ($in['mode'] === 'custom') {
        $raw = str_replace([',', '$', ' '], '', $in['amount']);
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $raw)) {
            return $fail('Enter the custom amount in dollars, like 5.50.');
        }
        [$d, $c] = array_pad(explode('.', $raw, 2), 2, '0');
        $cents = (int)$d * 100 + (int)str_pad(substr($c, 0, 2), 2, '0');
        if ($cents <= 0) {
            return $fail('The amount must be more than $0.00.');
        }
        if ($cents > $remaining) {
            return $fail('That is more than is left to refund on this order (' . money($remaining) . ').');
        }
        if (mb_strlen($in['custom_for']) < 3) {
            return $fail('Say what the custom refund is for (a few words; the customer sees it).');
        }
        return array_merge($plan, ['amount' => $cents, 'description' => $in['custom_for'], 'custom' => true]);
    }

    $everything = true;
    $itemsCents = 0;
    foreach ($state['items'] as $iid => $it) {
        if ($in['mode'] === 'whole') {
            $q = $it['qty_left'];
        } else {
            $v = trim($in['qty'][$iid] ?? '0');
            if ($v === '') {
                $v = '0';
            }
            if (!ctype_digit($v) || (int)$v > $it['qty_left']) {
                return $fail('Pick 0 to ' . $it['qty_left'] . ' for ' . $it['name'] . '.');
            }
            $q = (int)$v;
        }
        if ($q < $it['qty_left']) {
            $everything = false;
        }
        if ($q > 0) {
            $amt = $q * (int)$it['unit_price_cents'];
            $itemsCents += $amt;
            $plan['items'][] = ['order_item_id' => $iid, 'qty' => $q, 'amount_cents' => $amt, 'name' => $it['name'], 'product_id' => $it['product_id']];
        }
    }
    $ship = ($in['mode'] === 'whole' || $in['shipping']) ? $state['ship_left'] : 0;
    if ($ship < $state['ship_left']) {
        $everything = false;
    }

    if ($in['mode'] === 'whole') {
        // Everything left. After an earlier custom refund the parts can add up
        // to more than what is left; the amount is what is left.
        $amount = $remaining;
        $tax = max(0, min($state['tax_left'], $amount - $itemsCents - $ship));
    } else {
        if ($itemsCents + $ship <= 0) {
            return $fail('Choose at least one item or the shipping to refund.');
        }
        // The last refund takes whatever tax is left, so rounding never strands a cent.
        $tax = $everything ? $state['tax_left'] : refund_tax_share($order, $itemsCents, $ship, $state['tax_left']);
        $amount = $itemsCents + $ship + $tax;
        if ($amount > $remaining) {
            return $fail('That comes to ' . money($amount) . ', more than is left to refund (' . money($remaining) . '). Use a custom amount instead.');
        }
    }
    $parts = [];
    foreach ($plan['items'] as $l) {
        $parts[] = $l['qty'] . ' x ' . $l['name'];
    }
    if ($ship > 0) {
        $parts[] = 'shipping';
    }
    if ($tax > 0) {
        $parts[] = 'sales tax';
    }
    $plan['shipping'] = $ship;
    $plan['tax'] = $tax;
    $plan['amount'] = $amount;
    $plan['description'] = $in['mode'] === 'whole'
        ? 'Everything left on the order' . ($parts ? ' (' . implode(', ', $parts) . ')' : '')
        : implode(', ', $parts);
    return $plan;
}

function refund_error(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['refund_error'] = $message;
        return null;
    }
    $m = $_SESSION['refund_error'] ?? null;
    unset($_SESSION['refund_error']);
    return $m;
}

// Adds (or takes back) a refund on the order's totals in one statement.
// refund_status is set first so both databases read the old refunded_cents.
function refund_adjust_totals(int $orderId, int $delta): void
{
    db()->prepare("UPDATE orders SET
        refund_status = CASE WHEN refunded_cents + ? <= 0 THEN NULL WHEN refunded_cents + ? >= total_cents THEN 'full' ELSE 'partial' END,
        refunded_cents = CASE WHEN refunded_cents + ? < 0 THEN 0 ELSE refunded_cents + ? END
        WHERE id = ?")->execute([$delta, $delta, $delta, $delta, $orderId]);
}

function refund_stripe_params(array $order, array $row): array
{
    $params = [
        'payment_intent' => (string)$order['stripe_payment_intent'],
        'amount'         => (int)$row['amount_cents'],
        'metadata'       => ['store' => STORE_METADATA_KEY, 'order' => (string)$order['public_id'], 'refund_row' => (string)$row['id'], 'reason' => (string)$row['reason']],
    ];
    $stripeReason = REFUND_REASONS[$row['reason']][1] ?? null;
    if ($stripeReason !== null) {
        $params['reason'] = $stripeReason;
    }
    return $params;
}

// Sends the saved row to Stripe with its own idempotency key and records the
// answer. Returns ['result' => succeeded|pending|failed|unknown, 'message'].
function refund_send(array $order, array $row): array
{
    $pdo = db();
    $now = date('Y-m-d H:i:s');
    try {
        $refund = stripe_request('POST', 'refunds', refund_stripe_params($order, $row), (string)$row['idempotency_key']);
    } catch (Throwable $ex) {
        $http = $ex instanceof StripeApiException ? $ex->httpStatus : 0;
        if ($http === 0) {
            // No answer: Stripe may or may not have refunded. The row stays
            // open; a retry sends the same key, so it can't refund twice.
            $pdo->prepare('UPDATE order_refunds SET error = ?, updated_at = ? WHERE id = ?')
                ->execute(['No answer from Stripe. Try again or check Stripe.', $now, $row['id']]);
            return ['result' => 'unknown', 'message' => 'Stripe did not answer, so it is not known yet whether the refund went through. Use "Try again" below (it is safe: Stripe sees the same request and can\'t refund twice).'];
        }
        $perm = stripe_is_permission_error($ex);
        $msg = $perm ? 'The Stripe key lacks the Refunds: Write permission.' : ($ex instanceof StripeApiException ? $ex->stripeMessage : stripe_redact_keys($ex->getMessage()));
        $pdo->prepare("UPDATE order_refunds SET status = 'failed', error = ?, updated_at = ? WHERE id = ? AND stripe_refund_id IS NULL AND status = 'pending'")
            ->execute([mb_substr($msg, 0, 255), $now, $row['id']]);
        return ['result' => 'failed', 'message' => $perm ? REFUND_PERMISSION_HELP : 'Stripe did not make the refund: ' . $msg . ' Nothing was refunded.'];
    }

    $status = (string)($refund['status'] ?? '');
    $refundId = mb_substr((string)($refund['id'] ?? ''), 0, 64);
    if (in_array($status, ['succeeded', 'pending', 'requires_action'], true)) {
        $st = $pdo->prepare("UPDATE order_refunds SET stripe_refund_id = ?, status = ?, error = NULL, updated_at = ? WHERE id = ? AND stripe_refund_id IS NULL AND status = 'pending'");
        $st->execute([$refundId, $status === 'succeeded' ? 'succeeded' : 'pending', $now, $row['id']]);
        if ($st->rowCount() === 1) {
            refund_adjust_totals((int)$order['id'], (int)$row['amount_cents']);
        }
        return ['result' => $status === 'succeeded' ? 'succeeded' : 'pending', 'message' => ''];
    }
    $why = (string)($refund['failure_reason'] ?? '') ?: $status;
    $pdo->prepare("UPDATE order_refunds SET stripe_refund_id = ?, status = ?, error = ?, updated_at = ? WHERE id = ? AND stripe_refund_id IS NULL AND status = 'pending'")
        ->execute([$refundId ?: null, $status === 'canceled' ? 'canceled' : 'failed', mb_substr('Stripe: ' . $why, 0, 255), $now, $row['id']]);
    return ['result' => 'failed', 'message' => 'Stripe did not make the refund (' . $why . '). Nothing was refunded.'];
}

// The customer's refund email. Returns [html, text, logBody].
function refund_email_render(array $order, array $plan, string $note): array
{
    $ref = strtoupper((string)$order['public_id']);
    $name = order_first_name($order);
    $rows = [];
    if ($plan['custom']) {
        $rows[] = ['Refund for: ' . $plan['description'], $plan['amount']];
    } else {
        foreach ($plan['items'] as $l) {
            $rows[] = [$l['qty'] . ' x ' . $l['name'], $l['amount_cents']];
        }
        if ($plan['shipping'] > 0) {
            $rows[] = ['Shipping', $plan['shipping']];
        }
        if ($plan['tax'] > 0) {
            $rows[] = [order_tax_label($order), $plan['tax']];
        }
        $sum = array_sum(array_column($rows, 1));
        if ($sum !== $plan['amount']) {
            // Whole-order refund after an earlier custom refund.
            $rows = [['Everything left on your order', $plan['amount']]];
        }
    }
    $tableHtml = '';
    $tableText = '';
    foreach ($rows as [$label, $cents]) {
        $tableHtml .= '<tr><td style="padding:5px 0">' . e($label) . '</td><td style="padding:5px 0;text-align:right;white-space:nowrap">' . money((int)$cents) . '</td></tr>';
        $tableText .= $label . ': ' . money((int)$cents) . "\n";
    }
    $tableHtml .= '<tr><td style="padding:8px 0 0;border-top:1px solid #e6dccb"><strong>Refund total</strong></td><td style="padding:8px 0 0;border-top:1px solid #e6dccb;text-align:right"><strong>' . money($plan['amount']) . '</strong></td></tr>';
    $tableText .= 'Refund total: ' . money($plan['amount']) . "\n";
    $intro = 'We have refunded ' . money($plan['amount']) . ' to the card you used for order #' . $ref . '.';
    $timing = 'It usually shows up on your statement in 5 to 10 business days, depending on your bank.';
    $html = email_wrap('Your refund is on its way',
        '<p style="margin:0 0 14px">Hi ' . e($name) . ',</p>'
        . '<p style="margin:0 0 14px">' . e($intro) . '</p>'
        . '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:15px;margin:0 0 16px">' . $tableHtml . '</table>'
        . ($note !== '' ? order_message_paragraphs($note) : '')
        . '<p style="margin:0 0 14px">' . e($timing) . '</p>', 'personal');
    $body = "Hi $name,\n\n$intro\n\n$tableText\n" . ($note !== '' ? $note . "\n\n" : '') . $timing;
    return [$html, $body . email_signature_text('personal'), $body];
}

function refund_restock(array $plan): int
{
    $n = 0;
    $st = db()->prepare('UPDATE products SET stock = stock + ? WHERE id = ? AND shopify_variant_id IS NULL');
    foreach ($plan['items'] as $l) {
        if ($l['product_id'] !== null) {
            $st->execute([(int)$l['qty'], (int)$l['product_id']]);
            $n += $st->rowCount() ? (int)$l['qty'] : 0;
        }
    }
    return $n;
}

// Handles the refund forms. The caller has run csrf_check(). Never throws.
function refund_admin_post(array $order, string $action): void
{
    $id = (int)$order['id'];
    if (!refunds_ready()) {
        refund_error('Run schema_v14_order_admin.sql in phpMyAdmin first.');
        return;
    }
    if (!refund_allowed($order)) {
        refund_error('This order can\'t be refunded here (it is not paid through Stripe).');
        return;
    }
    try {
        switch ($action) {
            case 'review':
                $in = refund_input_from_post($_POST);
                $_SESSION['refund_form'][$id] = $in;
                unset($_SESSION['refund_review'][$id]);
                $state = refund_state($order);
                if ($state['inflight']) {
                    refund_error('A refund is still waiting for Stripe\'s answer. Sort that out first.');
                    return;
                }
                $plan = refund_plan($order, $state, $in);
                if (!$plan['ok']) {
                    refund_error($plan['error']);
                    return;
                }
                $_SESSION['refund_review'][$id] = ['token' => bin2hex(random_bytes(16)), 'input' => $in, 'amount' => $plan['amount']];
                return;
            case 'cancel':
                unset($_SESSION['refund_review'][$id]);
                return;
            case 'confirm':
                refund_admin_confirm($order);
                return;
            case 'retry':
                $state = refund_state($order);
                $row = $state['inflight'];
                if (!$row || !hash_equals((string)$row['id'], (string)($_POST['refund_row'] ?? ''))) {
                    refund_error('There is no open refund to retry.');
                    return;
                }
                $r = refund_send($order, $row);
                if ($r['result'] === 'succeeded' || $r['result'] === 'pending') {
                    flash('Refund of ' . money((int)$row['amount_cents']) . ' went through' . ($r['result'] === 'pending' ? ' (Stripe lists it as pending)' : '') . '. No email was sent; use Contact customer if you want to tell them.');
                } else {
                    refund_error($r['message']);
                }
                return;
            case 'abandon':
                $state = refund_state($order);
                $row = $state['inflight'];
                if ($row && hash_equals((string)$row['id'], (string)($_POST['refund_row'] ?? ''))) {
                    db()->prepare("UPDATE order_refunds SET status = 'canceled', error = ?, updated_at = ? WHERE id = ? AND stripe_refund_id IS NULL AND status = 'pending'")
                        ->execute(['Closed by the owner after checking Stripe (no refund there).', date('Y-m-d H:i:s'), $row['id']]);
                    flash('Closed. You can start a new refund.');
                }
                return;
        }
    } catch (Throwable $ex) {
        error_log('Refund ' . $action . ' failed: ' . stripe_redact_keys($ex->getMessage()));
        refund_error('Something went wrong (' . stripe_redact_keys($ex->getMessage()) . '). Check the history below and Stripe before trying again.');
    }
}

function refund_admin_confirm(array $order): void
{
    $id = (int)$order['id'];
    $review = $_SESSION['refund_review'][$id] ?? null;
    $token = (string)($_POST['refund_token'] ?? '');
    if (!$review || $token === '' || !hash_equals((string)$review['token'], $token)) {
        refund_error('That refund was already sent or is out of date. Nothing new was refunded. Check the history below.');
        return;
    }
    // Used once, before anything else happens.
    unset($_SESSION['refund_review'][$id]);
    session_write_close();
    session_start();

    $in = $review['input'];
    $state = refund_state($order);
    if ($state['inflight']) {
        refund_error('A refund is still waiting for Stripe\'s answer. Nothing new was refunded.');
        return;
    }
    $plan = refund_plan($order, $state, $in);
    if (!$plan['ok']) {
        refund_error($plan['error']);
        return;
    }
    if ($plan['amount'] !== (int)$review['amount']) {
        refund_error('The order changed since you reviewed this refund. Nothing was refunded. Review it again.');
        return;
    }
    $key = 'dy_refund_' . $order['public_id'] . '_' . $token;
    $items = array_map(fn($l) => ['order_item_id' => $l['order_item_id'], 'qty' => $l['qty'], 'amount_cents' => $l['amount_cents']], $plan['items']);
    $now = date('Y-m-d H:i:s');
    // Saved before Stripe is called. The unique key stops a replay, and the
    // NOT EXISTS stops a second refund while one is waiting for Stripe.
    $st = db()->prepare("INSERT INTO order_refunds
        (order_id, amount_cents, items, shipping_cents, tax_cents, reason, description, note, status, idempotency_key, created_at, updated_at)
        SELECT id, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ? FROM orders
        WHERE id = ? AND NOT EXISTS (SELECT 1 FROM order_refunds r WHERE r.order_id = ? AND r.status = 'pending' AND r.stripe_refund_id IS NULL)");
    try {
        $st->execute([$plan['amount'], json_encode($items), $plan['shipping'], $plan['tax'], $in['reason'], mb_substr($plan['description'], 0, 255),
            $in['note'] !== '' ? $in['note'] : null, $key, $now, $now, $id, $id]);
    } catch (PDOException $ex) {
        refund_error('That refund was already started. Nothing new was refunded. Check the history below.');
        return;
    }
    if ($st->rowCount() !== 1) {
        refund_error('Another refund is still waiting for Stripe. Nothing new was refunded.');
        return;
    }
    $rowId = (int)db()->lastInsertId();
    $rq = db()->prepare('SELECT * FROM order_refunds WHERE id = ?');
    $rq->execute([$rowId]);
    $row = $rq->fetch();

    $r = refund_send($order, $row);
    if ($r['result'] === 'unknown' || $r['result'] === 'failed') {
        refund_error($r['message']);
        return;
    }
    unset($_SESSION['refund_form'][$id]);
    $msg = 'Refunded ' . money($plan['amount']) . ' to the customer\'s card' . ($r['result'] === 'pending' ? ' (Stripe lists it as pending; it usually completes on its own)' : '') . '.';
    if ($in['restock'] && $plan['items']) {
        $n = refund_restock($plan);
        $msg .= $n ? ' ' . $n . ' skein' . ($n === 1 ? '' : 's') . ' put back in stock.' : ' No stock changed (Shopify items keep Shopify\'s stock).';
    }
    if ($in['notify']) {
        [$html, $text, $logBody] = refund_email_render($order, $plan, $in['email_note']);
        [$ok, $error] = order_email_customer($order, 'Your refund for ' . config('store_name') . ' order #' . strtoupper((string)$order['public_id']), $html, $text, $logBody, 'order-refund');
        $msg .= $ok ? ' The customer was emailed.' : ' The refund email did not send (' . $error . ').';
    }
    flash($msg);
}

// Webhook: refund.updated, refund.failed or charge.refund.updated for a
// refund made here. Ignores refunds without this store's metadata.
function refund_webhook_update(array $refund): void
{
    if (($refund['metadata']['store'] ?? '') !== STORE_METADATA_KEY || ($refund['object'] ?? 'refund') !== 'refund' || !refunds_ready()) {
        return;
    }
    $refundId = (string)($refund['id'] ?? '');
    $status = (string)($refund['status'] ?? '');
    if ($refundId === '') {
        return;
    }
    $pdo = db();
    $now = date('Y-m-d H:i:s');
    if ($status === 'succeeded') {
        $pdo->prepare("UPDATE order_refunds SET status = 'succeeded', error = NULL, updated_at = ? WHERE stripe_refund_id = ? AND status = 'pending'")->execute([$now, $refundId]);
        return;
    }
    if ($status === 'failed' || $status === 'canceled') {
        $st = $pdo->prepare('SELECT * FROM order_refunds WHERE stripe_refund_id = ?');
        $st->execute([$refundId]);
        $row = $st->fetch();
        if (!$row) {
            return;
        }
        $up = $pdo->prepare("UPDATE order_refunds SET status = ?, error = ?, updated_at = ? WHERE id = ? AND status IN ('pending', 'succeeded')");
        $up->execute([$status, mb_substr('Stripe: ' . ((string)($refund['failure_reason'] ?? '') ?: $status) . ' (money not returned)', 0, 255), $now, $row['id']]);
        if ($up->rowCount() === 1) {
            refund_adjust_totals((int)$row['order_id'], -(int)$row['amount_cents']);
        }
    }
}

// ---- Page ----

function refund_status_text(string $s): string
{
    return ['pending' => 'Pending', 'succeeded' => 'Refunded', 'failed' => 'Failed', 'canceled' => 'Canceled'][$s] ?? $s;
}

function refund_admin_section(array $order): void
{
    if (!refund_allowed($order)) {
        return;
    }
    $id = (int)$order['id'];
    echo '<section class="label-box refund-box" id="refund"><h2>Refund</h2>';
    if (!refunds_ready()) {
        echo '<p class="notice">Run <code>schema_v14_order_admin.sql</code> in phpMyAdmin to refund from here.</p></section>';
        return;
    }
    $state = refund_state($order);
    $error = refund_error();
    if ($error !== null) {
        echo '<p class="error" role="alert">' . e($error) . '</p>';
    }
    echo '<dl class="refund-facts">'
        . '<div><dt>Paid</dt><dd>' . money((int)$order['total_cents']) . '</dd></div>'
        . '<div><dt>Refunded</dt><dd>' . money($state['refunded']) . '</dd></div>'
        . '<div><dt>Left to refund</dt><dd>' . money($state['remaining']) . '</dd></div></dl>';
    $action = '/admin/order.php?id=' . $id . '#refund';

    if ($state['inflight']) {
        $row = $state['inflight'];
        echo '<div class="error"><p>A refund of ' . money((int)$row['amount_cents']) . ' started ' . e(date('M j, g:ia', strtotime((string)$row['created_at'])))
            . ' and Stripe has not answered' . ($row['error'] ? ' (' . e($row['error']) . ')' : '') . '.</p>'
            . '<p>Try again first: it sends the same request with the same key, so Stripe can\'t refund twice. If Stripe keeps not answering, look in Stripe &gt; Payments for this order; if there is no refund there, close this one.</p>'
            . '<form method="post" action="' . e($action) . '" class="actions">' . csrf_field()
            . '<input type="hidden" name="refund_row" value="' . (int)$row['id'] . '">'
            . '<button type="submit" name="refund_action" value="retry">Try again</button>'
            . '<button type="submit" name="refund_action" value="abandon" class="secondary">No refund in Stripe: close it</button></form></div>';
    } elseif ($state['remaining'] <= 0) {
        echo '<p class="notice">This order is fully refunded.</p>';
    } else {
        refund_admin_form($order, $state);
    }
    refund_admin_history($order, $state);
    echo '<p class="muted-note refund-small">Only refunds made on this page show here. A refund made in the Stripe Dashboard is not copied into these totals.</p>';
    echo '</section>';
}

function refund_admin_form(array $order, array $state): void
{
    $id = (int)$order['id'];
    $action = '/admin/order.php?id=' . $id . '#refund';
    $review = $_SESSION['refund_review'][$id] ?? null;
    $in = $_SESSION['refund_form'][$id] ?? ['mode' => 'items', 'qty' => [], 'shipping' => false, 'amount' => '', 'custom_for' => '', 'reason' => '', 'note' => '', 'restock' => false, 'notify' => true, 'email_note' => ''];

    if ($review) {
        $plan = refund_plan($order, $state, $review['input']);
        if ($plan['ok'] && $plan['amount'] === (int)$review['amount']) {
            $rin = $review['input'];
            echo '<div class="rate-confirm refund-confirm" id="refund-confirm" role="alertdialog" aria-labelledby="refund-confirm-q">'
                . '<p class="refund-q" id="refund-confirm-q"><strong>Refund ' . money($plan['amount']) . ' to the customer\'s card?</strong> This can\'t be undone.</p><ul class="refund-lines">';
            if ($plan['custom']) {
                echo '<li><span>Custom: ' . e($plan['description']) . '</span><span>' . money($plan['amount']) . '</span></li>';
            } else {
                foreach ($plan['items'] as $l) {
                    echo '<li><span>' . (int)$l['qty'] . ' x ' . e($l['name']) . '</span><span>' . money($l['amount_cents']) . '</span></li>';
                }
                if ($plan['shipping']) {
                    echo '<li><span>Shipping</span><span>' . money($plan['shipping']) . '</span></li>';
                }
                if ($plan['tax']) {
                    echo '<li><span>' . e(order_tax_label($order)) . '</span><span>' . money($plan['tax']) . '</span></li>';
                }
            }
            echo '</ul><p class="muted-note">Reason: ' . e(REFUND_REASONS[$rin['reason']][0]) . '. '
                . ($rin['notify'] ? 'The customer gets an email about it.' : 'No email to the customer.')
                . ($rin['restock'] && $plan['items'] ? ' Manually added items go back in stock.' : '') . '</p>'
                . '<form method="post" action="' . e($action) . '" class="actions" id="refund-confirm-form">' . csrf_field()
                . '<input type="hidden" name="refund_token" value="' . e($review['token']) . '">'
                . '<button type="submit" name="refund_action" value="confirm" class="danger">Yes, refund ' . money($plan['amount']) . '</button>'
                . '<button type="submit" name="refund_action" value="cancel" class="secondary">Cancel</button></form></div>'
                . '<script>(function () { var f = document.getElementById("refund-confirm-form"); f.addEventListener("submit", function (ev) {'
                . ' if (ev.submitter && ev.submitter.value === "confirm") { setTimeout(function () { f.querySelectorAll("button").forEach(function (b) { b.disabled = true; }); ev.submitter.textContent = "Refunding..."; }, 0); } }); })();</script>';
            return;
        }
        unset($_SESSION['refund_review'][$id]);
    }

    $tax = (int)$order['tax_cents'];
    $base = (int)$order['subtotal_cents'] + (int)$order['shipping_cents'];
    echo '<form method="post" action="' . e($action) . '" class="edit refund-form" id="refund-form"'
        . ' data-tax="' . $tax . '" data-base="' . $base . '" data-tax-left="' . $state['tax_left'] . '" data-ship-left="' . $state['ship_left'] . '" data-left="' . $state['remaining'] . '">' . csrf_field();
    echo '<fieldset class="refund-modes"><legend>What to refund</legend>';
    foreach (['items' => 'Items', 'whole' => 'Whole order', 'custom' => 'Custom amount'] as $k => $label) {
        echo '<label class="check"><input type="radio" name="mode" value="' . $k . '"' . ($in['mode'] === $k ? ' checked' : '') . '> ' . e($label) . '</label>';
    }
    echo '</fieldset>';

    // Items
    $hasManual = false;
    $hasShopify = false;
    $productIds = array_filter(array_map(fn($it) => (int)$it['product_id'], $state['items']));
    $synced = [];
    if ($productIds) {
        $marks = implode(',', array_fill(0, count($productIds), '?'));
        $st = db()->prepare("SELECT id, shopify_variant_id FROM products WHERE id IN ($marks)");
        $st->execute(array_values($productIds));
        foreach ($st->fetchAll() as $p) {
            $synced[(int)$p['id']] = $p['shopify_variant_id'] !== null && $p['shopify_variant_id'] !== '';
        }
    }
    echo '<div class="refund-panel" data-mode="items"><div class="table-wrap"><table class="refund-items"><thead><tr><th>Item</th><th>Price</th><th>Refund</th><th class="num">Amount</th></tr></thead><tbody>';
    foreach ($state['items'] as $iid => $it) {
        $pid = (int)$it['product_id'];
        if (isset($synced[$pid])) {
            $synced[$pid] ? $hasShopify = true : $hasManual = true;
        }
        $sel = (int)($in['qty'][$iid] ?? 0);
        echo '<tr><td>' . e($it['name']) . '<small class="item-brand">' . (int)$it['quantity'] . ' ordered'
            . ($it['qty_done'] ? ', ' . (int)$it['qty_done'] . ' already refunded' : '') . '</small></td>'
            . '<td class="nowrap">' . money((int)$it['unit_price_cents']) . '</td><td>';
        if ($it['qty_left'] > 0) {
            echo '<select name="qty[' . (int)$iid . ']" class="refund-qty" data-unit="' . (int)$it['unit_price_cents'] . '" data-max="' . (int)$it['qty_left'] . '" aria-label="Skeins of ' . e($it['name']) . ' to refund">';
            for ($q = 0; $q <= $it['qty_left']; $q++) {
                echo '<option value="' . $q . '"' . ($q === $sel ? ' selected' : '') . '>' . $q . '</option>';
            }
            echo '</select>';
        } else {
            echo '<span class="muted-note">Refunded</span>';
        }
        echo '</td><td class="num refund-line">' . money($sel * (int)$it['unit_price_cents']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    if ($state['ship_left'] > 0) {
        echo '<label class="check"><input type="checkbox" name="refund_shipping" value="1" id="refund-shipping"' . ($in['shipping'] ? ' checked' : '') . '> Refund shipping (' . money($state['ship_left']) . ')</label>';
    }
    echo '</div>';

    echo '<div class="refund-panel" data-mode="whole"><p>Refunds everything left on the order: ' . money($state['remaining']) . ' (the items, shipping and tax not refunded yet).</p></div>';
    echo '<div class="refund-panel" data-mode="custom"><div class="cols">'
        . '<label>Amount ($) <input name="custom_amount" id="refund-custom" inputmode="decimal" placeholder="0.00" value="' . e($in['amount']) . '"><small class="muted-note">Up to ' . money($state['remaining']) . '.</small></label>'
        . '<label>What it\'s for <input name="custom_for" maxlength="200" value="' . e($in['custom_for']) . '" placeholder="Partial refund for a damaged skein"><small class="muted-note">Required. The customer sees this in the email.</small></label>'
        . '</div></div>';
    $stockNote = 'Stock for Shopify items comes from Shopify and does not change here.';
    if ($hasManual) {
        echo '<div class="refund-stock"><label class="check"><input type="checkbox" name="restock" value="1" id="refund-restock"' . ($in['restock'] ? ' checked' : '') . '> Put refunded items back in stock</label>'
            . '<small class="muted-note">Only for items added by hand. ' . ($hasShopify ? $stockNote : '') . '</small></div>';
    } elseif ($hasShopify) {
        echo '<p class="muted-note refund-stock">' . $stockNote . '</p>';
    }

    echo '<div class="cols"><label>Reason <select name="reason" required><option value="">Choose...</option>';
    foreach (REFUND_REASONS as $k => [$label]) {
        echo '<option value="' . e($k) . '"' . ($in['reason'] === $k ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    echo '</select></label><label>Note (only you see this) <input name="note" maxlength="2000" value="' . e($in['note']) . '"></label></div>';
    echo '<label class="check"><input type="checkbox" name="notify" value="1" id="refund-notify"' . ($in['notify'] ? ' checked' : '') . '> Email the customer about this refund</label>';
    echo '<label class="refund-email-note">Personal note in the email (optional) <textarea name="email_note" rows="3" maxlength="2000" placeholder="Sorry again about the missing skein.">' . e($in['email_note']) . '</textarea></label>';

    echo '<div class="refund-total" aria-live="polite"><div class="refund-breakdown" id="refund-breakdown"></div><p><strong>Refund total: <span id="refund-total">$0.00</span></strong></p></div>';
    echo '<div class="actions"><button type="submit" name="refund_action" value="review">Review refund</button></div>';
    echo '</form>';
    ?>
<script>
(function () {
  var f = document.getElementById('refund-form');
  if (!f) { return; }
  var tax = +f.dataset.tax, base = +f.dataset.base, taxLeft = +f.dataset.taxLeft, shipLeft = +f.dataset.shipLeft, left = +f.dataset.left;
  var out = document.getElementById('refund-total'), bd = document.getElementById('refund-breakdown');
  function money(c) { return '$' + (c / 100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function mode() { var r = f.querySelector('input[name="mode"]:checked'); return r ? r.value : 'items'; }
  function row(label, c) { return '<div><span>' + label + '</span><span>' + money(c) + '</span></div>'; }
  function update() {
    var m = mode();
    f.querySelectorAll('.refund-panel').forEach(function (p) {
      var on = p.dataset.mode === m;
      p.hidden = !on;
      p.querySelectorAll('input, select').forEach(function (i) { i.disabled = !on; });
    });
    var stock = f.querySelector('.refund-stock');
    if (stock) { stock.hidden = m === 'custom'; }
    var note = f.querySelector('.refund-email-note');
    note.hidden = !document.getElementById('refund-notify').checked;
    var total = 0, html = '';
    if (m === 'items') {
      var items = 0, all = true;
      f.querySelectorAll('.refund-qty').forEach(function (s) {
        var q = +s.value, amt = q * +s.dataset.unit;
        items += amt;
        if (q < +s.dataset.max) { all = false; }
        s.closest('tr').querySelector('.refund-line').textContent = money(amt);
      });
      var sh = document.getElementById('refund-shipping');
      var ship = sh && sh.checked ? shipLeft : 0;
      if (ship < shipLeft) { all = false; }
      var t = 0;
      if (tax > 0 && base > 0 && items + ship > 0) { t = all ? taxLeft : Math.min(taxLeft, Math.round(tax * (items + ship) / base)); }
      total = items + ship + t;
      html = row('Items', items) + (ship ? row('Shipping', ship) : '') + (t ? row('Sales tax share', t) : '');
    } else if (m === 'whole') {
      total = left;
    } else {
      var v = parseFloat(String(document.getElementById('refund-custom').value).replace(/[$,\s]/g, ''));
      total = isFinite(v) && v > 0 ? Math.round(v * 100) : 0;
    }
    bd.innerHTML = html;
    out.textContent = money(total) + (total > left ? ' (more than the ' + money(left) + ' left)' : '');
  }
  f.addEventListener('change', update);
  f.addEventListener('input', update);
  update();
})();
</script>
<?php
}

function refund_admin_history(array $order, array $state): void
{
    if (!$state['rows']) {
        return;
    }
    echo '<h3>Refunds made here</h3><ul class="msg-history refund-history">';
    foreach ($state['rows'] as $r) {
        $sid = (string)$r['stripe_refund_id'];
        $short = strlen($sid) > 12 ? substr($sid, 0, 3) . '...' . substr($sid, -6) : $sid;
        $counted = in_array($r['status'], ['pending', 'succeeded'], true) && $sid !== '';
        $status = $r['status'] === 'succeeded' ? '<span class="msg-ok">Refunded</span>'
            : ($r['status'] === 'pending' ? '<span class="refund-pending">' . ($sid !== '' ? 'Pending at Stripe' : 'Waiting for Stripe') . '</span>'
            : '<span class="flag">' . e(refund_status_text($r['status'])) . '</span>');
        echo '<li class="msg-item' . ($counted ? '' : ' refund-not-counted') . '">'
            . '<div class="msg-meta"><strong>' . money((int)$r['amount_cents']) . ' ' . $status . '</strong>'
            . '<span>' . e(date('M j, Y g:ia', strtotime((string)$r['created_at']))) . '</span></div>'
            . '<div class="msg-body">' . e((string)$r['description']) . '</div>'
            . '<div class="refund-meta">Reason: ' . e(REFUND_REASONS[$r['reason']][0] ?? $r['reason'])
            . ($sid !== '' ? ' &middot; Stripe <a href="https://dashboard.stripe.com/refunds/' . e(rawurlencode($sid)) . '" target="_blank" rel="noopener" title="' . e($sid) . '"><code>' . e($short) . '</code></a>' : '')
            . '</div>'
            . ($r['error'] ? '<div class="refund-meta refund-err">' . e($r['error']) . '</div>' : '')
            . ($r['note'] ? '<div class="refund-meta">Note: ' . e($r['note']) . '</div>' : '')
            . '</li>';
    }
    echo '</ul>';
}
