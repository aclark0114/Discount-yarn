-- v14: contacting customers and Stripe refunds from the order page
-- (see README, Contacting customers and Refunds).
-- Run once in phpMyAdmin after schema_v13_shipping.sql.
-- order_messages: every email sent from an order page (contact and refund
-- emails), including failed attempts. error is a short reason, never a token.
-- order_refunds: every refund started from an order page. A row is saved with
-- its idempotency_key BEFORE Stripe is called; the same key goes to Stripe as
-- its Idempotency-Key, so a replay can never refund twice. items is JSON
-- [{"order_item_id":1,"qty":1,"amount_cents":1200}]. status is pending,
-- succeeded, failed or canceled. description is the line shown to the
-- customer and in the history ("1 x Merino (Pine), tax").
-- orders.refunded_cents counts refunds Stripe accepted (pending or
-- succeeded); refund_status is NULL, partial or full.

CREATE TABLE IF NOT EXISTS order_messages (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id    INT UNSIGNED NOT NULL,
  subject     VARCHAR(200) NOT NULL,
  body        TEXT NOT NULL,
  sent_ok     TINYINT(1) NOT NULL DEFAULT 0,
  error       VARCHAR(255) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_order_messages_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_refunds (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id          INT UNSIGNED NOT NULL,
  stripe_refund_id  VARCHAR(64) NULL,
  amount_cents      INT NOT NULL,
  items             TEXT NULL,
  shipping_cents    INT NOT NULL DEFAULT 0,
  tax_cents         INT NOT NULL DEFAULT 0,
  reason            VARCHAR(40) NOT NULL DEFAULT '',
  description       VARCHAR(255) NULL,
  note              TEXT NULL,
  status            VARCHAR(20) NOT NULL DEFAULT 'pending',
  error             VARCHAR(255) NULL,
  idempotency_key   VARCHAR(64) NOT NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NULL,
  UNIQUE KEY uq_order_refunds_key (idempotency_key),
  KEY idx_order_refunds_order (order_id),
  KEY idx_order_refunds_stripe (stripe_refund_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE orders ADD COLUMN refunded_cents INT NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN refund_status VARCHAR(20) NULL;
