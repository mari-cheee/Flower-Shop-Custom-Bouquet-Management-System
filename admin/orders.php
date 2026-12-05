<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/inventory_deduction.php';
require_once __DIR__ . '/../includes/order_statuses.php';
require_auth(['admin']);
require_once __DIR__ . '/../config/database.php';

$statusDetails = order_status_details();
$statusLabels = [];
foreach ($statusDetails as $status => $details) {
    $statusLabels[$status] = $details[0];
}
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('Invalid request token.');
    }

    $orderIdInput = $_POST['order_id'] ?? '';
    $newStatus = $_POST['order_status'] ?? '';
    if (!is_string($orderIdInput) || !ctype_digit($orderIdInput) || (int) $orderIdInput < 1
        || !is_string($newStatus) || !array_key_exists($newStatus, $statusLabels)) {
        $errorMessage = 'Choose a valid order and status.';
    } else {
        try {
            $pdo->beginTransaction();
            $orderLock = $pdo->prepare(
                'SELECT id, order_status, payment_status, payment_method,
                        fulfillment_method, stock_deducted_at
                 FROM orders
                 WHERE id = :id AND order_source = :order_source
                 FOR UPDATE'
            );
            $orderLock->execute([
                'id' => (int) $orderIdInput,
                'order_source' => 'online',
            ]);
            $order = $orderLock->fetch();
            if ($order === false) {
                throw new RuntimeException('That online order could not be found.');
            }

            if ($newStatus === $order['order_status']) {
                $pdo->commit();
                set_flash('info', 'Order status is unchanged.');
                redirect_to('admin/orders.php');
            }

            $nextStatuses = [
                'pending' => ['confirmed', 'cancelled'],
                'confirmed' => ['in_production'],
                'in_production' => ['ready'],
                'ready' => [$order['fulfillment_method'] === 'delivery' ? 'out_for_delivery' : 'completed'],
                'out_for_delivery' => ['completed'],
            ];
            if (!in_array($newStatus, $nextStatuses[$order['order_status']] ?? [], true)) {
                throw new RuntimeException('Choose the next valid stage for this order.');
            }

            if ($newStatus !== 'cancelled') {
                if ($order['payment_status'] !== 'verified' && $order['payment_method'] !== 'cash_on_pickup') {
                    throw new RuntimeException('Verify the payment in the POS before advancing this order.');
                }
                if ($order['stock_deducted_at'] === null) {
                    deduct_order_inventory($pdo, (int) $orderIdInput);
                }
            }

            if ($newStatus === 'completed' && $order['payment_method'] === 'cash_on_pickup') {
                $update = $pdo->prepare(
                    'UPDATE orders
                     SET order_status = :order_status, payment_status = :payment_status,
                         verified_by = :verified_by
                     WHERE id = :id'
                );
                $update->execute([
                    'order_status' => $newStatus,
                    'payment_status' => 'verified',
                    'verified_by' => (int) current_user()['id'],
                    'id' => (int) $orderIdInput,
                ]);
            } else {
                $update = $pdo->prepare(
                    'UPDATE orders SET order_status = :order_status WHERE id = :id'
                );
                $update->execute([
                    'order_status' => $newStatus,
                    'id' => (int) $orderIdInput,
                ]);
            }
            $pdo->commit();
            set_flash('success', 'Order status updated.');
            redirect_to('admin/orders.php');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Admin order status update failed: ' . $exception->getMessage());
            $errorMessage = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'The order status could not be updated. Please try again.';
        }
    }
}

$statement = $pdo->prepare(
    'SELECT o.id, o.reference_code, o.customer_name, o.customer_contact,
            o.recipient_name, o.order_status, o.payment_status, o.payment_method,
            o.fulfillment_method, o.delivery_address, o.delivery_date, o.time_slot,
            o.total_amount, o.created_at, oi.item_name_snapshot, oi.quantity
     FROM orders AS o
     LEFT JOIN order_items AS oi ON oi.order_id = o.id
     WHERE o.order_source = :order_source
     ORDER BY o.created_at DESC, o.id DESC
     LIMIT 500'
);
$statement->execute(['order_source' => 'online']);
$orders = [];

foreach ($statement->fetchAll() as $row) {
    $orderId = (int) $row['id'];
    if (!isset($orders[$orderId])) {
        $orders[$orderId] = [
            'reference_code' => $row['reference_code'],
            'customer_name' => $row['customer_name'],
            'customer_contact' => $row['customer_contact'],
            'recipient_name' => $row['recipient_name'],
            'order_status' => $row['order_status'],
            'payment_status' => $row['payment_status'],
            'payment_method' => $row['payment_method'],
            'fulfillment_method' => $row['fulfillment_method'],
            'delivery_address' => $row['delivery_address'],
            'delivery_date' => $row['delivery_date'],
            'time_slot' => $row['time_slot'],
            'total_amount' => $row['total_amount'],
            'created_at' => $row['created_at'],
            'items' => [],
        ];
    }
    if ($row['item_name_snapshot'] !== null) {
        $orders[$orderId]['items'][] = [
            'name' => $row['item_name_snapshot'],
            'quantity' => $row['quantity'],
        ];
    }
}

$pageTitle = 'Manage Orders';
require __DIR__ . '/../includes/header.php';
?>
<section class="section-heading">
    <div>
        <p class="eyebrow mb-2">Store administration</p>
        <h1>Online orders</h1>
        <p class="section-description">Review customer orders and update their status for customer tracking.</p>
    </div>
    <a class="btn btn-outline-flower" href="<?= h(app_url('index.php')) ?>">View storefront</a>
</section>

<?php if ($errorMessage !== ''): ?>
    <div class="alert alert-danger" role="alert"><?= h($errorMessage) ?></div>
<?php endif; ?>

<?php if ($orders === []): ?>
    <div class="empty-state">
        <span aria-hidden="true">♡</span>
        <p>There are no online orders in the database yet.</p>
    </div>
<?php else: ?>
    <div class="d-flex flex-column gap-3">
        <?php foreach ($orders as $orderId => $order): ?>
            <?php
            $currentStatus = $statusDetails[$order['order_status']] ?? [
                'Status unavailable',
                'Please review this order.',
            ];
            ?>
            <article class="card admin-order-card">
                <div class="card-body p-4">
                    <div class="d-flex flex-column flex-lg-row justify-content-between gap-3">
                        <div>
                            <p class="small text-secondary mb-1">Reference · <?= h($order['reference_code']) ?></p>
                            <h2 class="h5 mb-2"><?= h($order['customer_name']) ?></h2>
                            <div class="small text-secondary">
                                Contact: <?= h($order['customer_contact']) ?>
                                · Recipient: <?= h((string) ($order['recipient_name'] ?? 'Not specified')) ?>
                            </div>
                        </div>
                        <div class="text-lg-end">
                            <strong class="order-history-total">₱<?= h(number_format((float) $order['total_amount'], 2)) ?></strong>
                            <div class="small text-secondary mt-1">
                                <?= h(ucfirst($order['payment_method'])) ?> ·
                                <?= h(ucfirst(str_replace('_', ' ', $order['payment_status']))) ?>
                            </div>
                        </div>
                    </div>
                    <div class="row g-3 mt-2">
                        <div class="col-md-7">
                            <p class="small fw-semibold mb-1">Items</p>
                            <ul class="small mb-0">
                                <?php foreach ($order['items'] as $item): ?>
                                    <li><?= h($item['name']) ?> × <?= h((string) $item['quantity']) ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($order['delivery_date'] !== null): ?>
                                <p class="small text-secondary mt-2 mb-0">
                                    <?= h(ucfirst($order['fulfillment_method'])) ?>:
                                    <?= h(date('F j, Y', strtotime($order['delivery_date']))) ?>,
                                    <?= h(ucfirst((string) $order['time_slot'])) ?>
                                    <?php if ($order['fulfillment_method'] === 'delivery' && $order['delivery_address'] !== null): ?>
                                        · <?= h($order['delivery_address']) ?>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-5">
                            <form method="post" action="<?= h(app_url('admin/orders.php')) ?>"
                                  class="admin-order-status-form">
                                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                <input type="hidden" name="order_id" value="<?= (int) $orderId ?>">
                                <label class="form-label small fw-semibold" for="status-<?= (int) $orderId ?>">
                                    Customer tracking status
                                </label>
                                <div class="d-flex gap-2">
                                    <select class="form-select form-select-sm" id="status-<?= (int) $orderId ?>"
                                            name="order_status">
                                        <?php foreach ($statusLabels as $status => $label): ?>
                                            <option value="<?= h($status) ?>"
                                                <?= $order['order_status'] === $status ? 'selected' : '' ?>>
                                                <?= h($label) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="btn btn-sm btn-flower" type="submit">Save</button>
                                </div>
                                <div class="form-text"><?= h($currentStatus[1]) ?> Payment and stock checks apply when advancing.</div>
                            </form>
                        </div>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
