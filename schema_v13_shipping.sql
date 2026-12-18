-- v13: shipping labels through Shippo (see README, Shipping labels).
-- Run once in phpMyAdmin after schema_v12_carts.sql.
-- ship_*: the ship-to address as separate fields, saved at payment from
-- Stripe (older orders are read from shipping_address and can be corrected on
-- the order page). shipping_address stays as the customer entered it.
-- label_*: the bought label. label_status is purchased, refund_pending or
-- refunded. label_test is 1 for test labels (shippo_test_ token).
-- label_lock / label_lock_at: held while a label is being bought so two
-- clicks can never buy two labels.

ALTER TABLE orders ADD COLUMN ship_name VARCHAR(200) NULL;
ALTER TABLE orders ADD COLUMN ship_line1 VARCHAR(200) NULL;
ALTER TABLE orders ADD COLUMN ship_line2 VARCHAR(200) NULL;
ALTER TABLE orders ADD COLUMN ship_city VARCHAR(120) NULL;
ALTER TABLE orders ADD COLUMN ship_state VARCHAR(80) NULL;
ALTER TABLE orders ADD COLUMN ship_zip VARCHAR(20) NULL;
ALTER TABLE orders ADD COLUMN ship_country CHAR(2) NULL;
ALTER TABLE orders ADD COLUMN ship_phone VARCHAR(40) NULL;
ALTER TABLE orders ADD COLUMN label_transaction_id VARCHAR(64) NULL;
ALTER TABLE orders ADD COLUMN label_url VARCHAR(500) NULL;
ALTER TABLE orders ADD COLUMN label_tracking_url VARCHAR(500) NULL;
ALTER TABLE orders ADD COLUMN label_carrier VARCHAR(60) NULL;
ALTER TABLE orders ADD COLUMN label_service VARCHAR(120) NULL;
ALTER TABLE orders ADD COLUMN label_cost_cents INT NULL;
ALTER TABLE orders ADD COLUMN label_created_at DATETIME NULL;
ALTER TABLE orders ADD COLUMN label_status VARCHAR(20) NULL;
ALTER TABLE orders ADD COLUMN label_test TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE orders ADD COLUMN label_lock VARCHAR(32) NULL;
ALTER TABLE orders ADD COLUMN label_lock_at DATETIME NULL;
