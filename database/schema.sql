CREATE DATABASE IF NOT EXISTS bouquet_system
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE bouquet_system;

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'staff', 'cashier', 'customer') NOT NULL DEFAULT 'staff',
    must_change_password TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_active (role, is_active)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS raw_materials (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    category ENUM('flower', 'filler', 'wrapper', 'ribbon', 'other') NOT NULL,
    unit VARCHAR(40) NOT NULL DEFAULT 'piece',
    stock_qty DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    reorder_level DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    default_unit_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_raw_materials_name (name),
    KEY idx_raw_materials_category_active (category, is_active)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inventory_batches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    raw_material_id BIGINT UNSIGNED NOT NULL,
    batch_date DATE NOT NULL,
    expiry_date DATE DEFAULT NULL,
    quantity_received DECIMAL(10,2) NOT NULL,
    remaining_qty DECIMAL(10,2) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    created_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_batches_fifo (raw_material_id, expiry_date, batch_date, id),
    CONSTRAINT fk_batches_material
        FOREIGN KEY (raw_material_id) REFERENCES raw_materials (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_batches_creator
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bouquets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    description TEXT DEFAULT NULL,
    selling_price DECIMAL(10,2) NOT NULL,
    image_path VARCHAR(255) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bouquets_active (is_active)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bouquet_ingredients (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bouquet_id BIGINT UNSIGNED NOT NULL,
    raw_material_id BIGINT UNSIGNED NOT NULL,
    quantity_per_bouquet DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bouquet_ingredient (bouquet_id, raw_material_id),
    CONSTRAINT fk_bouquet_ingredients_bouquet
        FOREIGN KEY (bouquet_id) REFERENCES bouquets (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_bouquet_ingredients_material
        FOREIGN KEY (raw_material_id) REFERENCES raw_materials (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    reference_code VARCHAR(32) NOT NULL,
    order_source ENUM('online', 'walk_in') NOT NULL DEFAULT 'online',
    customer_name VARCHAR(120) NOT NULL,
    customer_contact VARCHAR(40) NOT NULL,
    customer_user_id BIGINT UNSIGNED DEFAULT NULL,
    recipient_name VARCHAR(120) DEFAULT NULL,
    fulfillment_method ENUM('delivery', 'pickup') NOT NULL DEFAULT 'delivery',
    delivery_address VARCHAR(500) DEFAULT NULL,
    delivery_date DATE DEFAULT NULL,
    time_slot ENUM('morning', 'afternoon', 'evening') DEFAULT NULL,
    gift_message VARCHAR(1000) DEFAULT NULL,
    payment_method ENUM('cash_on_pickup', 'gcash', 'maya', 'cash') NOT NULL,
    payment_status ENUM('unpaid', 'proof_submitted', 'verified', 'rejected') NOT NULL DEFAULT 'unpaid',
    payment_proof_path VARCHAR(255) DEFAULT NULL,
    order_status ENUM(
        'pending', 'confirmed', 'in_production', 'ready', 'out_for_delivery', 'completed', 'cancelled'
    )
        NOT NULL DEFAULT 'pending',
    subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    stock_deducted_at TIMESTAMP NULL DEFAULT NULL,
    verified_by BIGINT UNSIGNED DEFAULT NULL,
    created_by BIGINT UNSIGNED DEFAULT NULL,
    notes VARCHAR(1000) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_orders_reference_code (reference_code),
    KEY idx_orders_queue (order_status, delivery_date, time_slot),
    KEY idx_orders_slot_capacity (delivery_date, time_slot, order_status),
    KEY idx_orders_payment_status (payment_status, order_status),
    KEY idx_orders_customer_contact (customer_contact),
    KEY idx_orders_customer_user (customer_user_id, created_at),
    CONSTRAINT fk_orders_customer_user
        FOREIGN KEY (customer_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_verifier
        FOREIGN KEY (verified_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_orders_creator
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    bouquet_id BIGINT UNSIGNED DEFAULT NULL,
    item_type ENUM('ready_made', 'custom') NOT NULL,
    item_name_snapshot VARCHAR(150) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    unit_price DECIMAL(10,2) NOT NULL,
    line_total DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_order_items_order (order_id),
    CONSTRAINT fk_order_items_order
        FOREIGN KEY (order_id) REFERENCES orders (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_order_items_bouquet
        FOREIGN KEY (bouquet_id) REFERENCES bouquets (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_item_ingredients (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_item_id BIGINT UNSIGNED NOT NULL,
    raw_material_id BIGINT UNSIGNED DEFAULT NULL,
    material_name_snapshot VARCHAR(150) NOT NULL,
    unit_snapshot VARCHAR(40) NOT NULL,
    quantity_per_item DECIMAL(10,2) NOT NULL,
    unit_cost_snapshot DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (id),
    KEY idx_order_item_ingredients_item (order_item_id),
    KEY idx_order_item_ingredients_material (raw_material_id),
    CONSTRAINT fk_order_item_ingredients_item
        FOREIGN KEY (order_item_id) REFERENCES order_items (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_order_item_ingredients_material
        FOREIGN KEY (raw_material_id) REFERENCES raw_materials (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_material_deductions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    inventory_batch_id BIGINT UNSIGNED NOT NULL,
    raw_material_id BIGINT UNSIGNED NOT NULL,
    quantity DECIMAL(10,2) NOT NULL,
    unit_cost DECIMAL(10,2) NOT NULL,
    deducted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_order_deductions_order (order_id),
    KEY idx_order_deductions_batch (inventory_batch_id),
    CONSTRAINT fk_order_deductions_order
        FOREIGN KEY (order_id) REFERENCES orders (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_deductions_item
        FOREIGN KEY (order_item_id) REFERENCES order_items (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_deductions_batch
        FOREIGN KEY (inventory_batch_id) REFERENCES inventory_batches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_order_deductions_material
        FOREIGN KEY (raw_material_id) REFERENCES raw_materials (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS spoilage_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inventory_batch_id BIGINT UNSIGNED NOT NULL,
    raw_material_id BIGINT UNSIGNED NOT NULL,
    quantity DECIMAL(10,2) NOT NULL,
    unit_cost DECIMAL(10,2) NOT NULL,
    loss_amount DECIMAL(10,2) NOT NULL,
    reason VARCHAR(500) DEFAULT NULL,
    logged_by BIGINT UNSIGNED DEFAULT NULL,
    logged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_spoilage_logged_at (logged_at),
    KEY idx_spoilage_material (raw_material_id, inventory_batch_id),
    CONSTRAINT fk_spoilage_batch
        FOREIGN KEY (inventory_batch_id) REFERENCES inventory_batches (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_spoilage_material
        FOREIGN KEY (raw_material_id) REFERENCES raw_materials (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_spoilage_user
        FOREIGN KEY (logged_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- Demo-only credentials: admin@example.com / password, staff@example.com / password.
-- Both accounts require a password change. Replace/disable these before deployment.
INSERT INTO users (full_name, email, password_hash, role, must_change_password)
VALUES
    ('Store Administrator', 'admin@example.com',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'admin', 1),
    ('Store Staff', 'staff@example.com',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.', 'staff', 1)
ON DUPLICATE KEY UPDATE email = VALUES(email);

INSERT INTO raw_materials (id, name, category, unit, stock_qty, reorder_level, default_unit_price)
VALUES
    (1, 'Red Rose', 'flower', 'stem', 100.00, 20.00, 80.00),
    (2, 'White Rose', 'flower', 'stem', 50.00, 15.00, 80.00),
    (3, 'Pink Carnation', 'flower', 'stem', 60.00, 15.00, 45.00),
    (4, 'Baby''s Breath', 'filler', 'stem', 80.00, 20.00, 15.00),
    (5, 'Eucalyptus', 'filler', 'stem', 40.00, 10.00, 25.00),
    (6, 'Matte Wrapper', 'wrapper', 'sheet', 100.00, 20.00, 35.00),
    (7, 'Kraft Wrapper', 'wrapper', 'sheet', 80.00, 20.00, 25.00),
    (8, 'Satin Ribbon', 'ribbon', 'meter', 100.00, 20.00, 12.00),
    (9, 'Organza Ribbon', 'ribbon', 'meter', 60.00, 15.00, 10.00)
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO inventory_batches
    (raw_material_id, batch_date, expiry_date, quantity_received, remaining_qty, unit_price)
SELECT seed.raw_material_id,
       CURRENT_DATE,
       seed.expiry_date,
       seed.quantity,
       seed.quantity,
       seed.unit_price
FROM (
    SELECT 1 AS raw_material_id, DATE_ADD(CURRENT_DATE, INTERVAL 7 DAY) AS expiry_date,
           100.00 AS quantity, 80.00 AS unit_price
    UNION ALL SELECT 2, DATE_ADD(CURRENT_DATE, INTERVAL 7 DAY), 50.00, 80.00
    UNION ALL SELECT 3, DATE_ADD(CURRENT_DATE, INTERVAL 10 DAY), 60.00, 45.00
    UNION ALL SELECT 4, DATE_ADD(CURRENT_DATE, INTERVAL 5 DAY), 80.00, 15.00
    UNION ALL SELECT 5, DATE_ADD(CURRENT_DATE, INTERVAL 10 DAY), 40.00, 25.00
    UNION ALL SELECT 6, NULL, 100.00, 35.00
    UNION ALL SELECT 7, NULL, 80.00, 25.00
    UNION ALL SELECT 8, NULL, 100.00, 12.00
    UNION ALL SELECT 9, NULL, 60.00, 10.00
) AS seed
WHERE NOT EXISTS (
    SELECT 1
    FROM inventory_batches AS existing_batch
    WHERE existing_batch.raw_material_id = seed.raw_material_id
);

INSERT INTO bouquets (id, name, description, selling_price)
VALUES
    (1, 'Classic Dozen Roses', 'A classic bouquet of twelve red roses.', 1490.00),
    (2, 'Blush Carnation Wrap', 'Pink carnations with baby''s breath in a matte wrap.', 990.00)
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO bouquet_ingredients (bouquet_id, raw_material_id, quantity_per_bouquet)
VALUES
    (1, 1, 12.00),
    (1, 6, 1.00),
    (1, 8, 1.00),
    (2, 3, 10.00),
    (2, 4, 5.00),
    (2, 6, 1.00),
    (2, 9, 1.00)
ON DUPLICATE KEY UPDATE quantity_per_bouquet = VALUES(quantity_per_bouquet);
