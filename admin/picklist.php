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
    $st = db()->prepare("SELECT * FROM orders WHERE id IN ($marks) AND status IN ('paid', 'shipped')" . order_not_fully_refunded_sql() . " ORDER BY COALESCE(paid_at, created_at) ASC, id ASC");
    $st->execute($ids);
} else {
    $st = db()->prepare("SELECT * FROM orders WHERE status = 'paid'" . order_not_fully_refunded_sql() . " ORDER BY COALESCE(paid_at, created_at) ASC, id ASC LIMIT 200");
    $st->execute();
}
$orders = $st->fetchAll();

// All items for these orders in one query, all products in a second.
$itemsByOrder = [];
$productsById = [];
$removedByOrder = [];
if ($orders) {
    $orderIds = array_map(fn($o) => (int)$o['id'], $orders);
    $marks = implode(',', array_fill(0, count($orderIds), '?'));
    $st = db()->prepare("SELECT * FROM order_items WHERE order_id IN ($marks) ORDER BY id");
    $st->execute($orderIds);
    $allItems = $st->fetchAll();
    // Skeins refunded from the order page are not packed: take them off
    // each line, drop lines that reach 0 and orders with nothing left.
    $refundedQty = order_refunded_item_qty($orderIds);
    foreach ($allItems as $i => $it) {
        $done = min((int)$it['quantity'], $refundedQty[(int)$it['id']] ?? 0);
        if ($done > 0) {
            $removedByOrder[(int)$it['order_id']] = ($removedByOrder[(int)$it['order_id']] ?? 0) + $done;
            $it['quantity'] = (int)$it['quantity'] - $done;
            $allItems[$i] = $it;
        }
        if ((int)$it['quantity'] > 0) {
            $itemsByOrder[(int)$it['order_id']][] = $it;
        }
    }
    $orders = array_values(array_filter($orders, fn($o) => !isset($removedByOrder[(int)$o['id']]) || !empty($itemsByOrder[(int)$o['id']])));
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

// Label status on each slip once Shippo is set up (schema_v13 run, token set).
$labels = shippo_enabled() && shippo_columns_ready();

function picklist_ref(array $o): string
{
    return '#' . strtoupper(substr((string)$o['public_id'], 0, 8));
}

// Groups a line into one combined pick row: the same product across orders, or
// the same sku+name when the product no longer exists. Used for both lists.
function picklist_group_key(?array $p, array $it): string
{
    return $p ? 'p' . (int)$p['id'] : 's' . $it['sku'] . '|' . $it['name'];
}

function picklist_thumb(?array $p, string $alt): string
{
    $src = $p ? product_image($p, 120) : '/assets/yarn-placeholder.svg';
    return '<img class="pl-thumb" src="' . e($src) . '" alt="' . e($alt) . '" width="48" height="48" loading="eager">';
}

// Combined pick list: one row per product (or per sku+name when the product is gone).
$pick = [];
$totalSkeins = 0;
$slipLines = 0;
foreach ($orders as $o) {
    foreach ($itemsByOrder[(int)$o['id']] ?? [] as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        $p = $pid && isset($productsById[$pid]) ? $productsById[$pid] : null;
        $key = picklist_group_key($p, $it);
        if (!isset($pick[$key])) {
            $pick[$key] = [
                'product' => $p,
                'brand'   => $p ? (string)$p['brand'] : '',
                'name'    => $p ? (string)$p['name'] : (string)$it['name'],
                'color'   => $p ? (string)$p['colorway'] : '',
                'sku'     => (string)$it['sku'],
                'qty'     => 0,
                'orders'  => [],
                'ids'     => [],
            ];
        }
        $q = (int)$it['quantity'];
        $pick[$key]['qty'] += $q;
        $pick[$key]['orders'][] = [picklist_ref($o), $q, (bool)$o['oversold']];
        $pick[$key]['ids'][(int)$o['id']] = (int)$o['id'];
        $totalSkeins += $q;
        $slipLines++;
    }
}
// Tick keys for the remembered ticks (browser storage): the item plus the
// orders it belongs to, so a different batch of orders starts unticked.
foreach ($pick as $key => $row) {
    $ids = array_values($row['ids']);
    sort($ids);
    $pick[$key]['tick'] = $key . ':' . implode('-', $ids);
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
  <p class="empty no-print"><?= $ids ? 'None of those orders has anything to ship. Nothing to print.' : 'Nothing to ship. All paid orders are marked shipped.' ?></p>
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
  <div class="pl-progress-row">
    <p class="pl-progress" id="pl-progress" aria-live="polite"><strong>0</strong> of <?= count($pick) ?> picked</p>
    <div class="no-print pl-clear">
      <button type="button" class="secondary" id="pl-clear">Clear ticks</button>
      <div class="pl-clear-confirm" id="pl-clear-confirm" hidden>
        <span>Clear every tick on this pick list and its packing slips?</span>
        <button type="button" id="pl-clear-yes" class="danger">Yes, clear</button>
        <button type="button" id="pl-clear-no" class="secondary">Cancel</button>
      </div>
    </div>
  </div>
  <p class="pl-progress pl-progress-slips" id="pl-progress-slips" aria-live="polite"><strong>0</strong> of <?= (int)$slipLines ?> order <?= $slipLines === 1 ? 'line' : 'lines' ?> packed</p>
  <table class="pl-table">
    <thead><tr><th class="pl-tick"><span class="sr-only">Pulled</span></th><th>Photo</th><th>Item</th><th class="pl-num">Qty</th><th>Orders</th></tr></thead>
    <tbody>
    <?php foreach ($pick as $gkey => $row): ?>
      <tr class="pl-row pl-pick" data-tick="<?= e('pick:' . $row['tick']) ?>" data-pick-group="<?= e($gkey) ?>" data-qty="<?= (int)$row['qty'] ?>">
        <td class="pl-tick"><input type="checkbox" class="pl-box" aria-label="Pulled <?= e($row['name']) ?>"></td>
        <td class="pl-photo"><?= picklist_thumb($row['product'], $row['name']) ?></td>
        <td>
          <strong><?= e($row['name']) ?></strong><?= $row['color'] !== '' ? ' <span class="pl-color">' . e($row['color']) . '</span>' : '' ?>
          <small><?= e(implode(' · ', array_filter([$row['brand'], 'SKU ' . $row['sku']]))) ?></small>
        </td>
        <td class="pl-num pl-qty"><?= (int)$row['qty'] ?> <small class="pl-packed"></small></td>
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
      <div class="pl-slip-side">
        <p class="pl-slip-count"><strong><?= (int)$count ?></strong> <?= $count === 1 ? 'skein' : 'skeins' ?></p>
        <?php if ($labels): ?>
          <p class="pl-label<?= $o['label_transaction_id'] && $o['label_status'] === 'purchased' ? ' has-label' : '' ?>">
            <?php if ($o['label_transaction_id'] && $o['label_status'] === 'purchased'): ?>
              Label: <?= e(trim($o['label_carrier'] . ' ' . $o['label_service'])) ?><?= (int)$o['label_test'] ? ' (test)' : '' ?>
            <?php else: ?>
              <?= $o['label_transaction_id'] ? 'Label voided' : 'No label yet' ?>
            <?php endif; ?>
            <a class="no-print" href="/admin/order.php?id=<?= (int)$o['id'] ?>#label"><?= $o['label_transaction_id'] && $o['label_status'] === 'purchased' ? 'Open label' : 'Buy label' ?></a>
          </p>
        <?php endif; ?>
      </div>
    </header>
    <?php if ($o['oversold']): ?>
      <p class="pl-flag">Check stock: this order was oversold</p>
    <?php endif; ?>
    <?php if (!empty($removedByOrder[(int)$o['id']])): $gone = (int)$removedByOrder[(int)$o['id']]; ?>
      <p class="pl-refunded">Partly refunded: <?= $gone ?> <?= $gone === 1 ? 'skein' : 'skeins' ?> removed</p>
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
        <tr class="pl-row" data-tick="<?= e('slip:' . (int)$o['id'] . ':' . (int)$it['id']) ?>" data-pick-group="<?= e(picklist_group_key($p, $it)) ?>" data-qty="<?= (int)$it['quantity'] ?>">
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
        <?php if ((int)($o['refunded_cents'] ?? 0) > 0): ?><tr><td colspan="5">Refunded</td><td class="pl-num">&minus;<?= money((int)$o['refunded_cents']) ?></td></tr><?php endif; ?>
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

  // Ticks: tapping a row ticks it, ticked rows grey out, and ticks are kept
  // in this browser (keyed by item and orders) until cleared. A combined pick
  // row also greys out when every packing slip line for it is ticked; that is
  // derived from the slips and never saved on the pick row itself.
  var KEY = 'pl_ticks', KEEP = 30 * 86400000;
  var ticks = {};
  try { ticks = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { ticks = {}; }
  var rows = Array.prototype.slice.call(root.querySelectorAll('tr.pl-row'));
  var pickRows = rows.filter(function (r) { return r.classList.contains('pl-pick'); });
  var slipRows = rows.filter(function (r) { return !r.classList.contains('pl-pick'); });
  var progress = document.getElementById('pl-progress');
  var slipProgress = document.getElementById('pl-progress-slips');
  var groups = Object.create(null);
  slipRows.forEach(function (r) {
    var g = r.getAttribute('data-pick-group');
    (groups[g] = groups[g] || []).push(r);
  });
  function boxOf(row) { return row.querySelector('.pl-box'); }
  function save() {
    var now = Date.now();
    Object.keys(ticks).forEach(function (k) { if (now - ticks[k] > KEEP) { delete ticks[k]; } });
    try { localStorage.setItem(KEY, JSON.stringify(ticks)); } catch (e) {}
  }
  function paint(row) {
    row.classList.toggle('picked', boxOf(row).checked);
  }
  function count() {
    var n = pickRows.filter(function (r) { return boxOf(r).checked; }).length;
    progress.innerHTML = '<strong>' + n + '</strong> of ' + pickRows.length + ' picked' + (n === pickRows.length && n > 0 ? ': all done' : '');
    var s = slipRows.filter(function (r) { return boxOf(r).checked; }).length;
    slipProgress.innerHTML = '<strong>' + s + '</strong> of ' + slipRows.length + ' order ' + (slipRows.length === 1 ? 'line' : 'lines') + ' packed';
  }
  // Recomputes every row from the saved slip and pick ticks, then the counts.
  function refresh() {
    slipRows.forEach(paint);
    pickRows.forEach(function (row) {
      var slips = groups[row.getAttribute('data-pick-group')] || [];
      var allPacked = slips.length > 0 && slips.every(function (r) { return boxOf(r).checked; });
      var packed = 0;
      slips.forEach(function (r) { if (boxOf(r).checked) { packed += Number(r.getAttribute('data-qty')) || 0; } });
      boxOf(row).checked = !!ticks[row.getAttribute('data-tick')] || allPacked;
      paint(row);
      row.querySelector('.pl-packed').textContent = packed > 0 ? packed + ' of ' + row.getAttribute('data-qty') + ' packed' : '';
    });
    count();
  }
  rows.forEach(function (row) {
    var box = boxOf(row);
    box.checked = !!ticks[row.getAttribute('data-tick')];
    box.addEventListener('change', function () {
      var k = row.getAttribute('data-tick');
      if (box.checked) { ticks[k] = Date.now(); } else { delete ticks[k]; }
      save(); refresh();
    });
    row.addEventListener('click', function (ev) {
      if (ev.target.closest('a, input, button, label')) { return; }
      box.checked = !box.checked;
      box.dispatchEvent(new Event('change'));
    });
  });
  refresh();
  var clear = document.getElementById('pl-clear'), conf = document.getElementById('pl-clear-confirm');
  clear.addEventListener('click', function () { conf.hidden = false; clear.hidden = true; });
  document.getElementById('pl-clear-no').addEventListener('click', function () { conf.hidden = true; clear.hidden = false; });
  document.getElementById('pl-clear-yes').addEventListener('click', function () {
    rows.forEach(function (row) { delete ticks[row.getAttribute('data-tick')]; boxOf(row).checked = false; });
    save(); refresh();
    conf.hidden = true; clear.hidden = false;
  });
})();
</script>
<?php endif; ?>
</div>
<?php admin_footer();
