<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/inventory_deduction.php';
require_once __DIR__ . '/../includes/order_statuses.php';
require_auth(['admin', 'staff', 'cashier']);
require_once __DIR__ . '/../config/database.php';

function pos_parse_quantities($input): array
{
    if (!is_array($input)) {
        return [];
    }

    $quantities = [];
    foreach ($input as $id => $quantity) {
        if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1
            || !is_scalar($quantity) || !preg_match('/^\d{1,4}$/', (string) $quantity)) {
            throw new InvalidArgumentException('Use whole-number quantities for POS items.');
        }

        if ((int) $quantity > 0) {
            $quantities[(int) $id] = (int) $quantity;
        }
    }

    return $quantities;
}

function pos_money_to_cents(string $amount): int
{
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $amount)) {
        throw new InvalidArgumentException('Enter the cash received as a valid peso amount.');
    }

    return (int) round((float) $amount * 100);
}

function pos_cents_to_decimal(int $amount): string
{
    return number_format($amount / 100, 2, '.', '');
}

function pos_load_catalog(PDO $pdo): array
{
    $materialStatement = $pdo->query(
        'SELECT rm.id, rm.name, rm.category, rm.unit, rm.stock_qty,
                rm.default_unit_price, rm.is_active,
                LEAST(rm.stock_qty, COALESCE(batch_stock.available_qty, 0)) AS available_stock_qty
         FROM raw_materials AS rm
         LEFT JOIN (
             SELECT raw_material_id, SUM(remaining_qty) AS available_qty
             FROM inventory_batches
             WHERE remaining_qty > 0
               AND (expiry_date IS NULL OR expiry_date >= CURRENT_DATE)
             GROUP BY raw_material_id
         ) AS batch_stock ON batch_stock.raw_material_id = rm.id
         WHERE rm.is_active = 1
         ORDER BY rm.category, rm.name'
    );
    $materials = [];
    foreach ($materialStatement->fetchAll() as $material) {
        $materials[(int) $material['id']] = $material;
    }

    $bouquetStatement = $pdo->query(
        'SELECT id, name, description, selling_price
         FROM bouquets
         WHERE is_active = 1
         ORDER BY name'
    );
    $bouquets = [];
    foreach ($bouquetStatement->fetchAll() as $bouquet) {
        $bouquets[(int) $bouquet['id']] = $bouquet;
    }

    $recipeStatement = $pdo->query(
        'SELECT bi.bouquet_id, bi.raw_material_id, bi.quantity_per_bouquet,
                rm.name, rm.unit, rm.default_unit_price, rm.is_active,
                LEAST(rm.stock_qty, COALESCE(batch_stock.available_qty, 0)) AS available_stock_qty
         FROM bouquet_ingredients AS bi
         JOIN raw_materials AS rm ON rm.id = bi.raw_material_id
         LEFT JOIN (
             SELECT raw_material_id, SUM(remaining_qty) AS available_qty
             FROM inventory_batches
             WHERE remaining_qty > 0
               AND (expiry_date IS NULL OR expiry_date >= CURRENT_DATE)
             GROUP BY raw_material_id
         ) AS batch_stock ON batch_stock.raw_material_id = rm.id
         ORDER BY bi.bouquet_id, bi.raw_material_id'
    );
    $recipes = [];
    foreach ($recipeStatement->fetchAll() as $ingredient) {
        $recipes[(int) $ingredient['bouquet_id']][] = $ingredient;
    }

    return [$bouquets, $materials, $recipes];
}

function pos_bouquet_max_quantity(array $ingredients): int
{
    if ($ingredients === []) {
        return 0;
    }

    $maximum = PHP_INT_MAX;
    foreach ($ingredients as $ingredient) {
        if (!(bool) $ingredient['is_active'] || (float) $ingredient['quantity_per_bouquet'] <= 0) {
            return 0;
        }
        $stock = (float) $ingredient['available_stock_qty'];
        $maximum = min(
            $maximum,
            (int) floor($stock / (float) $ingredient['quantity_per_bouquet'])
        );
    }

    return max(0, $maximum);
}

function pos_build_sale(
    array $bouquetQuantities,
    array $materialQuantities,
    array $bouquets,
    array $materials,
    array $recipes
): array {
    $items = [];
    $totalCents = 0;

    foreach ($bouquetQuantities as $bouquetId => $quantity) {
        if (!isset($bouquets[$bouquetId]) || empty($recipes[$bouquetId])) {
            throw new RuntimeException('A selected bouquet is unavailable or has no recipe.');
        }

        $bouquet = $bouquets[$bouquetId];
        $ingredients = [];
        foreach ($recipes[$bouquetId] as $ingredient) {
            if (!(bool) $ingredient['is_active'] || (float) $ingredient['quantity_per_bouquet'] <= 0) {
                throw new RuntimeException($bouquet['name'] . ' contains an unavailable recipe item.');
            }
            $ingredients[] = [
                'material_id' => (int) $ingredient['raw_material_id'],
                'name' => $ingredient['name'],
                'unit' => $ingredient['unit'],
                'quantity_per_item' => (float) $ingredient['quantity_per_bouquet'],
                'unit_cost' => (string) $ingredient['default_unit_price'],
            ];
        }

        $unitPriceCents = (int) round((float) $bouquet['selling_price'] * 100);
        $lineTotalCents = $unitPriceCents * $quantity;
        $totalCents += $lineTotalCents;
        $items[] = [
            'bouquet_id' => $bouquetId,
            'item_type' => 'ready_made',
            'name' => $bouquet['name'],
            'quantity' => $quantity,
            'unit_price_cents' => $unitPriceCents,
            'line_total_cents' => $lineTotalCents,
            'ingredients' => $ingredients,
        ];
    }

    foreach ($materialQuantities as $materialId => $quantity) {
        if (!isset($materials[$materialId]) || !(bool) $materials[$materialId]['is_active']) {
            throw new RuntimeException('A selected loose item is no longer available.');
        }

        $material = $materials[$materialId];
        $unitPriceCents = (int) round((float) $material['default_unit_price'] * 100);
        $lineTotalCents = $unitPriceCents * $quantity;
        $totalCents += $lineTotalCents;
        $items[] = [
            'bouquet_id' => null,
            'item_type' => 'custom',
            'name' => $material['name'],
            'quantity' => $quantity,
            'unit_price_cents' => $unitPriceCents,
            'line_total_cents' => $lineTotalCents,
            'ingredients' => [[
                'material_id' => $materialId,
                'name' => $material['name'],
                'unit' => $material['unit'],
                'quantity_per_item' => 1.0,
                'unit_cost' => (string) $material['default_unit_price'],
            ]],
        ];
    }

    if ($items === []) {
        throw new RuntimeException('Add at least one bouquet or loose item to the sale.');
    }

    return [$items, $totalCents];
}

function pos_generate_reference_code(): string
{
    return sprintf('FLR-%s-%04d', date('Y'), random_int(0, 9999));
}

function pos_fetch_order_cards(PDO $pdo, string $where, array $parameters): array
{
    $statement = $pdo->prepare(
        'SELECT o.id, o.reference_code, o.customer_name, o.customer_contact,
                o.recipient_name, o.gift_message, o.order_status, o.payment_status,
                o.payment_method, o.fulfillment_method, o.delivery_address,
                o.delivery_date, o.time_slot, o.total_amount,
                oi.id AS order_item_id, oi.item_name_snapshot, oi.quantity AS item_quantity,
                oii.material_name_snapshot, oii.unit_snapshot, oii.quantity_per_item
         FROM orders AS o
         LEFT JOIN order_items AS oi ON oi.order_id = o.id
         LEFT JOIN order_item_ingredients AS oii ON oii.order_item_id = oi.id
         WHERE ' . $where . '
         ORDER BY o.delivery_date IS NULL, o.delivery_date,
                  FIELD(o.time_slot, \'morning\', \'afternoon\', \'evening\'),
                  o.created_at, o.id, oi.id, oii.raw_material_id'
    );
    $statement->execute($parameters);
    $orders = [];

    foreach ($statement->fetchAll() as $row) {
        $orderId = (int) $row['id'];
        if (!isset($orders[$orderId])) {
            $orders[$orderId] = [
                'id' => $orderId,
                'reference_code' => $row['reference_code'],
                'customer_name' => $row['customer_name'],
                'customer_contact' => $row['customer_contact'],
                'recipient_name' => $row['recipient_name'],
                'gift_message' => $row['gift_message'],
                'order_status' => $row['order_status'],
                'payment_status' => $row['payment_status'],
                'payment_method' => $row['payment_method'],
                'fulfillment_method' => $row['fulfillment_method'],
                'delivery_address' => $row['delivery_address'],
                'delivery_date' => $row['delivery_date'],
                'time_slot' => $row['time_slot'],
                'total_amount' => $row['total_amount'],
                'items' => [],
            ];
        }

        if ($row['order_item_id'] === null) {
            continue;
        }
        $itemId = (int) $row['order_item_id'];
        if (!isset($orders[$orderId]['items'][$itemId])) {
            $orders[$orderId]['items'][$itemId] = [
                'name' => $row['item_name_snapshot'],
                'quantity' => $row['item_quantity'],
                'ingredients' => [],
            ];
        }
        if ($row['material_name_snapshot'] !== null) {
            $orders[$orderId]['items'][$itemId]['ingredients'][] = [
                'name' => $row['material_name_snapshot'],
                'unit' => $row['unit_snapshot'],
                'quantity' => (float) $row['quantity_per_item'] * (float) $row['item_quantity'],
            ];
        }
    }

    foreach ($orders as &$order) {
        $order['items'] = array_values($order['items']);
    }
    unset($order);

    return array_values($orders);
}

$errors = [];
$pageTitle = 'Staff POS & Production Queue';
$signedInUser = current_user();
$actionMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('Invalid request token.');
    }

    $actionInput = $_POST['action'] ?? '';
    $action = is_string($actionInput) ? $actionInput : '';

    try {
        if ($action === 'walk_in_sale') {
            $bouquetQuantities = pos_parse_quantities($_POST['bouquet_qty'] ?? []);
            $materialQuantities = pos_parse_quantities($_POST['material_qty'] ?? []);
            $customerNameInput = $_POST['customer_name'] ?? '';
            $customerContactInput = $_POST['customer_contact'] ?? '';
            $cashInput = $_POST['cash_received'] ?? '';
            $customerName = is_string($customerNameInput) ? trim($customerNameInput) : '';
            $customerContact = is_string($customerContactInput) ? trim($customerContactInput) : '';
            $cashReceived = is_string($cashInput) ? trim($cashInput) : '';
            if ($customerName === '') {
                $customerName = 'Walk-in Customer';
            }
            if (strlen($customerName) > 120 || preg_match('//u', $customerName) !== 1) {
                throw new InvalidArgumentException('Customer name must be 120 characters or fewer.');
            }
            if ($customerContact !== '' && !preg_match('/^[0-9+().\-\s]{7,40}$/D', $customerContact)) {
                throw new InvalidArgumentException('Enter a valid contact number or leave it blank.');
            }

            $pdo->beginTransaction();
            [$bouquets, $materials, $recipes] = pos_load_catalog($pdo);
            [$items, $totalCents] = pos_build_sale(
                $bouquetQuantities,
                $materialQuantities,
                $bouquets,
                $materials,
                $recipes
            );
            $cashReceivedCents = pos_money_to_cents($cashReceived);
            if ($cashReceivedCents < $totalCents) {
                throw new InvalidArgumentException('Cash received is less than the sale total.');
            }

            $insertOrder = $pdo->prepare(
                'INSERT INTO orders
                    (reference_code, order_source, customer_name, customer_contact,
                     fulfillment_method, payment_method, payment_status, order_status,
                     subtotal, delivery_fee, total_amount, verified_by, created_by, notes)
                 VALUES
                    (:reference_code, :order_source, :customer_name, :customer_contact,
                     :fulfillment_method, :payment_method, :payment_status, :order_status,
                     :subtotal, 0.00, :total_amount, :verified_by, :created_by, :notes)'
            );

            $referenceCode = '';
            $orderId = false;
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $referenceCode = pos_generate_reference_code();
                try {
                    $insertOrder->execute([
                        'reference_code' => $referenceCode,
                        'order_source' => 'walk_in',
                        'customer_name' => $customerName,
                        'customer_contact' => $customerContact !== '' ? $customerContact : 'N/A',
                        'fulfillment_method' => 'pickup',
                        'payment_method' => 'cash',
                        'payment_status' => 'verified',
                        'order_status' => 'completed',
                        'subtotal' => pos_cents_to_decimal($totalCents),
                        'total_amount' => pos_cents_to_decimal($totalCents),
                        'verified_by' => (int) $signedInUser['id'],
                        'created_by' => (int) $signedInUser['id'],
                        'notes' => 'Cash received: ₱' . pos_cents_to_decimal($cashReceivedCents)
                            . '; change: ₱' . pos_cents_to_decimal($cashReceivedCents - $totalCents),
                    ]);
                    $orderId = (int) $pdo->lastInsertId();
                    break;
                } catch (PDOException $exception) {
                    $isDuplicateKey = isset($exception->errorInfo[1])
                        && (int) $exception->errorInfo[1] === 1062;
                    if (!$isDuplicateKey || $attempt === 9) {
                        throw $exception;
                    }
                }
            }
            if ($orderId === false) {
                throw new RuntimeException('Unable to generate a receipt reference. Please try again.');
            }

            $insertItem = $pdo->prepare(
                'INSERT INTO order_items
                    (order_id, bouquet_id, item_type, item_name_snapshot, quantity, unit_price, line_total)
                 VALUES
                    (:order_id, :bouquet_id, :item_type, :item_name, :quantity, :unit_price, :line_total)'
            );
            $insertIngredient = $pdo->prepare(
                'INSERT INTO order_item_ingredients
                    (order_item_id, raw_material_id, material_name_snapshot, unit_snapshot,
                     quantity_per_item, unit_cost_snapshot)
                 VALUES
                    (:order_item_id, :raw_material_id, :material_name, :unit,
                     :quantity, :unit_cost)'
            );

            foreach ($items as $item) {
                $insertItem->execute([
                    'order_id' => $orderId,
                    'bouquet_id' => $item['bouquet_id'],
                    'item_type' => $item['item_type'],
                    'item_name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => pos_cents_to_decimal($item['unit_price_cents']),
                    'line_total' => pos_cents_to_decimal($item['line_total_cents']),
                ]);
                $orderItemId = (int) $pdo->lastInsertId();

                foreach ($item['ingredients'] as $ingredient) {
                    $insertIngredient->execute([
                        'order_item_id' => $orderItemId,
                        'raw_material_id' => $ingredient['material_id'],
                        'material_name' => $ingredient['name'],
                        'unit' => $ingredient['unit'],
                        'quantity' => number_format($ingredient['quantity_per_item'], 2, '.', ''),
                        'unit_cost' => $ingredient['unit_cost'],
                    ]);
                }
            }

            deduct_order_inventory($pdo, $orderId);
            $pdo->commit();
            $_SESSION['pos_last_receipt'] = $referenceCode;
            redirect_to('pos/index.php?receipt=' . rawurlencode($referenceCode));
        }

        $orderIdInput = $_POST['order_id'] ?? '';
        if (!is_string($orderIdInput) || !ctype_digit($orderIdInput) || (int) $orderIdInput < 1) {
            throw new InvalidArgumentException('Choose a valid order.');
        }
        $orderId = (int) $orderIdInput;
        $pdo->beginTransaction();
        $orderLock = $pdo->prepare(
            'SELECT id, order_status, payment_status, payment_method, order_source,
                    fulfillment_method, stock_deducted_at
             FROM orders
             WHERE id = :id
             FOR UPDATE'
        );
        $orderLock->execute(['id' => $orderId]);
        $order = $orderLock->fetch();
        if ($order === false || $order['order_source'] !== 'online') {
            throw new RuntimeException('This online order could not be found.');
        }

        if ($action === 'verify_payment' || $action === 'confirm_cash_order') {
            $isProofReview = $action === 'verify_payment'
                && $order['payment_status'] === 'proof_submitted';
            $isCashPickup = $action === 'confirm_cash_order'
                && $order['payment_method'] === 'cash_on_pickup'
                && $order['payment_status'] === 'unpaid';
            if ($order['order_status'] !== 'pending' || (!$isProofReview && !$isCashPickup)) {
                throw new RuntimeException('This order is no longer waiting for confirmation.');
            }

            deduct_order_inventory($pdo, $orderId);
            if ($isProofReview) {
                $updateOrder = $pdo->prepare(
                    'UPDATE orders
                     SET payment_status = :payment_status, order_status = :order_status,
                         verified_by = :verified_by
                     WHERE id = :id'
                );
                $updateOrder->execute([
                    'payment_status' => 'verified',
                    'order_status' => 'confirmed',
                    'verified_by' => (int) $signedInUser['id'],
                    'id' => $orderId,
                ]);
                $actionMessage = 'Payment verified and order sent to production.';
            } else {
                $updateOrder = $pdo->prepare(
                    'UPDATE orders SET order_status = :order_status WHERE id = :id'
                );
                $updateOrder->execute([
                    'order_status' => 'confirmed',
                    'id' => $orderId,
                ]);
                $actionMessage = 'Cash-on-pickup order confirmed and sent to production.';
            }
        } elseif ($action === 'advance_order') {
            $nextStatusByCurrent = [
                'confirmed' => 'in_production',
                'in_production' => 'ready',
                'ready' => $order['fulfillment_method'] === 'delivery'
                    ? 'out_for_delivery'
                    : 'completed',
                'out_for_delivery' => 'completed',
            ];
            if (!isset($nextStatusByCurrent[$order['order_status']])) {
                throw new RuntimeException('This order cannot move to the next production stage.');
            }
            if ($order['payment_status'] !== 'verified' && $order['payment_method'] !== 'cash_on_pickup') {
                throw new RuntimeException('Verify payment before starting production.');
            }

            if ($order['stock_deducted_at'] === null) {
                deduct_order_inventory($pdo, $orderId);
            }
            $newStatus = $nextStatusByCurrent[$order['order_status']];
            if ($newStatus === 'completed' && $order['payment_method'] === 'cash_on_pickup') {
                $updateOrder = $pdo->prepare(
                    'UPDATE orders
                     SET order_status = :order_status, payment_status = :payment_status,
                         verified_by = :verified_by
                     WHERE id = :id'
                );
                $updateOrder->execute([
                    'order_status' => $newStatus,
                    'payment_status' => 'verified',
                    'verified_by' => (int) $signedInUser['id'],
                    'id' => $orderId,
                ]);
            } else {
                $updateOrder = $pdo->prepare(
                    'UPDATE orders SET order_status = :order_status WHERE id = :id'
                );
                $updateOrder->execute([
                    'order_status' => $newStatus,
                    'id' => $orderId,
                ]);
            }
            $actionMessage = 'Order moved to ' . (order_status_details()[$newStatus][0] ?? $newStatus) . '.';
        } else {
            throw new InvalidArgumentException('Choose a valid POS action.');
        }

        $pdo->commit();
        set_flash('success', $actionMessage);
        redirect_to('pos/index.php');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('POS action failed: ' . $exception->getMessage());
        $errors[] = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException
            ? $exception->getMessage()
            : 'The POS action could not be completed. Please try again.';
    }
}

[$bouquets, $materials, $recipes] = pos_load_catalog($pdo);
$looseMaterialsByCategory = [];
foreach ($materials as $material) {
    $looseMaterialsByCategory[$material['category']][] = $material;
}

$pendingOrders = pos_fetch_order_cards(
    $pdo,
    'o.order_source = :order_source
     AND o.order_status = :order_status
     AND (o.payment_status = :proof_submitted OR o.payment_method = :cash_on_pickup)',
    [
        'order_source' => 'online',
        'order_status' => 'pending',
        'proof_submitted' => 'proof_submitted',
        'cash_on_pickup' => 'cash_on_pickup',
    ]
);
$productionOrders = pos_fetch_order_cards(
    $pdo,
    'o.order_source = :order_source
     AND o.order_status IN (:confirmed, :in_production, :ready, :out_for_delivery)
     AND (o.payment_status = :verified OR o.payment_method = :cash_on_pickup)',
    [
        'order_source' => 'online',
        'confirmed' => 'confirmed',
        'in_production' => 'in_production',
        'ready' => 'ready',
        'out_for_delivery' => 'out_for_delivery',
        'verified' => 'verified',
        'cash_on_pickup' => 'cash_on_pickup',
    ]
);

$receipt = null;
$receiptInput = $_GET['receipt'] ?? '';
if (is_string($receiptInput)
    && preg_match('/^FLR-\d{4}-\d{4}$/D', $receiptInput)
    && hash_equals((string) ($_SESSION['pos_last_receipt'] ?? ''), $receiptInput)) {
    $receiptStatement = $pdo->prepare(
        'SELECT id, reference_code, customer_name, customer_contact, total_amount, notes, created_at
         FROM orders
         WHERE reference_code = :reference_code AND order_source = :order_source
         LIMIT 1'
    );
    $receiptStatement->execute([
        'reference_code' => $receiptInput,
        'order_source' => 'walk_in',
    ]);
    $receipt = $receiptStatement->fetch();
    if ($receipt !== false) {
        $receiptItems = $pdo->prepare(
            'SELECT item_name_snapshot, quantity, unit_price, line_total
             FROM order_items
             WHERE order_id = :order_id
             ORDER BY id'
        );
        $receiptItems->execute(['order_id' => (int) $receipt['id']]);
        $receipt['items'] = $receiptItems->fetchAll();
    } else {
        $receipt = null;
    }
}

require __DIR__ . '/../includes/header.php';
?>
<section class="section-heading print-hidden">
    <div>
        <p class="eyebrow mb-2">Staff workspace</p>
        <h1>Point of sale &amp; production</h1>
        <p class="section-description">Ring up walk-in sales and keep online bouquets moving through production.</p>
    </div>
</section>

<?php if ($errors !== []): ?>
    <div class="alert alert-danger print-hidden" role="alert">
        <ul class="mb-0">
            <?php foreach ($errors as $error): ?>
                <li><?= h($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($receipt !== null && is_array($receipt)): ?>
    <section class="pos-receipt mb-4">
        <div class="d-flex justify-content-between align-items-start gap-3">
            <div>
                <p class="eyebrow mb-1">Flower Shop</p>
                <h2 class="h4 mb-1">Walk-in receipt</h2>
                <div class="small text-secondary"><?= h(date('M j, Y g:i A', strtotime($receipt['created_at']))) ?></div>
            </div>
            <button type="button" class="btn btn-outline-flower print-hidden" onclick="window.print()">Print receipt</button>
        </div>
        <hr>
        <div class="row small g-2">
            <div class="col-sm-6"><strong>Reference:</strong> <?= h($receipt['reference_code']) ?></div>
            <div class="col-sm-6"><strong>Customer:</strong> <?= h($receipt['customer_name']) ?></div>
            <div class="col-sm-6"><strong>Contact:</strong> <?= h($receipt['customer_contact']) ?></div>
            <div class="col-sm-6"><strong>Payment:</strong> Cash</div>
        </div>
        <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-2">
                <thead><tr><th>Item</th><th class="text-end">Qty</th><th class="text-end">Price</th><th class="text-end">Total</th></tr></thead>
                <tbody>
                <?php foreach ($receipt['items'] as $item): ?>
                    <tr>
                        <td><?= h($item['item_name_snapshot']) ?></td>
                        <td class="text-end"><?= h((string) $item['quantity']) ?></td>
                        <td class="text-end">₱<?= h(number_format((float) $item['unit_price'], 2)) ?></td>
                        <td class="text-end">₱<?= h(number_format((float) $item['line_total'], 2)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="receipt-total">
            <span>Total paid</span>
            <strong>₱<?= h(number_format((float) $receipt['total_amount'], 2)) ?></strong>
        </div>
        <p class="small text-secondary mt-2 mb-0"><?= h((string) $receipt['notes']) ?></p>
    </section>
<?php endif; ?>

<div class="row g-4 align-items-start print-hidden">
    <section class="col-xl-5" aria-labelledby="walkInHeading">
        <div class="pos-panel">
            <div class="pos-panel-heading">
                <div>
                    <p class="eyebrow mb-1">Counter checkout</p>
                    <h2 id="walkInHeading">Walk-in sale</h2>
                </div>
                <span class="pos-panel-icon" aria-hidden="true">₱</span>
            </div>
            <form method="post" action="<?= h(app_url('pos/index.php')) ?>" id="posSaleForm">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="walk_in_sale">

                <h3 class="pos-subheading">Ready-made bouquets</h3>
                <?php $hasAvailableBouquet = false; ?>
                <?php foreach ($bouquets as $bouquetId => $bouquet): ?>
                    <?php $maxQuantity = pos_bouquet_max_quantity($recipes[$bouquetId] ?? []); ?>
                    <?php if ($maxQuantity < 1) { continue; } ?>
                    <?php $hasAvailableBouquet = true; ?>
                    <div class="pos-product-row">
                        <div>
                            <strong><?= h($bouquet['name']) ?></strong>
                            <small>₱<?= h(number_format((float) $bouquet['selling_price'], 2)) ?> · up to <?= $maxQuantity ?></small>
                        </div>
                        <input class="form-control pos-quantity" type="number" min="0" max="<?= $maxQuantity ?>"
                               step="1" value="0" name="bouquet_qty[<?= $bouquetId ?>]"
                               data-price="<?= h((string) $bouquet['selling_price']) ?>"
                               aria-label="<?= h($bouquet['name']) ?> quantity">
                    </div>
                <?php endforeach; ?>
                <?php if (!$hasAvailableBouquet): ?>
                    <p class="small text-secondary">No ready-made bouquet recipes have stock available.</p>
                <?php endif; ?>

                <h3 class="pos-subheading mt-4">Loose stems &amp; materials</h3>
                <?php if ($materials === []): ?>
                    <p class="small text-secondary">No active inventory items are available.</p>
                <?php else: ?>
                    <?php foreach ($looseMaterialsByCategory as $category => $categoryMaterials): ?>
                        <p class="pos-category-label"><?= h(ucfirst($category)) ?></p>
                        <?php foreach ($categoryMaterials as $material): ?>
                            <?php $maxQuantity = (int) floor((float) $material['available_stock_qty']); ?>
                            <div class="pos-product-row">
                                <div>
                                    <strong><?= h($material['name']) ?></strong>
                                    <small>₱<?= h(number_format((float) $material['default_unit_price'], 2)) ?>/<?= h($material['unit']) ?> · <?= $maxQuantity ?> available</small>
                                </div>
                                <input class="form-control pos-quantity" type="number" min="0" max="<?= $maxQuantity ?>"
                                       step="1" value="0" name="material_qty[<?= (int) $material['id'] ?>]"
                                       data-price="<?= h((string) $material['default_unit_price']) ?>"
                                       aria-label="<?= h($material['name']) ?> quantity"
                                       <?= $maxQuantity < 1 ? 'disabled' : '' ?>>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                <?php endif; ?>

                <div class="row g-3 mt-2">
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="walk-in-customer">Customer name (optional)</label>
                        <input class="form-control" id="walk-in-customer" name="customer_name" maxlength="120">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small fw-semibold" for="walk-in-contact">Contact (optional)</label>
                        <input class="form-control" id="walk-in-contact" name="customer_contact"
                               maxlength="40" autocomplete="tel">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="cash-received">Cash received (₱)</label>
                        <input class="form-control" id="cash-received" name="cash_received"
                               type="number" min="0" step="0.01" inputmode="decimal" required>
                    </div>
                </div>
                <div class="pos-total-row mt-3">
                    <span>Sale total</span>
                    <strong id="pos-total">₱0.00</strong>
                </div>
                <div class="small text-secondary text-end mt-1" id="pos-change">Change: ₱0.00</div>
                <button class="btn btn-flower w-100 mt-3" type="submit">Complete sale &amp; print receipt</button>
                <p class="small text-secondary mt-2 mb-0">Prices and stock are rechecked from the database before payment is saved.</p>
            </form>
        </div>
    </section>

    <section class="col-xl-7" aria-labelledby="queueHeading">
        <div class="pos-panel">
            <div class="pos-panel-heading">
                <div>
                    <p class="eyebrow mb-1">Online orders</p>
                    <h2 id="queueHeading">Florist production queue</h2>
                </div>
                <span class="badge rounded-pill text-bg-light"><?= count($productionOrders) ?> active</span>
            </div>

            <?php if ($pendingOrders !== []): ?>
                <div class="queue-review-section mb-4">
                    <h3 class="pos-subheading">Needs confirmation <span class="badge text-bg-warning"><?= count($pendingOrders) ?></span></h3>
                    <p class="small text-secondary">Review e-wallet proof before confirming payment. Confirmation reserves FIFO stock atomically.</p>
                    <?php foreach ($pendingOrders as $order): ?>
                        <article class="queue-review-card">
                            <div class="d-flex justify-content-between gap-2">
                                <div>
                                    <strong><?= h($order['reference_code']) ?></strong>
                                    <div class="small"><?= h($order['customer_name']) ?> · <?= h(ucfirst(str_replace('_', ' ', $order['payment_method']))) ?></div>
                                </div>
                                <strong>₱<?= h(number_format((float) $order['total_amount'], 2)) ?></strong>
                            </div>
                            <ul class="small mt-2 mb-2">
                                <?php foreach ($order['items'] as $item): ?>
                                    <li><?= h($item['name']) ?> × <?= h((string) $item['quantity']) ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($order['payment_status'] === 'proof_submitted'): ?>
                                <a class="btn btn-sm btn-outline-flower mb-2" target="_blank" rel="noopener"
                                   href="<?= h(app_url('pos/payment_proof.php?order_id=' . $order['id'])) ?>">
                                    View payment proof
                                </a>
                            <?php else: ?>
                                <span class="badge text-bg-light border mb-2">Cash on pickup</span>
                            <?php endif; ?>
                            <form method="post" action="<?= h(app_url('pos/index.php')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
                                <input type="hidden" name="action"
                                       value="<?= $order['payment_status'] === 'proof_submitted' ? 'verify_payment' : 'confirm_cash_order' ?>">
                                <button class="btn btn-sm btn-flower" type="submit">
                                    <?= $order['payment_status'] === 'proof_submitted'
                                        ? 'Verify payment & confirm'
                                        : 'Confirm cash-on-pickup order' ?>
                                </button>
                            </form>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($productionOrders === []): ?>
                <div class="empty-state py-4">
                    <span aria-hidden="true">♡</span>
                    <p class="mb-0">No confirmed orders are waiting in production.</p>
                </div>
            <?php else: ?>
                <div class="d-flex flex-column gap-3">
                    <?php foreach ($productionOrders as $order): ?>
                        <?php
                        $statusDetails = order_status_details();
                        $currentStatus = $statusDetails[$order['order_status']][0] ?? 'Order in progress';
                        $nextStatus = match ($order['order_status']) {
                            'confirmed' => 'in_production',
                            'in_production' => 'ready',
                            'ready' => $order['fulfillment_method'] === 'delivery'
                                ? 'out_for_delivery'
                                : 'completed',
                            'out_for_delivery' => 'completed',
                            default => '',
                        };
                        $nextStatusLabel = $nextStatus !== ''
                            ? ($statusDetails[$nextStatus][0] ?? 'Update')
                            : '';
                        ?>
                        <article class="queue-order-card">
                            <div class="d-flex flex-column flex-md-row justify-content-between gap-2">
                                <div>
                                    <p class="small text-secondary mb-1"><?= h($order['reference_code']) ?></p>
                                    <h3 class="h5 mb-1"><?= h($order['customer_name']) ?></h3>
                                    <span class="badge text-bg-success"><?= h($currentStatus) ?></span>
                                    <span class="badge text-bg-light border"><?= h(ucfirst($order['payment_status'])) ?></span>
                                </div>
                                <div class="small text-md-end text-secondary">
                                    <?php if ($order['delivery_date'] !== null && $order['time_slot'] !== null): ?>
                                        <strong class="d-block text-body">
                                            <?= h(date('M j, Y', strtotime($order['delivery_date']))) ?> · <?= h(ucfirst($order['time_slot'])) ?>
                                        </strong>
                                    <?php else: ?>
                                        <strong class="d-block text-body">Schedule not specified</strong>
                                    <?php endif; ?>
                                    <?= h(ucfirst($order['fulfillment_method'])) ?>
                                </div>
                            </div>
                            <?php if ($order['fulfillment_method'] === 'delivery' && $order['delivery_address'] !== null): ?>
                                <p class="small text-secondary mt-2 mb-0">Deliver to: <?= h($order['delivery_address']) ?></p>
                            <?php endif; ?>
                            <div class="assembly-recipe mt-3">
                                <strong class="small">Assembly recipe</strong>
                                <?php foreach ($order['items'] as $item): ?>
                                    <div class="small mt-2">
                                        <strong><?= h($item['name']) ?> × <?= h((string) $item['quantity']) ?></strong>
                                        <?php if ($item['ingredients'] !== []): ?>
                                            <ul class="mb-0 mt-1">
                                                <?php foreach ($item['ingredients'] as $ingredient): ?>
                                                    <li><?= h($ingredient['name']) ?> — <?= h(rtrim(rtrim(number_format($ingredient['quantity'], 2, '.', ''), '0'), '.')) ?> <?= h($ingredient['unit']) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($order['gift_message'] !== null && $order['gift_message'] !== ''): ?>
                                <div class="gift-message-note mt-3">
                                    <strong class="small">Gift card message</strong>
                                    <p class="small mb-0"><?= nl2br(h($order['gift_message'])) ?></p>
                                </div>
                            <?php endif; ?>
                            <?php if ($nextStatus !== ''): ?>
                                <form method="post" action="<?= h(app_url('pos/index.php')) ?>" class="mt-3">
                                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="advance_order">
                                    <input type="hidden" name="order_id" value="<?= $order['id'] ?>">
                                    <button class="btn btn-sm btn-outline-flower" type="submit">
                                        <?= h($nextStatusLabel === 'Completed'
                                            ? ($order['fulfillment_method'] === 'delivery' ? 'Mark delivered' : 'Complete pickup')
                                            : ($nextStatus === 'in_production' ? 'Start assembling' : $nextStatusLabel)) ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<script>
(() => {
    const form = document.getElementById('posSaleForm');
    if (!form) return;
    const totalDisplay = document.getElementById('pos-total');
    const cashInput = document.getElementById('cash-received');
    const changeDisplay = document.getElementById('pos-change');
    let totalCents = 0;

    const formatPeso = (amount) => new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP'
    }).format(amount);

    const updateSaleTotal = () => {
        totalCents = 0;
        form.querySelectorAll('.pos-quantity').forEach((input) => {
            const quantity = Math.min(Number(input.max || 0), Math.max(0, Number(input.value || 0)));
            if (quantity !== Number(input.value || 0)) input.value = String(quantity);
            totalCents += Math.round(Number(input.dataset.price || 0) * 100) * quantity;
        });
        totalDisplay.textContent = formatPeso(totalCents / 100);
        updateChange();
    };

    const updateChange = () => {
        const received = Math.round(Number(cashInput.value || 0) * 100);
        changeDisplay.textContent = `Change: ${formatPeso(Math.max(0, received - totalCents) / 100)}`;
    };

    form.querySelectorAll('.pos-quantity').forEach((input) => {
        input.addEventListener('input', updateSaleTotal);
        input.addEventListener('change', updateSaleTotal);
    });
    cashInput.addEventListener('input', updateChange);
    updateSaleTotal();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
