<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

$user = current_user();
if ($user !== null && ($user['role'] ?? '') === 'customer') {
    redirect_to('index.php');
}

$pageTitle = 'Customer Sign In';
$errorMessage = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $email = is_string($emailInput) ? strtolower(trim($emailInput)) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Your session expired. Please try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $errorMessage = 'Enter a valid email address and password.';
    } else {
        $statement = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role
             FROM users
             WHERE email = :email AND role = :role AND is_active = 1
             LIMIT 1'
        );
        $statement->execute([
            'email' => $email,
            'role' => 'customer',
        ]);
        $customer = $statement->fetch();

        if ($customer !== false && password_verify($password, $customer['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => (int) $customer['id'],
                'full_name' => $customer['full_name'],
                'email' => $customer['email'],
                'role' => 'customer',
                'must_change_password' => false,
            ];
            unset($_SESSION['csrf_token']);

            set_flash('success', 'You are signed in. Your bouquet selections are ready.');
            redirect_to('index.php');
        }

        $errorMessage = 'The email or password was not recognized.';
    }
}
?>
<?php require __DIR__ . '/includes/header.php'; ?>
<div class="account-page row justify-content-center align-items-center py-4">
    <div class="col-sm-10 col-md-7 col-lg-5">
        <div class="account-card">
            <div class="account-flower" aria-hidden="true">✿</div>
            <p class="eyebrow text-center mb-2">Welcome back</p>
            <h1 class="account-title">Sign in to your account</h1>
            <p class="account-description">Sign in to finish your order and keep your bouquet selections.</p>

            <?php if ($user !== null): ?>
                <div class="alert alert-info" role="status">
                    You are signed in with a staff account. Signing in here will switch to your customer account.
                </div>
            <?php endif; ?>
            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= h($errorMessage) ?></div>
            <?php endif; ?>

            <form method="post" action="<?= h(app_url('customer_login.php')) ?>" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="mb-3">
                    <label class="form-label" for="email">Email address</label>
                    <input class="form-control" id="email" name="email" type="email" maxlength="190"
                           autocomplete="username" required value="<?= h($email) ?>">
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password">Password</label>
                    <input class="form-control" id="password" name="password" type="password"
                           autocomplete="current-password" required>
                </div>
                <button class="btn btn-flower w-100" type="submit">Sign in</button>
            </form>

            <p class="account-switch mb-0">
                New to the flower shop?
                <a href="<?= h(app_url('register.php')) ?>">Create an account</a>
            </p>
        </div>
        <p class="text-center small text-secondary mt-3">
            Need staff access? <a href="<?= h(app_url('login.php')) ?>">Staff sign in</a>
        </p>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
