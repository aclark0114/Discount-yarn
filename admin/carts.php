<?php
require __DIR__ . '/_auth.php';
require __DIR__ . '/../includes/live_carts.php';

const CART_ACTIVE_MINUTES = 10;
const CART_ABANDONED_MINUTES = 60;
const CART_ROW_LIMIT = 100;

$tabs = ['active' => 'Active now', 'day' => 'Last 24 hours', 'abandoned' => 'Abandoned', 'ordered' => 'Ordered'];
$tab = isset($_GET['tab']) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'active';

$ready = live_carts_ready();
$rows = [];
$products = [];
$tiles = ['active' => 0, 'open' => 0, 'open_cents' => 0, 'abandoned' => 0, 'ordered' => 0];
$stamp = fn(int $secondsAgo): string => date('Y-m-d H:i:s', time() - $secondsAgo);

if ($ready) {
    $pdo = db();
    $one = function (string $sql, array $args = []) use ($pdo): array {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetch() ?: [];
    };
    $active = $stamp(CART_ACTIVE_MINUTES * 60);
    $idle = $stamp(CART_ABANDONED_MINUTES * 60);
    $day = $stamp(86400);
    $week = $stamp(7 * 86400);

    $tiles['active'] = (int)($one("SELECT COUNT(*) AS n FROM carts WHERE item_count > 0 AND status <> 'ordered' AND last_seen_at >= ?", [$active])['n'] ?? 0);
    $o = $one("SELECT COUNT(*) AS n, COALESCE(SUM(subtotal_cents), 0) AS cents FROM carts WHERE item_count > 0 AND status <> 'ordered' AND last_seen_at >= ?", [$day]);
    $tiles['open'] = (int)($o['n'] ?? 0);
    $tiles['open_cents'] = (int)($o['cents'] ?? 0);
    $tiles['abandoned'] = (int)($one("SELECT COUNT(*) AS n FROM carts WHERE item_count > 0 AND status <> 'ordered' AND last_seen_at >= ? AND last_seen_at < ?", [$day, $idle])['n'] ?? 0);
    $tiles['ordered'] = (int)($one("SELECT COUNT(*) AS n FROM carts WHERE status = 'ordered' AND updated_at >= ?", [$day])['n'] ?? 0);

    $where = 'item_count > 0';
    $args = [];
    switch ($tab) {
        case 'active':
            $where .= " AND status <> 'ordered' AND last_seen_at >= ?";
            $args = [$active];
            break;
        case 'abandoned':
            $where .= " AND status <> 'ordered' AND last_seen_at < ? AND last_seen_at >= ?";
            $args = [$idle, $week];
            break;
        case 'ordered':
            $where .= " AND status = 'ordered'";
            break;
        default:
            $where .= ' AND last_seen_at >= ?';
            $args = [$day];
    }
    $st = $pdo->prepare("SELECT * FROM carts WHERE $where ORDER BY last_seen_at DESC, id DESC LIMIT " . CART_ROW_LIMIT);
    $st->execute($args);
    $rows = $st->fetchAll();

    // Every product on the page, in one query. No is_active filter: gone or
    // inactive products are called out on the row.
    $ids = [];
    foreach ($rows as $i => $r) {
        $items = json_decode((string)$r['items'], true);
        $rows[$i]['list'] = is_array($items) ? $items : [];
        foreach ($rows[$i]['list'] as $it) {
            $ids[(int)($it['product_id'] ?? 0)] = true;
        }
    }
    unset($ids[0]);
    if ($ids) {
        $ids = array_keys($ids);
        $st = $pdo->prepare('SELECT * FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        foreach ($st->fetchAll() as $p) {
            $products[(int)$p['id']] = $p;
        }
    }
}

function cart_ago(string $when): string
{
    $s = max(0, time() - (int)strtotime($when));
    if ($s < 60) {
        return 'just now';
    }
    if ($s < 3600) {
        return floor($s / 60) . ' min ago';
    }
    if ($s < 86400) {
        $h = (int)floor($s / 3600);
        return $h . ($h === 1 ? ' hour ago' : ' hours ago');
    }
    $d = (int)floor($s / 86400);
    return $d . ($d === 1 ? ' day ago' : ' days ago');
}

// [label, css class] for the status pill.
function cart_pill(array $r): array
{
    if ($r['status'] === 'ordered') {
        return ['Ordered', 'ordered'];
    }
    $idle = time() - (int)strtotime($r['last_seen_at']);
    if ($idle >= CART_ABANDONED_MINUTES * 60) {
        return ['Abandoned', 'abandoned'];
    }
    if ($r['status'] === 'checkout') {
        return ['At checkout', 'checkout'];
    }
    return $idle < CART_ACTIVE_MINUTES * 60 ? ['Active now', 'active'] : ['Browsing', 'browsing'];
}

admin_header('Live carts');
?>
<div class="head"><h1>Live carts</h1></div>

<?php if (!$ready): ?>
  <p class="error">Run schema_v12_carts.sql in phpMyAdmin to start recording carts.</p>
<?php else: ?>
  <div class="stats">
    <div><strong><?= $tiles['active'] ?></strong><span>carts active now</span></div>
    <div><strong><?= $tiles['open'] ?></strong><span>open carts, last 24 hours (<?= money($tiles['open_cents']) ?>)</span></div>
    <div><strong><?= $tiles['abandoned'] ?></strong><span>abandoned, last 24 hours</span></div>
    <div><strong><?= $tiles['ordered'] ?></strong><span>became orders, last 24 hours</span></div>
  </div>

  <div class="head">
    <nav class="tabs">
      <?php foreach ($tabs as $k => $label): ?>
        <a href="/admin/carts.php?tab=<?= e($k) ?>"<?= $k === $tab ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <label class="check auto-refresh"><input type="checkbox" id="auto-refresh"> Refresh every 30 seconds</label>
  </div>

  <?php if (!$rows): ?>
    <p class="empty">No carts here.</p>
  <?php else: ?>
  <div class="table-wrap">
  <table class="carts-table">
    <thead><tr><th>Status</th><th>Last activity</th><th>Items</th><th>Skeins</th><th>Value now</th><th>Device</th><th>Where</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        [$pillLabel, $pillClass] = cart_pill($r);
        $value = 0;
        $notes = [];
        $where = implode(', ', array_filter([(string)$r['region'], (string)$r['country']], fn($x) => trim($x) !== ''));
    ?>
      <tr>
        <td data-label="Status">
          <span class="pill pill-<?= e($pillClass) ?>"><?= e($pillLabel) ?></span>
          <?php if ($r['status'] === 'ordered' && $r['order_id']): ?>
            <br><a href="/admin/order.php?id=<?= (int)$r['order_id'] ?>">View order</a>
          <?php endif; ?>
        </td>
        <td data-label="Last activity"><span title="<?= e(date('M j, Y g:i:s a', strtotime($r['last_seen_at']))) ?>"><?= e(cart_ago($r['last_seen_at'])) ?></span></td>
        <td class="cart-items" data-label="Items">
          <?php foreach ($r['list'] as $it):
              $p = $products[(int)($it['product_id'] ?? 0)] ?? null;
              $qty = (int)($it['qty'] ?? 0);
              if (!$p) {
                  $notes[] = 'gone';
                  echo '<div class="cart-item"><span class="cart-item-gone">Product no longer in the store</span> <strong class="item-qty">&times; ' . $qty . '</strong></div>';
                  continue;
              }
              $state = '';
              if (!empty($p['admin_hidden'])) {
                  $state = 'hidden';
              } elseif (!(int)$p['is_active']) {
                  $state = 'unavailable';
              } elseif ((int)$p['stock'] <= 0) {
                  $state = 'sold out';
              } else {
                  $value += effective_price($p) * min($qty, (int)$p['stock']);
              }
              if ($state !== '') {
                  $notes[] = $state;
              }
          ?>
            <div class="cart-item">
              <img class="cart-thumb" src="<?= e(product_image($p, 120)) ?>" alt="" width="40" height="40" loading="lazy">
              <span>
                <?= e($p['name']) ?>
                <?php if ((string)$p['colorway'] !== ''): ?><small class="item-brand"><?= e($p['colorway']) ?></small><?php endif; ?>
                <?php if ($state !== ''): ?><small class="cart-item-flag"><?= e(ucfirst($state)) ?></small><?php endif; ?>
              </span>
              <strong class="item-qty">&times; <?= $qty ?></strong>
            </div>
          <?php endforeach; ?>
        </td>
        <td data-label="Skeins"><?= (int)$r['item_count'] ?></td>
        <td data-label="Value now"><?= money($value) ?><?php if ($notes): ?><small class="item-brand">Not counted: <?= e(implode(', ', array_unique($notes))) ?></small><?php endif; ?></td>
        <td data-label="Device"><?= e(ucfirst((string)$r['device'])) ?></td>
        <td data-label="Where"><?= $where !== '' ? e($where) : '<span class="muted-note">Unknown</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if (count($rows) >= CART_ROW_LIMIT): ?><p class="muted-note">Showing the <?= CART_ROW_LIMIT ?> most recent carts.</p><?php endif; ?>
  <?php endif; ?>
  <p class="muted-note">Carts are anonymous: products, quantities, device and rough location only. They are deleted after <?= LIVE_CART_KEEP_DAYS ?> days. Shoppers with Do Not Track on are still listed, but bots and logged-in admins are not.</p>
  <script>
  (function () {
    var box = document.getElementById('auto-refresh'), key = 'carts-auto-refresh', timer = null;
    function read() { try { return localStorage.getItem(key) === '1'; } catch (e) { return false; } }
    function write(on) { try { localStorage.setItem(key, on ? '1' : '0'); } catch (e) {} }
    function apply() {
      clearTimeout(timer);
      if (box.checked) { timer = setTimeout(function () { location.reload(); }, 30000); }
    }
    box.checked = read();
    box.addEventListener('change', function () { write(box.checked); apply(); });
    apply();
  })();
  </script>
<?php endif; ?>
<?php admin_footer();
