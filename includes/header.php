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
    <style>
        :root { --flower-green: #315b43; --flower-blush: #f7eef0; }
        body { min-height: 100vh; background: #fcfaf9; }
        .navbar-flower { background: var(--flower-green); }
        .brand-mark { color: #fff; font-weight: 700; letter-spacing: .02em; }
        .page-shell { min-height: calc(100vh - 128px); }
        .btn-flower { background: var(--flower-green); border-color: var(--flower-green); color: #fff; }
        .btn-flower:hover { background: #254734; border-color: #254734; color: #fff; }
        .card { border-color: #eee7e5; }
    </style>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark navbar-flower">
    <div class="container">
        <a class="navbar-brand brand-mark" href="<?= h(app_url()) ?>">Flower Shop</a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNavigation"
                aria-controls="mainNavigation" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNavigation">
            <div class="navbar-nav ms-auto align-items-lg-center gap-lg-2">
                <a class="nav-link text-white" href="<?= h(app_url('track_order.php')) ?>">Track order</a>
                <?php if ($signedInUser !== null): ?>
                    <span class="navbar-text text-white">
                        <?= h((string) ($signedInUser['full_name'] ?? '')) ?>
                        <span class="badge text-bg-light"><?= h((string) ($signedInUser['role'] ?? '')) ?></span>
                    </span>
                    <form method="post" action="<?= h(app_url('logout.php')) ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <button class="btn btn-sm btn-outline-light" type="submit">Sign out</button>
                    </form>
                <?php else: ?>
                    <a class="nav-link text-white" href="<?= h(app_url('login.php')) ?>">Staff login</a>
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
