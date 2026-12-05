<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$user = current_user();
if ($user !== null) {
    if (($user['role'] ?? '') === 'customer') {
        redirect_to('index.php');
    }

    redirect_to(($user['role'] ?? '') === 'admin' ? 'admin/dashboard.php' : 'pos/index.php');
}

require_once __DIR__ . '/config/database.php';

$pageTitle = 'Staff Login';
$errorMessage = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $email = is_string($emailInput) ? trim($emailInput) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Your session expired. Please try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        $errorMessage = 'Enter a valid email address and password.';
    } else {
        $statement = $pdo->prepare(
            'SELECT id, full_name, email, password_hash, role, must_change_password
             FROM users
             WHERE email = :email
               AND role IN (:admin_role, :staff_role, :cashier_role)
               AND is_active = 1
             LIMIT 1'
        );
        $statement->execute([
            'email' => $email,
            'admin_role' => 'admin',
            'staff_role' => 'staff',
            'cashier_role' => 'cashier',
        ]);
        $user = $statement->fetch();

        if ($user !== false && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => (int) $user['id'],
                'full_name' => $user['full_name'],
                'email' => $user['email'],
                'role' => $user['role'],
                'must_change_password' => (bool) $user['must_change_password'],
            ];
            unset($_SESSION['csrf_token']);

            redirect_to($user['role'] === 'admin' ? 'admin/dashboard.php' : 'pos/index.php');
        }

        $errorMessage = 'The email or password was not recognized.';
    }
}
?>
<?php require __DIR__ . '/includes/header.php'; ?>
<div class="row justify-content-center align-items-center py-4">
    <div class="col-sm-10 col-md-7 col-lg-5">
        <div class="card shadow-sm">
            <div class="card-body p-4 p-md-5">
                <h1 class="h3 mb-2">Staff sign in</h1>
                <p class="text-secondary mb-4">Sign in to manage orders and store operations.</p>

                <?php if ($errorMessage !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= h($errorMessage) ?></div>
                <?php endif; ?>

                <form method="post" action="<?= h(app_url('login.php')) ?>" autocomplete="on">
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
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
