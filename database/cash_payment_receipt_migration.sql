-- Sweet Choice - Cash Payment & Receipt Management Migration
-- Safely adds payment confirmation timestamp and confirming staff reference to `orders`
-- while reusing existing `payment_method`, `payment_status`, and `status` columns.

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS paid_at DATETIME NULL DEFAULT NULL COMMENT 'Actual date/time payment was confirmed' AFTER payment_status,
    ADD COLUMN IF NOT EXISTS payment_confirmed_by INT NULL DEFAULT NULL COMMENT 'Staff user ID who confirmed cash payment' AFTER paid_at;

-- Backfill paid_at for historical already-paid non-cash orders (never touches pending orders)
UPDATE orders
SET paid_at = created_at
WHERE payment_status = 'paid' AND paid_at IS NULL;

-- Helpful indexes for Admin Cash Payment Management filtering and search
CREATE INDEX idx_orders_payment_status ON orders (payment_status);
CREATE INDEX idx_orders_payment_method_status ON orders (payment_method, payment_status);
