-- Apply only to databases created from the original Step 1 schema.
-- Fresh installs should use database/schema.sql instead.
ALTER TABLE orders
    ADD COLUMN fulfillment_method ENUM('delivery', 'pickup') NOT NULL DEFAULT 'delivery'
        AFTER recipient_name,
    MODIFY COLUMN order_status ENUM(
        'pending', 'confirmed', 'in_production', 'ready', 'out_for_delivery', 'completed', 'cancelled'
    ) NOT NULL DEFAULT 'pending',
    ADD KEY idx_orders_slot_capacity (delivery_date, time_slot, order_status);
