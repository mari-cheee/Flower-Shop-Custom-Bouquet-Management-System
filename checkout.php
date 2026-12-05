<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/order_rules.php';
require_once __DIR__ . '/config/database.php';

const MAX_PAYMENT_PROOF_BYTES = 5242880;

function posted_string(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

function valid_text_length(string $value, int $maximum): bool
{
    if (preg_match('//u', $value) !== 1) {
        return false;
    }

    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8') <= $maximum;
    }

    preg_match_all('/./us', $value, $characters);

    return count($characters[0]) <= $maximum;
}

function text_length(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    preg_match_all('/./us', $value, $characters);

    return count($characters[0]);
}

function parse_quantity_map($input): array
{
    if (!is_array($input)) {
        return [];
    }

    $quantities = [];
    foreach ($input as $id => $quantity) {
        if (!is_scalar($id) || !ctype_digit((string) $id) || (int) $id < 1) {
            throw new InvalidArgumentException('Invalid item selection.');
        }

        if (!is_scalar($quantity) || !preg_match('/^\d{1,4}$/', (string) $quantity)) {
            throw new InvalidArgumentException('Enter whole-number quantities only.');
        }

        $quantity = (int) $quantity;
        if ($quantity > 0) {
            $quantities[(int) $id] = $quantity;
        }
    }

    return $quantities;
}

function money_to_cents(string $amount): int
{
    return (int) round((float) $amount * 100);
}

function cents_to_decimal(int $amount): string
{
    return number_format($amount / 100, 2, '.', '');
}

function upload_payment_proof(): string
{
    if (!isset($_FILES['payment_proof']) || !is_array($_FILES['payment_proof'])) {
        throw new RuntimeException('Upload a payment screenshot to continue.');
    }

    $file = $_FILES['payment_proof'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The payment screenshot could not be uploaded.');
    }

    if (!isset($file['tmp_name'], $file['name'], $file['size'])
        || !is_string($file['tmp_name'])
        || !is_string($file['name'])
        || !is_numeric($file['size'])
        || (int) $file['size'] < 1
        || (int) $file['size'] > MAX_PAYMENT_PROOF_BYTES
        || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Choose a JPG or PNG screenshot up to 5 MB.');
    }

    $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, ['jpg', 'jpeg', 'png'], true)) {
        throw new RuntimeException('Only JPG and PNG payment screenshots are accepted.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($file['tmp_name']);
    $allowedTypes = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];
    if (!is_string($mimeType) || $mimeType !== $allowedTypes[$extension]) {
        throw new RuntimeException('The uploaded file does not match its image extension.');
    }

    $uploadDirectory = __DIR__ . '/uploads';
    if (!is_dir($uploadDirectory) || !is_writable($uploadDirectory)) {
        throw new RuntimeException('The payment upload directory is unavailable.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    if (!move_uploaded_file($file['tmp_name'], $uploadDirectory . '/' . $filename)) {
        throw new RuntimeException('The payment screenshot could not be saved.');
    }

    return 'uploads/' . $filename;
}

function generate_reference_code(): string
{
    return sprintf('FLR-%s-%04d', date('Y'), random_int(0, 9999));
}

$errors = [];
$savedUpload = null;
$pageTitle = 'Checkout';
$placedReference = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && !csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid request token.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && (current_user() === null || (current_user()['role'] ?? '') !== 'customer')) {
    $_SESSION['pending_order_selection'] = [
        'bouquet_qty' => is_array($_POST['bouquet_qty'] ?? null) ? $_POST['bouquet_qty'] : [],
        'flower_qty' => is_array($_POST['flower_qty'] ?? null) ? $_POST['flower_qty'] : [],
        'filler_qty' => is_array($_POST['filler_qty'] ?? null) ? $_POST['filler_qty'] : [],
        'wrapper_id' => is_scalar($_POST['wrapper_id'] ?? null) ? (string) $_POST['wrapper_id'] : '',
        'ribbon_id' => is_scalar($_POST['ribbon_id'] ?? null) ? (string) $_POST['ribbon_id'] : '',
        'custom_enabled' => ($_POST['custom_enabled'] ?? '') === '1' ? '1' : '',
    ];
    set_flash('info', 'Create an account or sign in before placing your order. Your selections are saved.');
    redirect_to('customer_login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['placed'] ?? '') === '1') {
    $placedReference = $_SESSION['new_order_reference'] ?? null;
    unset($_SESSION['new_order_reference']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Reload the page and submit your order again.';
    }

    $customerName = posted_string('customer_name');
    $customerContact = posted_string('customer_contact');
    $recipientName = posted_string('recipient_name');
    $fulfillmentMethod = posted_string('fulfillment_method');
    $deliveryAddress = posted_string('delivery_address');
    $deliveryDate = posted_string('delivery_date');
    $timeSlot = posted_string('time_slot');
    $giftMessage = posted_string('gift_message');
    $paymentMethod = posted_string('payment_method');

    if (!valid_text_length($customerName, 120) || text_length($customerName) < 2) {
        $errors[] = 'Enter your name (2 to 120 characters).';
    }
    if (!preg_match('/^[0-9+().\-\s]{7,40}$/D', $customerContact)) {
        $errors[] = 'Enter a valid contact number.';
    }
    if (!valid_text_length($recipientName, 120) || text_length($recipientName) < 2) {
        $errors[] = 'Enter a recipient name (2 to 120 characters).';
    }
    if (!in_array($fulfillmentMethod, ['delivery', 'pickup'], true)) {
        $errors[] = 'Choose delivery or pickup.';
    }
    if ($fulfillmentMethod === 'delivery'
        && ($deliveryAddress === '' || !valid_text_length($deliveryAddress, 500))) {
        $errors[] = 'Enter a delivery address (up to 500 characters).';
    }
    if (!valid_text_length($giftMessage, 1000)) {
        $errors[] = 'The gift message must be 1,000 characters or fewer.';
    }
    if (!in_array($timeSlot, ['morning', 'afternoon', 'evening'], true)) {
        $errors[] = 'Choose a valid delivery or pickup time slot.';
    }
    if (!in_array($paymentMethod, ['cash_on_pickup', 'gcash', 'maya'], true)) {
        $errors[] = 'Choose a valid payment method.';
    }
    if ($paymentMethod === 'cash_on_pickup' && $fulfillmentMethod !== 'pickup') {
        $errors[] = 'Cash on Pickup is available for pickup orders only.';
    }

    $dateBounds = booking_date_bounds($pdo);
    if (!booking_date_is_valid($deliveryDate, $dateBounds)) {
        $errors[] = 'Choose a date from today through the next 30 days.';
    }

    try {
        $bouquetQuantities = parse_quantity_map($_POST['bouquet_qty'] ?? []);
        $flowerQuantities = parse_quantity_map($_POST['flower_qty'] ?? []);
        $fillerQuantities = parse_quantity_map($_POST['filler_qty'] ?? []);
    } catch (InvalidArgumentException $exception) {
        $bouquetQuantities = [];
        $flowerQuantities = [];
        $fillerQuantities = [];
        $errors[] = $exception->getMessage();
    }

    $customEnabled = ($_POST['custom_enabled'] ?? '') === '1';
    $wrapperIdInput = posted_string('wrapper_id');
    $ribbonIdInput = posted_string('ribbon_id');
    $customIngredients = [];
    $orderItems = [];
    $requiredStock = [];
    $subtotalCents = 0;

    $allMaterialStatement = $pdo->query(
        'SELECT id, name, category, unit, stock_qty, default_unit_price
         FROM raw_materials
         WHERE is_active = 1'
    );
    $materials = [];
    foreach ($allMaterialStatement->fetchAll() as $material) {
        $materials[(int) $material['id']] = $material;
    }

    $addRequiredStock = static function (int $materialId, float $quantity) use (&$requiredStock): void {
        $requiredStock[$materialId] = ($requiredStock[$materialId] ?? 0.0) + $quantity;
    };

    if ($bouquetQuantities !== []) {
        $bouquetStatement = $pdo->query(
            'SELECT id, name, selling_price
             FROM bouquets
             WHERE is_active = 1'
        );
        $availableBouquets = [];
        foreach ($bouquetStatement->fetchAll() as $bouquet) {
            $availableBouquets[(int) $bouquet['id']] = $bouquet;
        }

        $recipeStatement = $pdo->query(
            'SELECT bi.bouquet_id, bi.raw_material_id, bi.quantity_per_bouquet,
                    rm.name, rm.unit, rm.default_unit_price, rm.stock_qty, rm.is_active
             FROM bouquet_ingredients AS bi
             JOIN raw_materials AS rm ON rm.id = bi.raw_material_id'
        );
        $recipes = [];
        foreach ($recipeStatement->fetchAll() as $ingredient) {
            $recipes[(int) $ingredient['bouquet_id']][] = $ingredient;
        }

        foreach ($bouquetQuantities as $bouquetId => $quantity) {
            if (!isset($availableBouquets[$bouquetId]) || empty($recipes[$bouquetId])) {
                $errors[] = 'One of the selected bouquets is no longer available.';
                continue;
            }

            $bouquet = $availableBouquets[$bouquetId];
            $ingredients = $recipes[$bouquetId];
            $availableQuantity = PHP_INT_MAX;
            foreach ($ingredients as $ingredient) {
                $materialId = (int) $ingredient['raw_material_id'];
                if (!(bool) $ingredient['is_active']
                    || (float) $ingredient['quantity_per_bouquet'] <= 0
                    || (float) $ingredient['stock_qty'] <= 0) {
                    $availableQuantity = 0;
                    break;
                }
                $availableQuantity = min(
                    $availableQuantity,
                    (int) floor((float) $ingredient['stock_qty'] / (float) $ingredient['quantity_per_bouquet'])
                );
            }
            if ($quantity > $availableQuantity) {
                $errors[] = 'The selected quantity of ' . $bouquet['name'] . ' exceeds available stock.';
                continue;
            }

            $ingredientSnapshots = [];
            foreach ($ingredients as $ingredient) {
                $materialId = (int) $ingredient['raw_material_id'];
                $perBouquet = (float) $ingredient['quantity_per_bouquet'];
                $ingredientSnapshots[] = [
                    'material_id' => $materialId,
                    'name' => $ingredient['name'],
                    'unit' => $ingredient['unit'],
                    'quantity' => $perBouquet,
                    'unit_cost' => $ingredient['default_unit_price'],
                ];
                $addRequiredStock($materialId, $perBouquet * $quantity);
            }

            $unitPriceCents = money_to_cents((string) $bouquet['selling_price']);
            $lineTotalCents = $unitPriceCents * $quantity;
            $subtotalCents += $lineTotalCents;
            $orderItems[] = [
                'bouquet_id' => $bouquetId,
                'type' => 'ready_made',
                'name' => $bouquet['name'],
                'quantity' => $quantity,
                'unit_price_cents' => $unitPriceCents,
                'line_total_cents' => $lineTotalCents,
                'ingredients' => $ingredientSnapshots,
            ];
        }
    }

    if ($customEnabled) {
        if (!ctype_digit($wrapperIdInput) || !ctype_digit($ribbonIdInput)) {
            $errors[] = 'Choose one in-stock wrapper and one in-stock ribbon.';
        } else {
            $wrapperId = (int) $wrapperIdInput;
            $ribbonId = (int) $ribbonIdInput;
            if (!isset($materials[$wrapperId]) || $materials[$wrapperId]['category'] !== 'wrapper'
                || !isset($materials[$ribbonId]) || $materials[$ribbonId]['category'] !== 'ribbon') {
                $errors[] = 'The selected wrapper or ribbon is no longer available.';
            } else {
                $customIngredients[$wrapperId] = 1;
                $customIngredients[$ribbonId] = 1;
            }
        }

        foreach ([[$flowerQuantities, 'flower'], [$fillerQuantities, 'filler']] as [$quantityMap, $category]) {
            foreach ($quantityMap as $materialId => $quantity) {
                if (!isset($materials[$materialId]) || $materials[$materialId]['category'] !== $category) {
                    $errors[] = 'One of the selected flower or filler items is no longer available.';
                    continue;
                }
                $customIngredients[$materialId] = ($customIngredients[$materialId] ?? 0) + $quantity;
            }
        }

        $hasMainFlowers = false;
        foreach ($customIngredients as $materialId => $quantity) {
            if (($materials[$materialId]['category'] ?? '') === 'flower') {
                $hasMainFlowers = true;
            }
            $addRequiredStock($materialId, (float) $quantity);
        }
        if (!$hasMainFlowers) {
            $errors[] = 'Choose at least one main flower for your custom bouquet.';
        }

        if ($customIngredients !== []) {
            $ingredientSnapshots = [];
            $customPriceCents = 0;
            foreach ($customIngredients as $materialId => $quantity) {
                if (!isset($materials[$materialId])) {
                    continue;
                }
                $material = $materials[$materialId];
                $unitPriceCents = money_to_cents((string) $material['default_unit_price']);
                $customPriceCents += $unitPriceCents * $quantity;
                $ingredientSnapshots[] = [
                    'material_id' => $materialId,
                    'name' => $material['name'],
                    'unit' => $material['unit'],
                    'quantity' => (float) $quantity,
                    'unit_cost' => $material['default_unit_price'],
                ];
            }
            $subtotalCents += $customPriceCents;
            $orderItems[] = [
                'bouquet_id' => null,
                'type' => 'custom',
                'name' => 'Custom Bouquet',
                'quantity' => 1,
                'unit_price_cents' => $customPriceCents,
                'line_total_cents' => $customPriceCents,
                'ingredients' => $ingredientSnapshots,
            ];
        }
    }

    if ($orderItems === []) {
        $errors[] = 'Select at least one ready-made bouquet or build a custom bouquet.';
    }

    foreach ($requiredStock as $materialId => $quantity) {
        if (!isset($materials[$materialId]) || (float) $materials[$materialId]['stock_qty'] < $quantity) {
            $materialName = $materials[$materialId]['name'] ?? 'A selected material';
            $errors[] = $materialName . ' does not have enough stock for this order.';
        }
    }

    if ($errors === []) {
        try {
            if ($paymentMethod !== 'cash_on_pickup') {
                $savedUpload = upload_payment_proof();
            }

            $pdo->beginTransaction();

            $slotLock = $pdo->prepare(
                "SELECT id
                 FROM orders
                 WHERE delivery_date = :delivery_date
                   AND time_slot = :time_slot
                   AND order_status <> 'cancelled'
                 FOR UPDATE"
            );
            $slotLock->execute([
                'delivery_date' => $deliveryDate,
                'time_slot' => $timeSlot,
            ]);
            if (count($slotLock->fetchAll()) >= ORDER_SLOT_CAPACITY) {
                throw new RuntimeException('That time slot has just filled. Choose another date or time.');
            }

            ksort($requiredStock);
            $stockLock = $pdo->prepare(
                'SELECT stock_qty
                 FROM raw_materials
                 WHERE id = :id AND is_active = 1
                 FOR UPDATE'
            );
            foreach ($requiredStock as $materialId => $quantity) {
                $stockLock->execute(['id' => $materialId]);
                $currentStock = $stockLock->fetchColumn();
                if ($currentStock === false || (float) $currentStock < $quantity) {
                    $name = $materials[$materialId]['name'] ?? 'A selected material';
                    throw new RuntimeException($name . ' stock changed while you were checking out. Review your selection.');
                }
            }

            $referenceCode = '';
            $orderId = false;
            $insertOrder = $pdo->prepare(
                'INSERT INTO orders
                        (reference_code, order_source, customer_name, customer_contact, customer_user_id, recipient_name,
                     fulfillment_method, delivery_address, delivery_date, time_slot, gift_message,
                     payment_method, payment_status, payment_proof_path, order_status,
                     subtotal, delivery_fee, total_amount)
                 VALUES
                        (:reference_code, :order_source, :customer_name, :customer_contact, :customer_user_id, :recipient_name,
                     :fulfillment_method, :delivery_address, :delivery_date, :time_slot, :gift_message,
                     :payment_method, :payment_status, :payment_proof_path, :order_status,
                     :subtotal, 0.00, :total_amount)'
            );

            for ($attempt = 0; $attempt < 10; $attempt++) {
                $referenceCode = generate_reference_code();
                try {
                    $insertOrder->execute([
                        'reference_code' => $referenceCode,
                        'order_source' => 'online',
                        'customer_name' => $customerName,
                        'customer_contact' => $customerContact,
                        'customer_user_id' => (int) current_user()['id'],
                        'recipient_name' => $recipientName !== '' ? $recipientName : null,
                        'fulfillment_method' => $fulfillmentMethod,
                        'delivery_address' => $fulfillmentMethod === 'delivery' ? $deliveryAddress : null,
                        'delivery_date' => $deliveryDate,
                        'time_slot' => $timeSlot,
                        'gift_message' => $giftMessage !== '' ? $giftMessage : null,
                        'payment_method' => $paymentMethod,
                        'payment_status' => $savedUpload !== null ? 'proof_submitted' : 'unpaid',
                        'payment_proof_path' => $savedUpload,
                        'order_status' => 'pending',
                        'subtotal' => cents_to_decimal($subtotalCents),
                        'total_amount' => cents_to_decimal($subtotalCents),
                    ]);
                    $orderId = (int) $pdo->lastInsertId();
                    break;
                } catch (PDOException $exception) {
                    $isDuplicateKey = isset($exception->errorInfo[1]) && (int) $exception->errorInfo[1] === 1062;
                    if (!$isDuplicateKey || $attempt === 9) {
                        throw $exception;
                    }
                }
            }

            if ($orderId === false) {
                throw new RuntimeException('Unable to generate an order reference. Please try again.');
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

            foreach ($orderItems as $item) {
                $insertItem->execute([
                    'order_id' => $orderId,
                    'bouquet_id' => $item['bouquet_id'],
                    'item_type' => $item['type'],
                    'item_name' => $item['name'],
                    'quantity' => $item['quantity'],
                    'unit_price' => cents_to_decimal($item['unit_price_cents']),
                    'line_total' => cents_to_decimal($item['line_total_cents']),
                ]);
                $orderItemId = (int) $pdo->lastInsertId();

                foreach ($item['ingredients'] as $ingredient) {
                    $insertIngredient->execute([
                        'order_item_id' => $orderItemId,
                        'raw_material_id' => $ingredient['material_id'],
                        'material_name' => $ingredient['name'],
                        'unit' => $ingredient['unit'],
                        'quantity' => $ingredient['quantity'],
                        'unit_cost' => $ingredient['unit_cost'],
                    ]);
                }
            }

            $pdo->commit();
            $_SESSION['new_order_reference'] = $referenceCode;
            redirect_to('checkout.php?placed=1');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($savedUpload !== null) {
                $uploadPath = __DIR__ . '/' . $savedUpload;
                if (is_file($uploadPath)) {
                    unlink($uploadPath);
                }
                $savedUpload = null;
            }
            error_log('Checkout failed: ' . $exception->getMessage());
            $errors[] = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'We could not place your order. Please try again.';
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<?php if ($placedReference !== null && is_string($placedReference)): ?>
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-body p-4 p-md-5 text-center">
                    <h1 class="h2">Your order is received</h1>
                    <p class="text-secondary">Keep this reference code to check your order status.</p>
                    <p class="display-6 fw-bold text-success"><?= h($placedReference) ?></p>
                    <a class="btn btn-flower" href="<?= h(app_url('track_order.php')) ?>">Track your order</a>
                    <a class="btn btn-outline-secondary ms-2" href="<?= h(app_url()) ?>">Continue shopping</a>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <h1 class="h3 mb-3">Checkout</h1>
            <?php foreach ($errors as $error): ?>
                <div class="alert alert-danger" role="alert"><?= h($error) ?></div>
            <?php endforeach; ?>
            <div class="card">
                <div class="card-body">
                    <p class="mb-0">Return to the <a href="<?= h(app_url()) ?>">bouquet builder</a>, review your selections, and submit again.</p>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
