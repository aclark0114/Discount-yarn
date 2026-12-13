<?php
// Live carts: an anonymous copy of what shoppers have in their carts, shown
// in admin > Live carts. The row is keyed by a random id kept in the session
// (never derived from an IP address) and holds only product ids, quantities,
// a rough location (country, region) and the device type. No name, email or
// IP address. Bots and logged-in admins are skipped, nothing here ever throws
// or breaks a page, and rows are deleted after LIVE_CART_KEEP_DAYS days.

declare(strict_types=1);

require_once __DIR__ . '/activity.php';

const LIVE_CART_KEEP_DAYS = 14;
const LIVE_CART_TOUCH_SECONDS = 60;

// True once schema_v12_carts.sql has been run.
function live_carts_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT cart_key FROM carts WHERE 1 = 0');
            $ready = true;
        } catch (Throwable $ex) {
            $ready = false;
        }
    }
    return $ready;
}

function live_cart_enabled(): bool
{
    return PHP_SAPI !== 'cli' && !activity_skip() && live_carts_ready();
}

function live_cart_row(string $key): ?array
{
    if ($key === '') {
        return null;
    }
    $st = db()->prepare('SELECT id, items, status FROM carts WHERE cart_key = ?');
    $st->execute([$key]);
    return $st->fetch() ?: null;
}

// Mirrors the current session cart into the carts table. Call after the
// session cart changes. An empty cart deletes the row, except a paid one,
// which stays and gets a fresh key for the shopper's next cart.
function live_cart_save(): void
{
    if (!live_cart_enabled()) {
        return;
    }
    try {
        $items = [];
        foreach (cart_raw() as $pid => $qty) {
            if ((int)$pid > 0 && (int)$qty > 0) {
                $items[] = ['product_id' => (int)$pid, 'qty' => (int)$qty];
            }
        }
        $pdo = db();
        $key = (string)($_SESSION['live_cart_key'] ?? '');
        $row = live_cart_row($key);
        if ($row && $row['status'] === 'ordered') {
            unset($_SESSION['live_cart_key'], $_SESSION['live_cart_touch']);
            $key = '';
            $row = null;
        }
        if (!$items) {
            if ($row) {
                $pdo->prepare('DELETE FROM carts WHERE id = ?')->execute([(int)$row['id']]);
            }
            return;
        }
        $json = json_encode($items);
        $now = date('Y-m-d H:i:s');
        if ($row && $row['items'] === $json) {
            // Nothing changed (for example a quantity form saved as it was).
            $pdo->prepare('UPDATE carts SET last_seen_at = ? WHERE id = ?')->execute([$now, (int)$row['id']]);
            return;
        }
        // Same price rules as cart_lines(): active products, quantity capped at stock.
        $ids = array_column($items, 'product_id');
        $st = $pdo->prepare('SELECT * FROM products WHERE is_active = 1 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $cart = cart_raw();
        $subtotal = 0;
        foreach ($st->fetchAll() as $p) {
            $qty = min((int)$cart[$p['id']], max(0, (int)$p['stock']));
            $subtotal += effective_price($p) * $qty;
        }
        $count = array_sum(array_column($items, 'qty'));
        if ($row) {
            // A changed cart is an open cart again, even after a checkout was started.
            $pdo->prepare("UPDATE carts SET items = ?, item_count = ?, subtotal_cents = ?, status = 'open', order_id = NULL, updated_at = ?, last_seen_at = ? WHERE id = ?")
                ->execute([$json, $count, $subtotal, $now, $now, (int)$row['id']]);
            return;
        }
        $country = $region = null;
        $geo = geo_lookup((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $country = ($geo['country'] ?? '') !== '' ? $geo['country'] : null;
        $region = ($geo['region'] ?? '') !== '' ? mb_substr($geo['region'], 0, 80) : null;
        if ($key === '') {
            $key = bin2hex(random_bytes(16));
            $_SESSION['live_cart_key'] = $key;
        }
        $pdo->prepare(
            "INSERT INTO carts (cart_key, items, item_count, subtotal_cents, status, order_id, country, region, device, created_at, updated_at, last_seen_at)
             VALUES (?, ?, ?, ?, 'open', NULL, ?, ?, ?, ?, ?, ?)"
        )->execute([$key, $json, $count, $subtotal, $country, $region, activity_device(), $now, $now, $now]);
    } catch (Throwable $ex) {
        error_log('Live cart save skipped: ' . $ex->getMessage());
    }
}

// Page-view heartbeat: bumps last_seen_at for this session's cart, at most
// once a minute per session.
function live_cart_touch(): void
{
    if (!live_cart_enabled() || empty($_SESSION['live_cart_key']) || cart_count() <= 0) {
        return;
    }
    try {
        $last = (int)($_SESSION['live_cart_touch'] ?? 0);
        if (time() - $last < LIVE_CART_TOUCH_SECONDS) {
            return;
        }
        $_SESSION['live_cart_touch'] = time();
        $st = db()->prepare("UPDATE carts SET last_seen_at = ? WHERE cart_key = ? AND status <> 'ordered'");
        $st->execute([date('Y-m-d H:i:s'), (string)$_SESSION['live_cart_key']]);
    } catch (Throwable $ex) {
        error_log('Live cart touch skipped: ' . $ex->getMessage());
    }
}

// The shopper has a pending order: the cart is "at checkout".
function live_cart_checkout(int $orderId): void
{
    if (!live_cart_enabled()) {
        return;
    }
    live_cart_save();
    try {
        $now = date('Y-m-d H:i:s');
        db()->prepare("UPDATE carts SET status = 'checkout', order_id = ?, updated_at = ?, last_seen_at = ? WHERE cart_key = ? AND status <> 'ordered'")
            ->execute([$orderId, $now, $now, (string)($_SESSION['live_cart_key'] ?? '')]);
    } catch (Throwable $ex) {
        error_log('Live cart checkout skipped: ' . $ex->getMessage());
    }
}

// The order was paid (webhook or success page, so no shopper session here).
function live_cart_mark_ordered(int $orderId): void
{
    if (!live_carts_ready()) {
        return;
    }
    try {
        $now = date('Y-m-d H:i:s');
        db()->prepare("UPDATE carts SET status = 'ordered', updated_at = ?, last_seen_at = ? WHERE order_id = ? AND status <> 'ordered'")
            ->execute([$now, $now, $orderId]);
    } catch (Throwable $ex) {
        error_log('Live cart ordered skipped: ' . $ex->getMessage());
    }
}

function live_cart_prune(): int
{
    if (!live_carts_ready()) {
        return 0;
    }
    $st = db()->prepare('DELETE FROM carts WHERE updated_at < ?');
    $st->execute([date('Y-m-d H:i:s', time() - LIVE_CART_KEEP_DAYS * 86400)]);
    return $st->rowCount();
}
