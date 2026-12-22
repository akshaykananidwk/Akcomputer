-- v109: website orders - the delivery PIN code the charge was decided from, and
-- the ad or link the customer came by. Adds only; old orders are not changed.
ALTER TABLE web_orders ADD COLUMN pincode VARCHAR(6) NULL;
ALTER TABLE web_orders ADD COLUMN utm_source VARCHAR(100) NULL;
ALTER TABLE web_orders ADD COLUMN utm_medium VARCHAR(100) NULL;
ALTER TABLE web_orders ADD COLUMN utm_campaign VARCHAR(150) NULL;
ALTER TABLE web_orders ADD COLUMN gclid VARCHAR(255) NULL;
ALTER TABLE web_orders ADD COLUMN fbclid VARCHAR(512) NULL;
