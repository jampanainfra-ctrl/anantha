<?php
require_once __DIR__ . '/../includes/admin_auth.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (employee_user()) redirect('employee-profile.php');
$error = '';
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !recovery_check_csrf($token)) {
        http_response_code(403);
        $error = 'Your sign-in form expired. Refresh the page and try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 160 || $password === ''
        || strlen($password) > 72 || str_contains($password, "\0")) {
        http_response_code(401);
        $error = 'Invalid employee email or password.';
    } else {
        try {
            if (employee_sign_in($email, $password, (string) ($_SERVER['REMOTE_ADDR'] ?? ''))) redirect('employee-profile.php');
            http_response_code(401);
            $error = 'Could not sign in. Check your details or contact your administrator.';
        } catch (RuntimeException $e) {
            http_response_code(503);
            $error = 'Employee sign-in is temporarily unavailable.';
            error_log('Employee sign-in could not be completed.');
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Employee login | Anantha Event Lawns</title>
<?php include __DIR__ . '/../includes/brand_icons.php'; ?>
<?php require __DIR__ . '/../includes/password_visibility_assets.php'; ?>
<link rel="stylesheet" href="<?= h(app_url('assets/admin-employees.css')) ?>">
</head>
<body class="employee-login">
<main class="employee-login-card" aria-labelledby="employee-login-title">
    <div class="employee-login-brand">
        <img src="<?= h(app_url('assets/anantha-logo.png')) ?>" width="640" height="366" alt="Anantha Event Lawns">
    </div>
    <div class="employee-login-content">
        <h1 id="employee-login-title">Employee login</h1>
        <?php if ($error !== ''): ?><p class="employee-login-error" role="alert"><?= h($error) ?></p><?php endif; ?>
        <form class="employee-login-form" method="post">
            <input type="hidden" name="csrf_token" value="<?= h(recovery_csrf_token()) ?>">
            <div class="employee-login-field">
                <label for="employee-email">Work email</label>
                <input id="employee-email" type="email" name="email" maxlength="160" autocomplete="username" autocapitalize="none" spellcheck="false" value="<?= h($email) ?>" required>
            </div>
            <div class="employee-login-field">
                <label for="employee-password">Password</label>
                <input id="employee-password" type="password" name="password" maxlength="72" autocomplete="current-password" required>
            </div>
            <button class="employee-login-submit" type="submit">Sign in</button>
        </form>
        <footer class="employee-login-footer">
            <a href="<?= h(app_url('login.php', 'admin')) ?>">Admin login <span aria-hidden="true">&rarr;</span></a>
        </footer>
    </div>
</main>
</body>
</html>
