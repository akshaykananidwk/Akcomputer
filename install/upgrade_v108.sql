-- v108: online store orders - the courier charge as its own amount, and
-- payment on the site with Razorpay (paid_at is written only by the signed
-- webhook, razorpay_webhook.php). Adds only; old orders are not changed.
ALTER TABLE web_orders ADD COLUMN ship_charge DECIMAL(10,2) NOT NULL DEFAULT 0;
ALTER TABLE web_orders ADD COLUMN rzp_order_id VARCHAR(40) NULL;
ALTER TABLE web_orders ADD COLUMN rzp_payment_id VARCHAR(40) NULL;
ALTER TABLE web_orders ADD COLUMN paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0;
ALTER TABLE web_orders ADD COLUMN paid_at DATETIME NULL;
ALTER TABLE web_orders ADD INDEX idx_wo_rzp (rzp_order_id);
