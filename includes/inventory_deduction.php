<?php
declare(strict_types=1);

function deduct_order_inventory(PDO $pdo, int $orderId): void
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Inventory deduction must run inside a transaction.');
    }

    $orderStatement = $pdo->prepare(
        'SELECT id, stock_deducted_at
         FROM orders
         WHERE id = :id
         FOR UPDATE'
    );
    $orderStatement->execute(['id' => $orderId]);
    $order = $orderStatement->fetch();
    if ($order === false) {
        throw new RuntimeException('The order no longer exists.');
    }
    if ($order['stock_deducted_at'] !== null) {
        return;
    }

    $ingredientStatement = $pdo->prepare(
        'SELECT oi.id AS order_item_id, oi.quantity AS item_quantity,
                oii.raw_material_id, oii.material_name_snapshot,
                oii.quantity_per_item
         FROM order_items AS oi
         JOIN order_item_ingredients AS oii ON oii.order_item_id = oi.id
         WHERE oi.order_id = :order_id
         ORDER BY oi.id, oii.raw_material_id'
    );
    $ingredientStatement->execute(['order_id' => $orderId]);
    $ingredients = $ingredientStatement->fetchAll();
    if ($ingredients === []) {
        throw new RuntimeException('This order has no inventory recipe to deduct.');
    }

    $requiredByMaterial = [];
    foreach ($ingredients as $ingredient) {
        if ($ingredient['raw_material_id'] === null) {
            throw new RuntimeException(
                'A required material was removed from inventory. Review the order recipe before continuing.'
            );
        }

        $materialId = (int) $ingredient['raw_material_id'];
        $quantity = (float) $ingredient['item_quantity'] * (float) $ingredient['quantity_per_item'];
        if ($materialId < 1 || $quantity <= 0) {
            throw new RuntimeException('The order contains an invalid inventory quantity.');
        }
        $requiredByMaterial[$materialId] = ($requiredByMaterial[$materialId] ?? 0.0) + $quantity;
    }
    ksort($requiredByMaterial);

    $stockByMaterial = [];
    $stockLock = $pdo->prepare(
        'SELECT name, stock_qty, is_active
         FROM raw_materials
         WHERE id = :id
         FOR UPDATE'
    );
    foreach ($requiredByMaterial as $materialId => $requiredQuantity) {
        $stockLock->execute(['id' => $materialId]);
        $material = $stockLock->fetch();
        if ($material === false || !(bool) $material['is_active']) {
            throw new RuntimeException('A required material is no longer active in inventory.');
        }
        if ((float) $material['stock_qty'] < $requiredQuantity) {
            throw new RuntimeException($material['name'] . ' does not have enough stock for this order.');
        }
        $stockByMaterial[$materialId] = $material;
    }

    $batchLock = $pdo->prepare(
        'SELECT id, remaining_qty, unit_price
         FROM inventory_batches
         WHERE raw_material_id = :raw_material_id
           AND remaining_qty > 0
           AND (expiry_date IS NULL OR expiry_date >= CURRENT_DATE)
         ORDER BY (expiry_date IS NULL), expiry_date, batch_date, id
         FOR UPDATE'
    );
    $batchesByMaterial = [];
    foreach ($requiredByMaterial as $materialId => $requiredQuantity) {
        $batchLock->execute(['raw_material_id' => $materialId]);
        $batches = $batchLock->fetchAll();
        $availableQuantity = 0.0;
        foreach ($batches as $batch) {
            $availableQuantity += (float) $batch['remaining_qty'];
        }
        if ($availableQuantity + 0.000001 < $requiredQuantity) {
            throw new RuntimeException(
                $stockByMaterial[$materialId]['name'] . ' does not have enough unexpired batch stock.'
            );
        }
        $batchesByMaterial[$materialId] = array_map(
            static function (array $batch): array {
                return [
                    'id' => (int) $batch['id'],
                    'remaining_qty' => (float) $batch['remaining_qty'],
                    'unit_price' => (string) $batch['unit_price'],
                ];
            },
            $batches
        );
    }

    $updateBatch = $pdo->prepare(
        'UPDATE inventory_batches
         SET remaining_qty = :remaining_qty
         WHERE id = :id AND remaining_qty >= :deducted_quantity'
    );
    $insertDeduction = $pdo->prepare(
        'INSERT INTO order_material_deductions
            (order_id, order_item_id, inventory_batch_id, raw_material_id, quantity, unit_cost)
         VALUES
            (:order_id, :order_item_id, :inventory_batch_id, :raw_material_id, :quantity, :unit_cost)'
    );

    foreach ($ingredients as $ingredient) {
        $materialId = (int) $ingredient['raw_material_id'];
        $remainingToDeduct = (float) $ingredient['item_quantity']
            * (float) $ingredient['quantity_per_item'];

        foreach ($batchesByMaterial[$materialId] as $batchIndex => $batch) {
            if ($remainingToDeduct <= 0.000001) {
                break;
            }
            if ($batch['remaining_qty'] <= 0.000001) {
                continue;
            }

            $deductedQuantity = min($remainingToDeduct, $batch['remaining_qty']);
            $batchRemaining = $batch['remaining_qty'] - $deductedQuantity;
            $updateBatch->execute([
                'remaining_qty' => number_format($batchRemaining, 2, '.', ''),
                'id' => $batch['id'],
                'deducted_quantity' => number_format($deductedQuantity, 2, '.', ''),
            ]);
            if ($updateBatch->rowCount() !== 1) {
                throw new RuntimeException('Inventory changed during checkout. Please try again.');
            }

            $insertDeduction->execute([
                'order_id' => $orderId,
                'order_item_id' => (int) $ingredient['order_item_id'],
                'inventory_batch_id' => $batch['id'],
                'raw_material_id' => $materialId,
                'quantity' => number_format($deductedQuantity, 2, '.', ''),
                'unit_cost' => $batch['unit_price'],
            ]);

            $batchesByMaterial[$materialId][$batchIndex]['remaining_qty'] = $batchRemaining;
            $remainingToDeduct -= $deductedQuantity;
        }

        if ($remainingToDeduct > 0.000001) {
            throw new RuntimeException('Inventory changed during checkout. Please try again.');
        }
    }

    $updateStock = $pdo->prepare(
        'UPDATE raw_materials
         SET stock_qty = stock_qty - :quantity
         WHERE id = :id AND stock_qty >= :quantity'
    );
    foreach ($requiredByMaterial as $materialId => $requiredQuantity) {
        $updateStock->execute([
            'quantity' => number_format($requiredQuantity, 2, '.', ''),
            'id' => $materialId,
        ]);
        if ($updateStock->rowCount() !== 1) {
            throw new RuntimeException('Inventory changed during checkout. Please try again.');
        }
    }

    $markDeducted = $pdo->prepare(
        'UPDATE orders SET stock_deducted_at = CURRENT_TIMESTAMP WHERE id = :id'
    );
    $markDeducted->execute(['id' => $orderId]);
}
