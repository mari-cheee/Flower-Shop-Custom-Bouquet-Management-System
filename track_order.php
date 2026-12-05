<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

$pageTitle = 'Track Your Order';
$order = null;
$errorMessage = '';
$referenceCode = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $referenceInput = $_POST['reference_code'] ?? '';
    $referenceCode = is_string($referenceInput) ? strtoupper(trim($referenceInput)) : '';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Your session expired. Reload the page and try again.';
    } elseif (!preg_match('/^FLR-\d{4}-\d{4}$/D', $referenceCode)) {
        $errorMessage = 'Enter a reference code in the format FLR-YYYY-1234.';
    } else {
        $statement = $pdo->prepare(
            'SELECT reference_code, order_status, fulfillment_method, delivery_date, time_slot,
                    payment_status, updated_at
             FROM orders
             WHERE reference_code = :reference_code
             LIMIT 1'
        );
        $statement->execute(['reference_code' => $referenceCode]);
        $order = $statement->fetch();
        if ($order === false) {
            $order = null;
            $errorMessage = 'We could not find an order with that reference code.';
        }
    }
}

$statusDetails = [
    'pending' => ['Pending Verification', 'Your order is waiting for shop confirmation.'],
    'confirmed' => ['Assembling', 'Your order is confirmed and queued for preparation.'],
    'in_production' => ['Assembling', 'Our florist is preparing your bouquet.'],
    'ready' => [
        'Ready for Pickup',
        'Your bouquet is ready at the shop.',
    ],
    'out_for_delivery' => ['Out for Delivery', 'Your bouquet is on its way.'],
    'completed' => ['Completed', 'This order has been completed.'],
    'cancelled' => ['Cancelled', 'This order has been cancelled. Contact the shop if you need help.'],
];

if ($order !== null && $order['order_status'] === 'ready'
    && $order['fulfillment_method'] === 'delivery') {
    $statusDetails['ready'] = ['Preparing for Delivery', 'Your bouquet is ready for dispatch.'];
}

require __DIR__ . '/includes/header.php';
?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <h1 class="h2 mb-2">Track your order</h1>
        <p class="text-secondary mb-4">Enter the reference code from your checkout confirmation. No account is needed.</p>
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <form method="post" action="<?= h(app_url('track_order.php')) ?>" class="row g-3">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <div class="col-md-8">
                        <label class="form-label" for="reference-code">Reference code</label>
                        <input class="form-control text-uppercase" id="reference-code" name="reference_code"
                               maxlength="32" placeholder="FLR-2026-1234" required
                               value="<?= h($referenceCode) ?>">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button class="btn btn-flower w-100" type="submit">Find order</button>
                    </div>
                </form>

                <?php if ($errorMessage !== ''): ?>
                    <div class="alert alert-warning mt-4 mb-0" role="alert"><?= h($errorMessage) ?></div>
                <?php endif; ?>

                <?php if ($order !== null): ?>
                    <?php
                    $currentStatus = $statusDetails[$order['order_status']] ?? [
                        'Status unavailable',
                        'Please contact the shop for an update.',
                    ];
                    ?>
                    <div class="border-top mt-4 pt-4">
                        <p class="small text-secondary mb-1">Order reference</p>
                        <h2 class="h4"><?= h($order['reference_code']) ?></h2>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                            <span class="badge text-bg-success fs-6"><?= h($currentStatus[0]) ?></span>
                            <?php if ($order['payment_status'] === 'proof_submitted'): ?>
                                <span class="badge text-bg-warning">Payment proof awaiting verification</span>
                            <?php elseif ($order['payment_status'] === 'verified'): ?>
                                <span class="badge text-bg-info">Payment verified</span>
                            <?php elseif ($order['payment_status'] === 'rejected'): ?>
                                <span class="badge text-bg-danger">Payment proof needs shop review</span>
                            <?php endif; ?>
                        </div>
                        <p><?= h($currentStatus[1]) ?></p>
                        <dl class="row mb-0">
                            <dt class="col-sm-4">Scheduled for</dt>
                            <dd class="col-sm-8">
                                <?php if ($order['delivery_date'] !== null && $order['time_slot'] !== null): ?>
                                    <?= h(date('F j, Y', strtotime($order['delivery_date']))) ?>,
                                    <?= h(ucfirst($order['time_slot'])) ?>
                                <?php else: ?>
                                    Not scheduled
                                <?php endif; ?>
                            </dd>
                            <dt class="col-sm-4">Fulfillment</dt>
                            <dd class="col-sm-8"><?= h(ucfirst($order['fulfillment_method'])) ?></dd>
                        </dl>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
