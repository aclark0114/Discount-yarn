-- v11: Reddit ads attribution on orders (see README, Reddit ads tracking).
-- Run once in phpMyAdmin after schema_v10_geo.sql.
-- reddit_click_id: the rdt_cid from the Reddit ad the shopper clicked, if any.
-- reddit_uuid: the Reddit Pixel's first-party _rdt_uuid cookie, if set.
-- reddit_track: 1 when Reddit tracking was allowed for the shopper at checkout
-- (no Do Not Track or Global Privacy Control). Only those orders are reported
-- to Reddit's Conversions API, with the click id and pixel id when present.

ALTER TABLE orders ADD COLUMN reddit_click_id VARCHAR(200) NULL;
ALTER TABLE orders ADD COLUMN reddit_uuid VARCHAR(200) NULL;
ALTER TABLE orders ADD COLUMN reddit_track TINYINT(1) NOT NULL DEFAULT 0;
