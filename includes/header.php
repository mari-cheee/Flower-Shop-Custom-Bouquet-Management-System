<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$pageTitle = isset($pageTitle) && is_string($pageTitle)
    ? $pageTitle
    : 'Flower Shop Management';
$signedInUser = current_user();
$pageFlash = take_flash();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pageTitle) ?> | Flower Shop</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= h(app_url('assets/css/storefront.css')) ?>" rel="stylesheet">
</head>
<body>
<div class="announcement-bar">
    <span aria-hidden="true">✿</span>
    Thoughtful flowers for the moments that matter
</div>
<nav class="navbar navbar-expand-lg navbar-light navbar-flower sticky-top">
    <div class="container">
        <a class="navbar-brand brand-mark" href="<?= h(app_url()) ?>" aria-label="Flower Shop home">
            <span class="brand-symbol" aria-hidden="true">✿</span>
            <span class="brand-name">Flower Shop<small>FLORAL STUDIO</small></span>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavigation"
                aria-controls="mainNavigation" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNavigation">
            <div class="navbar-nav ms-auto align-items-lg-center gap-lg-3">
                <a class="nav-link" href="<?= h(app_url('index.php#collections')) ?>">Bouquets</a>
                <a class="nav-link" href="<?= h(app_url('index.php#custom-section')) ?>">Custom design</a>
                <a class="nav-link" href="<?= h(app_url('track_order.php')) ?>">Track order</a>
                <?php if ($signedInUser !== null && ($signedInUser['role'] ?? '') === 'customer'): ?>
                    <a class="nav-link" href="<?= h(app_url('my_orders.php')) ?>">My orders</a>
                    <span class="navbar-text signed-in-user">
                        Hello, <?= h((string) ($signedInUser['full_name'] ?? '')) ?>
                    </span>
                    <form method="post" action="<?= h(app_url('logout.php')) ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <button class="btn btn-sm btn-outline-flower" type="submit">Sign out</button>
                    </form>
                <?php elseif ($signedInUser !== null): ?>
                    <span class="navbar-text signed-in-user">
                        <?= h((string) ($signedInUser['full_name'] ?? '')) ?>
                        <span class="badge rounded-pill"><?= h((string) ($signedInUser['role'] ?? '')) ?></span>
                    </span>
                    <?php if (in_array(($signedInUser['role'] ?? ''), ['admin', 'staff', 'cashier'], true)): ?>
                        <a class="nav-link" href="<?= h(app_url('pos/index.php')) ?>">POS &amp; production</a>
                    <?php endif; ?>
                    <?php if (($signedInUser['role'] ?? '') === 'admin'): ?>
                        <a class="nav-link" href="<?= h(app_url('admin/orders.php')) ?>">Manage orders</a>
                    <?php endif; ?>
                    <form method="post" action="<?= h(app_url('logout.php')) ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <button class="btn btn-sm btn-outline-flower" type="submit">Sign out</button>
                    </form>
                <?php else: ?>
                    <a class="btn btn-sm btn-flower ms-lg-2" href="<?= h(app_url('customer_login.php')) ?>">My account</a>
                    <a class="btn btn-sm btn-outline-flower ms-lg-2" href="<?= h(app_url('login.php')) ?>">Staff login</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>
<main class="container page-shell py-4">
    <?php if ($pageFlash !== null): ?>
        <?php
        $flashType = in_array($pageFlash['type'] ?? '', ['success', 'warning', 'danger', 'info'], true)
            ? $pageFlash['type']
            : 'info';
        ?>
        <div class="alert alert-<?= h($flashType) ?> alert-dismissible fade show" role="alert">
            <?= h((string) ($pageFlash['message'] ?? '')) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
