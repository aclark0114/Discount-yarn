<?php
// Order creation and fulfillment shared by checkout, the Stripe webhook and
// the success page.

declare(strict_types=1);

require_once __DIR__ . '/stripe.php';
require_once __DIR__ . '/postmark.php';
require_once __DIR__ . '/shopify_sync.php';
require_once __DIR__ . '/reddit.php';
require_once __DIR__ . '/live_carts.php';
require_once __DIR__ . '/shippo.php';

// Tags every Checkout Session so the webhook can ignore the Leafwood
// account's other payments.
const STORE_METADATA_KEY = 'discount-yarn';

// True once schema_v14 (refund columns and order_refunds) has been run.
// Pages that count or list orders to ship use it to leave out refunded ones.
function order_refund_columns_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT o.refund_status, o.refunded_cents, r.items, r.status FROM orders o, order_refunds r WHERE 1 = 0');
            $ready = true;
        } catch (Throwable $ex) {
            $ready = false;
        }
    }
    return $ready;
}

// SQL to add to a WHERE on orders (alias $alias) that leaves out fully refunded
// orders, or '' before schema_v14.
function order_not_fully_refunded_sql(string $alias = ''): string
{
    $col = ($alias !== '' ? $alias . '.' : '') . 'refund_status';
    return order_refund_columns_ready() ? " AND ($col IS NULL OR $col <> 'full')" : '';
}

// Skeins refunded per order item (refunds made from admin that Stripe
// accepted or is still answering), as [order_item_id => qty].
function order_refunded_item_qty(array $orderIds): array
{
    if (!$orderIds || !order_refund_columns_ready()) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($orderIds), '?'));
    $st = db()->prepare("SELECT items FROM order_refunds WHERE order_id IN ($marks) AND status IN ('pending', 'succeeded')");
    $st->execute(array_values($orderIds));
    $qty = [];
    foreach ($st->fetchAll() as $r) {
        foreach ((array)json_decode((string)$r['items'], true) as $line) {
            $iid = (int)($line['order_item_id'] ?? 0);
            $qty[$iid] = ($qty[$iid] ?? 0) + max(0, (int)($line['qty'] ?? 0));
        }
    }
    return $qty;
}

function order_by_public_id(string $publicId): ?array
{
    $st = db()->prepare('SELECT * FROM orders WHERE public_id = ?');
    $st->execute([$publicId]);
    return $st->fetch() ?: null;
}

function order_by_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

// Saves a pending order for the cart and returns its row.
function create_pending_order(array $lines): array
{
    $pdo = db();
    $subtotal = cart_subtotal($lines);
    $publicId = bin2hex(random_bytes(8));
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO orders (public_id, status, subtotal_cents, shipping_cents, total_cents) VALUES (?, ?, ?, ?, ?)')
        ->execute([$publicId, 'pending', $subtotal, shipping_for($subtotal), $subtotal + shipping_for($subtotal)]);
    $orderId = (int)$pdo->lastInsertId();
    $ins = $pdo->prepare('INSERT INTO order_items (order_id, product_id, sku, name, unit_price_cents, quantity) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($lines as $l) {
        $p = $l['product'];
        $name = $p['name'] . ($p['colorway'] !== '' ? ' (' . $p['colorway'] . ')' : '');
        $ins->execute([$orderId, (int)$p['id'], $p['sku'], $name, $l['unit'], $l['qty']]);
    }
    $pdo->commit();
    // The Reddit ad click and pixel id from this visit, when tracking is on.
    reddit_attach_to_order($orderId);
    return order_by_id($orderId);
}

// Embedded Checkout (the payment form on our own checkout page) when a
// publishable key is configured, otherwise Stripe's hosted page.
function checkout_embedded(): bool
{
    $pk = stripe_key('publishable_key');
    return $pk !== '' && !str_contains($pk, 'CHANGE_ME');
}

function create_checkout_session(array $order, array $lines): array
{
    $taxRate = ct_tax_rate_id();
    $shipping = (int)$order['shipping_cents'];
    // Manual tax rates can't be put on shipping_options, and Connecticut
    // taxes shipping, so in that mode paid shipping goes in as a line item.
    $shippingLine = $taxRate !== '' && $shipping > 0;
    $returnUrl = url('success.php?order=' . $order['public_id'] . '&session_id={CHECKOUT_SESSION_ID}');
    $params = [
        'mode'                => 'payment',
        'client_reference_id' => $order['public_id'],
        'expires_at'          => time() + 3600,
        'metadata'            => ['store' => STORE_METADATA_KEY, 'order' => $order['public_id']],
        'payment_intent_data' => [
            'metadata'    => ['store' => STORE_METADATA_KEY, 'order' => $order['public_id']],
            'description' => config('store_name') . ' order #' . strtoupper($order['public_id']),
        ],
        'shipping_address_collection' => ['allowed_countries' => config('shipping.countries', ['US'])],
        'phone_number_collection'     => ['enabled' => 'false'],
        'line_items'          => [],
    ];
    $suffix = trim((string)config('stripe.statement_descriptor_suffix', ''));
    if ($suffix !== '') {
        $params['payment_intent_data']['statement_descriptor_suffix'] = substr($suffix, 0, 22);
    }
    foreach ($lines as $l) {
        $p = $l['product'];
        $params['line_items'][] = [
            'quantity'   => $l['qty'],
            'price_data' => [
                'currency'     => 'usd',
                'unit_amount'  => $l['unit'],
                'product_data' => [
                    'name'     => $p['name'] . ($p['colorway'] !== '' ? ' (' . $p['colorway'] . ')' : ''),
                    'metadata' => ['sku' => $p['sku']],
                ],
            ],
        ];
    }
    if ($shippingLine) {
        $params['line_items'][] = [
            'quantity'   => 1,
            'price_data' => [
                'currency'     => 'usd',
                'unit_amount'  => $shipping,
                'product_data' => [
                    'name'        => 'Shipping',
                    'description' => 'Standard shipping, 3 to 7 business days',
                    'metadata'    => ['sku' => 'SHIPPING'],
                ],
            ],
        ];
        // Tells fulfillment that amount_subtotal includes shipping.
        $params['metadata']['shipping_line'] = '1';
    }
    if ($taxRate !== '') {
        // Stripe applies the rate only when the shipping address is in
        // Connecticut (the rate's jurisdiction); everyone else pays no tax.
        foreach ($params['line_items'] as $i => $item) {
            $params['line_items'][$i]['dynamic_tax_rates'] = [$taxRate];
        }
    }
    if (!$shippingLine) {
        $params['shipping_options'] = [[
            'shipping_rate_data' => [
                'type'         => 'fixed_amount',
                'display_name' => $shipping === 0 ? 'Free shipping' : 'Standard shipping',
                'fixed_amount' => ['amount' => $shipping, 'currency' => 'usd'],
                'delivery_estimate' => [
                    'minimum' => ['unit' => 'business_day', 'value' => 3],
                    'maximum' => ['unit' => 'business_day', 'value' => 7],
                ],
            ],
        ]];
    }
    if (config('stripe.automatic_tax')) {
        $params['automatic_tax'] = ['enabled' => 'true'];
    }
    if (checkout_embedded()) {
        $params['ui_mode'] = 'embedded';
        $params['return_url'] = $returnUrl;
    } else {
        $params['success_url'] = $returnUrl;
        $params['cancel_url'] = url('cart.php');
    }

    $session = stripe_request('POST', 'checkout/sessions', $params);
    db()->prepare('UPDATE orders SET stripe_session_id = ? WHERE id = ?')->execute([$session['id'], $order['id']]);
    return $session;
}

// Marks the order paid from a completed Checkout Session, takes the stock
// and sends the emails. Safe to call more than once for the same session.
function fulfill_from_session(array $session): ?array
{
    if (($session['metadata']['store'] ?? '') !== STORE_METADATA_KEY) {
        return null;
    }
    if (($session['payment_status'] ?? '') !== 'paid') {
        return null;
    }
    $pdo = db();
    $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    // Checked before the transaction: the separate address fields (schema_v13).
    $structured = shippo_columns_ready();

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT * FROM orders WHERE stripe_session_id = ?' . $lock);
        $st->execute([$session['id']]);
        $order = $st->fetch();
        if (!$order || !in_array($order['status'], ['pending', 'expired'], true)) {
            $pdo->commit();
            return null;
        }

        $customer = $session['customer_details'] ?? [];
        // Newer API versions move shipping under collected_information.
        $ship = $session['collected_information']['shipping_details'] ?? $session['shipping_details'] ?? null;
        $address = '';
        if (is_array($ship)) {
            $a = $ship['address'] ?? [];
            $address = implode("\n", array_filter([
                $ship['name'] ?? '',
                $a['line1'] ?? '',
                $a['line2'] ?? '',
                trim(($a['city'] ?? '') . ', ' . ($a['state'] ?? '') . ' ' . ($a['postal_code'] ?? ''), ', '),
                $a['country'] ?? '',
            ]));
        }
        $totals = $session['total_details'] ?? [];
        $subtotal = (int)($session['amount_subtotal'] ?? $order['subtotal_cents']);
        $shipping = (int)($totals['amount_shipping'] ?? $order['shipping_cents']);
        if (($session['metadata']['shipping_line'] ?? '') === '1') {
            // Shipping was a line item: it is inside amount_subtotal, and
            // amount_shipping is 0. The order row has the amount charged.
            $shipping = (int)$order['shipping_cents'];
            $subtotal = max(0, $subtotal - $shipping);
        }

        $oversold = 0;
        $take = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');
        $check = $pdo->prepare('SELECT stock FROM products WHERE id = ?');
        foreach (order_items_for((int)$order['id']) as $it) {
            if ($it['product_id'] === null) {
                continue;
            }
            $take->execute([(int)$it['quantity'], (int)$it['product_id']]);
            $check->execute([(int)$it['product_id']]);
            if ((int)$check->fetchColumn() < 0) {
                $oversold = 1;
            }
        }

        $pdo->prepare(
            'UPDATE orders SET status = ?, email = ?, name = ?, shipping_address = ?, stripe_payment_intent = ?,
             subtotal_cents = ?, shipping_cents = ?, tax_cents = ?, total_cents = ?, oversold = ?, paid_at = ?
             WHERE id = ?'
        )->execute([
            'paid',
            (string)($customer['email'] ?? ''),
            (string)($ship['name'] ?? $customer['name'] ?? ''),
            $address,
            is_string($session['payment_intent'] ?? null) ? $session['payment_intent'] : null,
            $subtotal,
            $shipping,
            (int)($totals['amount_tax'] ?? 0),
            (int)($session['amount_total'] ?? $order['total_cents']),
            $oversold,
            date('Y-m-d H:i:s'),
            (int)$order['id'],
        ]);
        if ($structured && is_array($ship)) {
            shippo_save_order_address((int)$order['id'], shippo_address_from_stripe($ship, $customer));
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    $order = order_by_id((int)$order['id']);
    live_cart_mark_ordered((int)$order['id']);
    try {
        send_order_confirmation($order);
    } catch (Throwable $ex) {
        error_log('Order email failed: ' . $ex->getMessage());
    }
    // Take the skeins out of Shopify. A failure is recorded on the order and
    // retried by the sync cron; until then the skeins are held back here.
    try {
        shopify_push_order_inventory((int)$order['id']);
    } catch (Throwable $ex) {
        error_log('Shopify stock push failed: ' . $ex->getMessage());
    }
    // Only reached the first time the order is paid. Never throws.
    reddit_report_purchase($order);
    return order_by_id((int)$order['id']);
}

// Marks a paid order shipped: the one path used by both "Mark as shipped"
// and a bought Shippo label. Saves the tracking number (and the notes when
// given), records the Shopify stock as handled by hand when the store can't
// push it, and emails the customer when $notify is set. Returns the message
// for the admin, or '' when the order was not paid.
function order_mark_shipped(int $id, string $tracking, ?string $notes, bool $notify, ?string $trackingUrl = null): string
{
    $sql = "UPDATE orders SET status = 'shipped', shipped_at = ?, tracking_number = ?" . ($notes !== null ? ', admin_notes = ?' : '') . " WHERE id = ? AND status = 'paid'";
    $args = [date('Y-m-d H:i:s'), $tracking];
    if ($notes !== null) {
        $args[] = $notes;
    }
    $args[] = $id;
    $st = db()->prepare($sql);
    $st->execute($args);
    if ($st->rowCount() !== 1) {
        return '';
    }
    if (!shopify_can_push_stock()) {
        shopify_mark_handled_by_hand($id);
    }
    $sent = '';
    if ($notify) {
        $sent = send_shipping_notice(order_by_id($id), $trackingUrl)
            ? ' Shipping email sent.'
            : ' The shipping email did not send. Check the Postmark settings and error_log.';
    }
    return 'Marked as shipped.' . $sent;
}

function expire_from_session(array $session): void
{
    if (($session['metadata']['store'] ?? '') !== STORE_METADATA_KEY) {
        return;
    }
    db()->prepare("UPDATE orders SET status = 'expired' WHERE stripe_session_id = ? AND status = 'pending'")
        ->execute([$session['id']]);
}
