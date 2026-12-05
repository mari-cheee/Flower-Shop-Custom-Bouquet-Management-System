<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

$user = current_user();
if ($user !== null && ($user['role'] ?? '') === 'customer') {
    redirect_to('index.php');
}

$pageTitle = 'Create Customer Account';
$errors = [];
$fullName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nameInput = $_POST['full_name'] ?? '';
    $emailInput = $_POST['email'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $confirmationInput = $_POST['password_confirmation'] ?? '';
    $fullName = is_string($nameInput) ? trim($nameInput) : '';
    $email = is_string($emailInput) ? strtolower(trim($emailInput)) : '';
    $password = is_string($passwordInput) ? $passwordInput : '';
    $passwordConfirmation = is_string($confirmationInput) ? $confirmationInput : '';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Reload the page and try again.';
    } else {
        preg_match_all('/./us', $fullName, $nameCharacters);
        if ($fullName === '' || count($nameCharacters[0]) > 120 || preg_match('//u', $fullName) !== 1) {
            $errors[] = 'Enter your name (up to 120 characters).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            $errors[] = 'Enter a valid email address.';
        }
        if (strlen($password) < 12 || strlen($password) > 128
            || !preg_match('/[A-Za-z]/', $password)
            || !preg_match('/\d/', $password)) {
            $errors[] = 'Choose a password with 12–128 characters, including a letter and a number.';
        }
        if ($password !== $passwordConfirmation) {
            $errors[] = 'The password confirmation does not match.';
        }
    }

    if ($errors === []) {
        $statement = $pdo->prepare(
            'INSERT INTO users (full_name, email, password_hash, role, must_change_password, is_active)
             VALUES (:full_name, :email, :password_hash, :role, 0, 1)'
        );

        try {
            $statement->execute([
                'full_name' => $fullName,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'customer',
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }
            $errors[] = 'An account with that email address already exists.';
        }
    }

    if ($errors === []) {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int) $pdo->lastInsertId(),
            'full_name' => $fullName,
            'email' => $email,
            'role' => 'customer',
            'must_change_password' => false,
        ];
        unset($_SESSION['csrf_token']);

        set_flash('success', 'Your account is ready. You can now place your order.');
        redirect_to('index.php');
    }
}
?>
<?php require __DIR__ . '/includes/header.php'; ?>
<div class="account-page row justify-content-center align-items-center py-4">
    <div class="col-sm-10 col-md-7 col-lg-5">
        <div class="account-card">
            <div class="account-flower" aria-hidden="true">✿</div>
            <p class="eyebrow text-center mb-2">A little more personal</p>
            <h1 class="account-title">Create your account</h1>
            <p class="account-description">Sign up to complete your bouquet order and checkout details.</p>

            <?php if ($errors !== []): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                            <li><?= h($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= h(app_url('register.php')) ?>" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="mb-3">
                    <label class="form-label" for="full-name">Full name</label>
                    <input class="form-control" id="full-name" name="full_name" type="text" maxlength="120"
                           autocomplete="name" required value="<?= h($fullName) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="email">Email address</label>
                    <input class="form-control" id="email" name="email" type="email" maxlength="190"
                           autocomplete="email" required value="<?= h($email) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="password">Password</label>
                    <input class="form-control" id="password" name="password" type="password"
                           minlength="12" maxlength="128" autocomplete="new-password" required>
                    <div class="form-text">Use at least 12 characters, including a letter and a number.</div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="password-confirmation">Confirm password</label>
                    <input class="form-control" id="password-confirmation" name="password_confirmation"
                           type="password" minlength="12" maxlength="128" autocomplete="new-password" required>
                </div>
                <button class="btn btn-flower w-100" type="submit">Create account</button>
            </form>

            <p class="account-switch mb-0">
                Already have an account?
                <a href="<?= h(app_url('customer_login.php')) ?>">Sign in</a>
            </p>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
