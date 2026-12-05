<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/order_statuses.php';

$user = current_user();
if ($user === null) {
    set_flash('info', 'Sign in to see orders placed with your account.');
    redirect_to('customer_login.php');
}
if (($user['role'] ?? '') !== 'customer') {
    http_response_code(403);
    exit('Customer accounts are required to view this page.');
}

require_once __DIR__ . '/config/database.php';

$pageTitle = 'My Orders';
$statement = $pdo->prepare(
    'SELECT o.id, o.reference_code, o.order_status, o.payment_status,
            o.fulfillment_method, o.delivery_date, o.time_slot, o.total_amount,
            o.created_at, oi.item_name_snapshot, oi.quantity
     FROM orders AS o
     LEFT JOIN order_items AS oi ON oi.order_id = o.id
     WHERE o.customer_user_id = :customer_user_id
     ORDER BY o.created_at DESC, o.id DESC
     LIMIT 500'
);
$statement->execute(['customer_user_id' => (int) $user['id']]);
$orders = [];

foreach ($statement->fetchAll() as $row) {
    $orderId = (int) $row['id'];
    if (!isset($orders[$orderId])) {
        $orders[$orderId] = [
            'reference_code' => $row['reference_code'],
            'order_status' => $row['order_status'],
            'payment_status' => $row['payment_status'],
            'fulfillment_method' => $row['fulfillment_method'],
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

$statusDetails = order_status_details();
require __DIR__ . '/includes/header.php';
?>
<section class="section-heading">
    <div>
        <p class="eyebrow mb-2">Your flower shop account</p>
        <h1>My orders</h1>
        <p class="section-description">See your order details, payment status, and latest preparation updates.</p>
    </div>
    <a class="btn btn-outline-flower" href="<?= h(app_url('index.php#collections')) ?>">Shop bouquets</a>
</section>

<?php if ($orders === []): ?>
    <div class="empty-state">
        <span aria-hidden="true">♡</span>
        <p>You haven’t placed an order using this account yet.</p>
        <a class="btn btn-flower" href="<?= h(app_url('index.php#collections')) ?>">Browse bouquets</a>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($orders as $order): ?>
            <?php
            $currentStatus = $statusDetails[$order['order_status']] ?? [
                'Status unavailable',
                'Please contact the shop for an update.',
            ];
            if ($order['order_status'] === 'ready' && $order['fulfillment_method'] === 'delivery') {
                $currentStatus[0] = 'Preparing for Delivery';
            }
            ?>
            <div class="col-12">
                <article class="card order-history-card">
                    <div class="card-body p-4">
                        <div class="d-flex flex-column flex-md-row justify-content-between gap-3">
                            <div>
                                <p class="small text-secondary mb-1">Order reference</p>
                                <h2 class="h5 mb-2"><?= h($order['reference_code']) ?></h2>
                                <span class="badge text-bg-success"><?= h($currentStatus[0]) ?></span>
                                <span class="badge text-bg-light border"><?= h(ucfirst($order['payment_status'])) ?></span>
                            </div>
                            <div class="text-md-end">
                                <p class="small text-secondary mb-1">Total</p>
                                <strong class="order-history-total">₱<?= h(number_format((float) $order['total_amount'], 2)) ?></strong>
                            </div>
                        </div>
                        <p class="text-secondary mt-3 mb-2"><?= h($currentStatus[1]) ?></p>
                        <div class="small text-secondary mb-3">
                            <?php if ($order['delivery_date'] !== null && $order['time_slot'] !== null): ?>
                                Scheduled <?= h(date('F j, Y', strtotime($order['delivery_date']))) ?>,
                                <?= h(ucfirst($order['time_slot'])) ?>
                                ·
                            <?php endif; ?>
                            <?= h(ucfirst($order['fulfillment_method'])) ?>
                            · Placed <?= h(date('M j, Y', strtotime($order['created_at']))) ?>
                        </div>
                        <div class="order-history-items">
                            <strong class="small">Items</strong>
                            <ul class="mb-0 mt-1">
                                <?php foreach ($order['items'] as $item): ?>
                                    <li><?= h($item['name']) ?> × <?= h((string) $item['quantity']) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <a class="btn btn-sm btn-outline-flower mt-3"
                           href="<?= h(app_url('track_order.php?reference_code=' . rawurlencode($order['reference_code']))) ?>">
                            View order tracking
                        </a>
                    </div>
                </article>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
