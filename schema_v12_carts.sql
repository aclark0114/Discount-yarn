-- v12: anonymous copy of what shoppers have in their carts, for admin > Live carts.
-- Run once in phpMyAdmin after schema_v11_reddit.sql.
-- cart_key: random id made per browser session and kept in the session (never derived from an IP address).
-- items: JSON list of {product_id, qty}. No name, email or IP address is stored.
-- status: open, checkout (a pending order exists) or ordered (paid).
-- country and region come from the IP when the row is created; the IP itself is never kept.
-- Rows not updated for 14 days are deleted by cron/expire_pending.php.

CREATE TABLE IF NOT EXISTS carts (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cart_key       CHAR(32) NOT NULL,
  items          TEXT NOT NULL,
  item_count     INT NOT NULL DEFAULT 0,
  subtotal_cents INT NOT NULL DEFAULT 0,
  status         VARCHAR(20) NOT NULL DEFAULT 'open',
  order_id       INT NULL,
  country        CHAR(2) NULL,
  region         VARCHAR(80) NULL,
  device         VARCHAR(10) NOT NULL DEFAULT 'desktop',
  created_at     DATETIME NOT NULL,
  updated_at     DATETIME NOT NULL,
  last_seen_at   DATETIME NOT NULL,
  UNIQUE KEY uq_carts_key (cart_key),
  KEY idx_carts_updated (updated_at),
  KEY idx_carts_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
