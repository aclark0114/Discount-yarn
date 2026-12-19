<?php
require __DIR__ . '/_auth.php';
require __DIR__ . '/../includes/orders.php';
require __DIR__ . '/../includes/shippo_admin.php';
require __DIR__ . '/../includes/refunds.php';

$id = (int)($_GET['id'] ?? 0);
$order = order_by_id($id);
if (!$order) {
    flash('Order not found.');
    redirect('/admin/orders.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['push_stock'])) {
        flash(shopify_push_order_inventory($id)
            ? 'Stock subtracted in Shopify.'
            : 'Shopify stock not updated: ' . ((string)(order_by_id($id)['inventory_push_error'] ?? '') ?: 'nothing to push.'));
        redirect('/admin/order.php?id=' . $id);
    }
    if (isset($_POST['label_action'])) {
        shippo_admin_post($order, (string)$_POST['label_action']);
        redirect('/admin/order.php?id=' . $id . '#label');
    }
    if (isset($_POST['contact_action'])) {
        contact_admin_post($order, (string)$_POST['contact_action']);
        redirect('/admin/order.php?id=' . $id . '#contact');
    }
    if (isset($_POST['refund_action'])) {
        refund_admin_post($order, (string)$_POST['refund_action']);
        redirect('/admin/order.php?id=' . $id . '#refund');
    }
    $notes = trim((string)($_POST['admin_notes'] ?? ''));
    $tracking = trim((string)($_POST['tracking_number'] ?? ''));
    if (isset($_POST['ship']) && $order['status'] === 'paid') {
        flash(order_mark_shipped($id, $tracking, $notes, !empty($_POST['notify'])) ?: 'Saved.');
    } else {
        db()->prepare('UPDATE orders SET tracking_number = ?, admin_notes = ? WHERE id = ?')->execute([$tracking, $notes, $id]);
        flash('Saved.');
    }
    redirect('/admin/order.php?id=' . $id);
}

$items = order_items_for($id);

// Product rows for the photos (one query). A missing product gets the placeholder.
$productIds = array_values(array_unique(array_filter(array_map(
    fn($it) => (int)($it['product_id'] ?? 0),
    $items
))));
$productsById = [];
if ($productIds) {
    $marks = implode(',', array_fill(0, count($productIds), '?'));
    $st = db()->prepare("SELECT * FROM products WHERE id IN ($marks)");
    $st->execute($productIds);
    foreach ($st->fetchAll() as $row) {
        $productsById[(int)$row['id']] = $row;
    }
}
admin_header('Order #' . strtoupper($order['public_id']));
?>
<div class="head">
  <h1>Order #<?= e(strtoupper($order['public_id'])) ?></h1>
  <p><?= e(ucfirst($order['status'])) ?><?= $order['paid_at'] ? ', paid ' . e(date('M j, Y g:ia', strtotime($order['paid_at']))) : '' ?><?php if (!empty($order['refund_status'])): ?> <span class="badge refund-badge"><?= $order['refund_status'] === 'full' ? 'Refunded' : 'Partly refunded' ?></span><?php endif; ?></p>
</div>
<?php if (in_array($order['status'], ['paid', 'shipped'], true)): ?>
  <?php if (!shopify_can_push_stock() && !$order['inventory_pushed_at']): ?>
    <p class="notice">Lower these skeins in Shopify by hand when you ship (the Shopify connection can't change stock without the write_inventory scope). Until you mark the order shipped, they are held back on this site.</p>
  <?php elseif (!shopify_can_push_stock()): ?>
    <p class="notice">Marked shipped <?= e(date('M j, g:ia', strtotime($order['inventory_pushed_at']))) ?>. Shopify stock is updated by hand in this mode.</p>
  <?php elseif ($order['inventory_pushed_at']): ?>
    <p class="notice">Stock subtracted in Shopify <?= e(date('M j, g:ia', strtotime($order['inventory_pushed_at']))) ?>.</p>
  <?php else: ?>
    <form method="post" action="/admin/order.php?id=<?= $id ?>" class="error">
      <?= csrf_field() ?>
      Not yet subtracted in Shopify<?= $order['inventory_push_error'] ? ': ' . e($order['inventory_push_error']) : '' ?>.
      These skeins are held back on this site until it works. The sync cron retries every 15 minutes.
      <button type="submit" name="push_stock" value="1">Retry now</button>
    </form>
  <?php endif; ?>
<?php endif; ?>
<?php if ($order['oversold']): ?>
  <p class="error">At least one item sold more than was in stock. Check the shelf before packing. If one is short, email the customer and refund it below.</p>
<?php endif; ?>

<div class="order-cols">
  <section>
    <h2>Items</h2>
    <div class="table-wrap">
    <table>
      <thead><tr><th>Photo</th><th>Item</th><th>Qty</th><th>Total</th></tr></thead>
      <tbody>
      <?php foreach ($items as $it):
        $p = $productsById[(int)($it['product_id'] ?? 0)] ?? null;
      ?>
        <tr>
          <td class="item-thumb-cell"><?php if ($p): ?><a href="<?= e(product_image($p, 1200)) ?>" target="_blank" rel="noopener"><img class="item-thumb" src="<?= e(product_image($p, 160)) ?>" alt="<?= e($it['name']) ?>" width="72" height="72" loading="lazy"></a><?php else: ?><img class="item-thumb" src="/assets/yarn-placeholder.svg" alt="<?= e($it['name']) ?>" width="72" height="72" loading="lazy"><?php endif; ?></td>
          <td><?= e($it['name']) ?><small class="item-brand"><?= e(implode(' · ', array_filter([$p['brand'] ?? '', 'SKU ' . $it['sku'], money((int)$it['unit_price_cents']) . ' each']))) ?></small></td>
          <td class="item-qty"><?= (int)$it['quantity'] ?></td>
          <td><?= money((int)$it['unit_price_cents'] * (int)$it['quantity']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr><td colspan="3">Subtotal</td><td><?= money((int)$order['subtotal_cents']) ?></td></tr>
        <tr><td colspan="3">Shipping</td><td><?= money((int)$order['shipping_cents']) ?></td></tr>
        <?php if ((int)$order['tax_cents']): ?><tr><td colspan="3"><?= e(order_tax_label($order)) ?></td><td><?= money((int)$order['tax_cents']) ?></td></tr><?php endif; ?>
        <tr><th colspan="3">Total</th><th><?= money((int)$order['total_cents']) ?></th></tr>
        <?php if ((int)($order['refunded_cents'] ?? 0) > 0): ?><tr><td colspan="3"><a href="#refund">Refunded</a></td><td>&minus;<?= money((int)$order['refunded_cents']) ?></td></tr><?php endif; ?>
      </tfoot>
    </table>
    </div>
  </section>
  <section>
    <h2>Ship to</h2>
    <p class="address"><?= nl2br(e($order['shipping_address'] ?: 'Not provided yet')) ?></p>
    <?php if (in_array($order['status'], ['paid', 'shipped'], true)): ?>
      <p><a href="/admin/picklist.php?ids=<?= $id ?>">Print packing slip</a></p>
    <?php endif; ?>
    <p><?= e($order['email']) ?></p>
    <?php if ($order['stripe_payment_intent']): ?>
      <p><a href="https://dashboard.stripe.com/payments/<?= e(rawurlencode($order['stripe_payment_intent'])) ?>" target="_blank" rel="noopener">Open payment in Stripe</a></p>
    <?php endif; ?>
  </section>
</div>

<?php shippo_admin_section($order); ?>
<?php contact_admin_section($order); ?>
<?php refund_admin_section($order); ?>

<form class="edit" method="post" action="/admin/order.php?id=<?= $id ?>">
  <?= csrf_field() ?>
  <label>Tracking number <input name="tracking_number" value="<?= e($order['tracking_number']) ?>"></label>
  <label>Notes (only you see these) <textarea name="admin_notes" rows="3"><?= e($order['admin_notes']) ?></textarea></label>
  <div class="actions">
    <button type="submit">Save</button>
    <?php if ($order['status'] === 'paid'): ?>
      <label class="check"><input type="checkbox" name="notify" value="1" checked> Email the customer</label>
      <button type="submit" name="ship" value="1">Mark as shipped</button>
    <?php endif; ?>
  </div>
</form>
<?php admin_footer();
