-- Apply only after 20261205_public_order_flow.sql on an existing Step 1 database.
-- Fresh installs should use database/schema.sql instead.
ALTER TABLE users
    MODIFY COLUMN role ENUM('admin', 'staff', 'cashier', 'customer') NOT NULL DEFAULT 'staff';

ALTER TABLE orders
    ADD COLUMN customer_user_id BIGINT UNSIGNED DEFAULT NULL AFTER customer_contact,
    ADD KEY idx_orders_customer_user (customer_user_id, created_at),
    ADD CONSTRAINT fk_orders_customer_user
        FOREIGN KEY (customer_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL;
