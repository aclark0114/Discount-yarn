<?php
// Printable pick list and packing slips for orders that are paid but not yet
// shipped. Read-only: nothing here changes an order. ?ids=1,2,3 prints a subset.
require __DIR__ . '/_auth.php';
require __DIR__ . '/../includes/orders.php';

$ids = [];
if (isset($_GET['ids'])) {
    foreach (explode(',', (string)$_GET['ids']) as $part) {
        if ((int)$part > 0) {
            $ids[(int)$part] = (int)$part;
        }
    }
    $ids = array_slice(array_values($ids), 0, 200);
}

if ($ids) {
    // A chosen subset may include already shipped orders (reprinting a slip).
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $st = db()->prepare("SELECT * FROM orders WHERE id IN ($marks) AND status IN ('paid', 'shipped') ORDER BY COALESCE(paid_at, created_at) ASC, id ASC");
    $st->execute($ids);
} else {
    $st = db()->prepare("SELECT * FROM orders WHERE status = 'paid' ORDER BY COALESCE(paid_at, created_at) ASC, id ASC LIMIT 200");
    $st->execute();
}
$orders = $st->fetchAll();

// All items for these orders in one query, all products in a second.
$itemsByOrder = [];
$productsById = [];
if ($orders) {
    $orderIds = array_map(fn($o) => (int)$o['id'], $orders);
    $marks = implode(',', array_fill(0, count($orderIds), '?'));
    $st = db()->prepare("SELECT * FROM order_items WHERE order_id IN ($marks) ORDER BY id");
    $st->execute($orderIds);
    $allItems = $st->fetchAll();
    foreach ($allItems as $it) {
        $itemsByOrder[(int)$it['order_id']][] = $it;
    }
    $pids = array_values(array_unique(array_filter(array_map(fn($it) => (int)($it['product_id'] ?? 0), $allItems))));
    if ($pids) {
        $marks = implode(',', array_fill(0, count($pids), '?'));
        $st = db()->prepare("SELECT * FROM products WHERE id IN ($marks)");
        $st->execute($pids);
        foreach ($st->fetchAll() as $row) {
            $productsById[(int)$row['id']] = $row;
        }
    }
}

function picklist_ref(array $o): string
{
    return '#' . strtoupper(substr((string)$o['public_id'], 0, 8));
}

function picklist_thumb(?array $p, string $alt): string
{
    $src = $p ? product_image($p, 120) : '/assets/yarn-placeholder.svg';
    return '<img class="pl-thumb" src="' . e($src) . '" alt="' . e($alt) . '" width="48" height="48" loading="eager">';
}

// Combined pick list: one row per product (or per sku+name when the product is gone).
$pick = [];
$totalSkeins = 0;
foreach ($orders as $o) {
    foreach ($itemsByOrder[(int)$o['id']] ?? [] as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        $p = $pid && isset($productsById[$pid]) ? $productsById[$pid] : null;
        $key = $p ? 'p' . $pid : 's' . $it['sku'] . '|' . $it['name'];
        if (!isset($pick[$key])) {
            $pick[$key] = [
                'product' => $p,
                'brand'   => $p ? (string)$p['brand'] : '',
                'name'    => $p ? (string)$p['name'] : (string)$it['name'],
                'color'   => $p ? (string)$p['colorway'] : '',
                'sku'     => (string)$it['sku'],
                'qty'     => 0,
                'orders'  => [],
            ];
        }
        $q = (int)$it['quantity'];
        $pick[$key]['qty'] += $q;
        $pick[$key]['orders'][] = [picklist_ref($o), $q, (bool)$o['oversold']];
        $totalSkeins += $q;
    }
}
uasort($pick, fn($a, $b) => strcasecmp($a['brand'], $b['brand']) ?: strcasecmp($a['name'], $b['name']) ?: strcasecmp($a['color'], $b['color']));

$summary = '';
if ($orders) {
    $first = strtotime($orders[0]['paid_at'] ?? $orders[0]['created_at']);
    $last = strtotime($orders[count($orders) - 1]['paid_at'] ?? $orders[count($orders) - 1]['created_at']);
    $range = date('M j', $first) . (date('Y-m-d', $first) === date('Y-m-d', $last) ? '' : ' to ' . date('M j', $last));
    $n = count($orders);
    $summary = $n . ($n === 1 ? ' order' : ' orders') . ($ids ? ' selected' : ' to ship') . ', paid ' . $range;
}

admin_header('Pick list');
?>
<div class="pl" id="pl">
<div class="head no-print">
  <h1>Pick list</h1>
  <p><a href="/admin/orders.php">Back to Orders</a><?= $ids ? ' &middot; <a href="/admin/picklist.php">All orders to ship</a>' : '' ?></p>
</div>

<?php if (!$orders): ?>
  <p class="empty no-print"><?= $ids ? 'None of those orders are paid. Nothing to print.' : 'Nothing to ship. All paid orders are marked shipped.' ?></p>
<?php else: ?>
<div class="pl-controls no-print">
  <button type="button" id="pl-print">Print</button>
  <label class="check"><input type="checkbox" id="pl-prices"> Show prices</label>
  <label class="check"><input type="checkbox" id="pl-sep" checked> Packing slips on separate pages</label>
</div>

<section class="pl-section pl-list">
  <h2 class="pl-title">Pick list</h2>
  <p class="pl-sub"><?= e($summary) ?></p>
  <p class="pl-totals"><strong><?= count($pick) ?></strong> different <?= count($pick) === 1 ? 'item' : 'items' ?>, <strong><?= (int)$totalSkeins ?></strong> <?= $totalSkeins === 1 ? 'skein' : 'skeins' ?> in total</p>
  <table class="pl-table">
    <thead><tr><th class="pl-tick"><span class="sr-only">Pulled</span></th><th>Photo</th><th>Item</th><th class="pl-num">Qty</th><th>Orders</th></tr></thead>
    <tbody>
    <?php foreach ($pick as $row): ?>
      <tr>
        <td class="pl-tick"><input type="checkbox" class="pl-box" aria-label="Pulled <?= e($row['name']) ?>"></td>
        <td class="pl-photo"><?= picklist_thumb($row['product'], $row['name']) ?></td>
        <td>
          <strong><?= e($row['name']) ?></strong><?= $row['color'] !== '' ? ' <span class="pl-color">' . e($row['color']) . '</span>' : '' ?>
          <small><?= e(implode(' · ', array_filter([$row['brand'], 'SKU ' . $row['sku']]))) ?></small>
        </td>
        <td class="pl-num pl-qty"><?= (int)$row['qty'] ?></td>
        <td class="pl-orders"><?= implode(', ', array_map(fn($r) => e($r[0]) . ' x' . (int)$r[1] . ($r[2] ? '*' : ''), $row['orders'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if (array_filter($orders, fn($o) => $o['oversold'])): ?>
    <p class="pl-note">* oversold order: check the shelf before pulling.</p>
  <?php endif; ?>
</section>

<section class="pl-section pl-slips">
  <h2 class="pl-title no-print">Packing slips</h2>
  <?php foreach ($orders as $o):
    $items = $itemsByOrder[(int)$o['id']] ?? [];
    $count = array_sum(array_map(fn($it) => (int)$it['quantity'], $items));
  ?>
  <article class="pl-slip">
    <header class="pl-slip-head">
      <div>
        <h3 class="pl-slip-ref">Order <?= e(picklist_ref($o)) ?></h3>
        <p>Paid <?= $o['paid_at'] ? e(date('M j, Y g:ia', strtotime($o['paid_at']))) : 'date unknown' ?><?= $o['status'] === 'shipped' ? ' (already shipped)' : '' ?></p>
      </div>
      <p class="pl-slip-count"><strong><?= (int)$count ?></strong> <?= $count === 1 ? 'skein' : 'skeins' ?></p>
    </header>
    <?php if ($o['oversold']): ?>
      <p class="pl-flag">Check stock: this order was oversold</p>
    <?php endif; ?>
    <div class="pl-ship">
      <h4>Ship to</h4>
      <p><strong><?= e($o['name'] ?: 'Name not given') ?></strong><br><?= nl2br(e($o['shipping_address'] ?: 'Address not provided')) ?></p>
    </div>
    <table class="pl-table">
      <thead><tr><th class="pl-tick"><span class="sr-only">Packed</span></th><th>Photo</th><th>Item</th><th class="pl-num">Qty</th><th class="pl-price pl-num">Each</th><th class="pl-price pl-num">Total</th></tr></thead>
      <tbody>
      <?php foreach ($items as $it):
        $pid = (int)($it['product_id'] ?? 0);
        $p = $pid && isset($productsById[$pid]) ? $productsById[$pid] : null;
        $label = $p ? $p['name'] . ($p['colorway'] !== '' ? ' (' . $p['colorway'] . ')' : '') : $it['name'];
      ?>
        <tr>
          <td class="pl-tick"><input type="checkbox" class="pl-box" aria-label="Packed <?= e($it['name']) ?>"></td>
          <td class="pl-photo"><?= picklist_thumb($p, $it['name']) ?></td>
          <td><strong><?= e($label) ?></strong><small><?= e(implode(' · ', array_filter([$p['brand'] ?? '', 'SKU ' . $it['sku']]))) ?></small></td>
          <td class="pl-num pl-qty"><?= (int)$it['quantity'] ?></td>
          <td class="pl-price pl-num"><?= money((int)$it['unit_price_cents']) ?></td>
          <td class="pl-price pl-num"><?= money((int)$it['unit_price_cents'] * (int)$it['quantity']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot class="pl-price">
        <tr><td colspan="5">Subtotal</td><td class="pl-num"><?= money((int)$o['subtotal_cents']) ?></td></tr>
        <tr><td colspan="5">Shipping</td><td class="pl-num"><?= money((int)$o['shipping_cents']) ?></td></tr>
        <?php if ((int)$o['tax_cents']): ?><tr><td colspan="5"><?= e(order_tax_label($o)) ?></td><td class="pl-num"><?= money((int)$o['tax_cents']) ?></td></tr><?php endif; ?>
        <tr><th colspan="5">Total</th><th class="pl-num"><?= money((int)$o['total_cents']) ?></th></tr>
      </tfoot>
    </table>
    <?php if (trim((string)$o['admin_notes']) !== ''): ?>
      <div class="pl-notes"><h4>Notes</h4><p><?= nl2br(e($o['admin_notes'])) ?></p></div>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</section>
<p class="pl-printed">Printed <?= e(date('M j, Y g:ia')) ?></p>
<style>@media print { :root { --pl-printed: "Printed <?= e(date('M j, Y g:ia')) ?>"; } }</style>
<script>
(function () {
  var root = document.getElementById('pl');
  var prices = document.getElementById('pl-prices');
  var sep = document.getElementById('pl-sep');
  function store(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  function load(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function apply() {
    root.classList.toggle('show-prices', prices.checked);
    root.classList.toggle('slips-sep', sep.checked);
  }
  prices.checked = load('pl_prices') === '1';
  var s = load('pl_sep');
  if (s !== null) { sep.checked = s === '1'; }
  prices.addEventListener('change', function () { store('pl_prices', prices.checked ? '1' : '0'); apply(); });
  sep.addEventListener('change', function () { store('pl_sep', sep.checked ? '1' : '0'); apply(); });
  document.getElementById('pl-print').addEventListener('click', function () { window.print(); });
  apply();
})();
</script>
<?php endif; ?>
</div>
<?php admin_footer();
