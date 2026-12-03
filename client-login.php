<?php
require_once __DIR__ . '/includes/client_auth.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$paymentId = filter_var($_GET['payment'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: 0;
$paymentQuery = $paymentId > 0 ? '?payment=' . $paymentId : '';
if (client_current_phone() !== '') client_redirect(client_payment_path($paymentId));
$token = client_csrf_token();
$error = '';
$phoneInput = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? null;
    $phoneInput = is_string($_POST['phone'] ?? null) ? substr(trim($_POST['phone']), 0, 32) : '';
    $phone = client_normalize_phone($_POST['phone'] ?? null);
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (!is_string($submittedToken) || !hash_equals($token, $submittedToken)) {
        http_response_code(403);
        $error = 'Your session expired. Please try again.';
    } elseif ($phone === '') {
        http_response_code(400);
        $error = 'Enter a valid 10-digit mobile number.';
    } elseif ($password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
        http_response_code(400);
        $error = 'Enter a valid password.';
    } elseif (!db_ready()) {
        http_response_code(503);
        $error = 'Client login is temporarily unavailable. Please try again later.';
    } else {
        try {
            if (!client_auth_attempt_allowed('login', $phone, (string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
                http_response_code(429);
                $error = 'Too many attempts. Please try again in 15 minutes.';
            } elseif (client_sign_in($phone, $password)) {
                client_redirect(client_payment_path($paymentId), 303);
            } else {
                http_response_code(401);
                $error = 'Check your mobile number and password.';
            }
        } catch (Throwable $e) {
            error_log('Client authentication could not be completed.');
            http_response_code(503);
            $error = 'Client login is temporarily unavailable. Please try again later.';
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
<title>Client Login | Anantha Event Lawns</title>
<?php require __DIR__ . '/includes/brand_icons.php'; ?>
<style>
* { box-sizing: border-box; }
body {
    min-height: 100vh;
    min-height: 100dvh;
    margin: 0;
    padding: clamp(16px, 4vw, 48px);
    display: grid;
    place-items: center;
    background: #f3f3ed;
    color: #1b2e25;
    font-family: Inter, Arial, sans-serif;
}
.client-login-shell {
    width: min(100%, 1080px);
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
    border: 1px solid #e2e7df;
    border-radius: 22px;
    overflow: hidden;
    background: #fff;
    box-shadow: 0 20px 60px #173c301a;
}
.client-login-image { position: relative; min-height: 100%; background: #24392f; }
.client-login-image img { position: absolute; inset: 0; display: block; width: 100%; height: 100%; object-fit: cover; object-position: 48% center; }
.client-login-card { min-width: 0; padding: clamp(28px, 5vw, 60px); }
.client-login-logo { display: block; width: 116px; height: auto; margin: 0 0 20px; }
h1 { margin: 0 0 9px; color: #163c2c; font-size: clamp(27px, 3.3vw, 36px); line-height: 1.15; letter-spacing: -.03em; }
.client-login-hint { margin: 0 0 22px; color: #53675a; font-size: 14px; line-height: 1.55; }
label { display: block; margin: 14px 0 6px; font-size: 14px; font-weight: 700; }
.client-login-field { display: flex; align-items: center; border: 1px solid #c3d0c6; border-radius: 9px; }
.client-login-field:focus-within { border-color: #397054; outline: 2px solid #397054; outline-offset: 1px; }
input { width: 100%; min-width: 0; min-height: 46px; padding: 10px 13px; border: 0; border-radius: 9px; background: transparent; color: inherit; font: inherit; }
input:focus { outline: 0; }
.client-login-submit { width: 100%; min-height: 48px; margin-top: 20px; border: 0; border-radius: 9px; background: #1c4b37; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
.client-login-submit:hover { background: #286448; }
.client-login-error { margin: 0 0 12px; color: #a3332b; font-size: 13px; line-height: 1.5; }
.client-login-links { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; margin-top: 18px; font-size: 13px; }
.client-login-links a { padding: 4px 0; color: #37664a; text-underline-offset: 3px; }
@media (max-width: 680px) {
    .client-login-shell { max-width: 460px; grid-template-columns: minmax(0, 1fr); border-radius: 16px; }
    .client-login-image { min-height: clamp(140px, 33vw, 200px); }
    .client-login-image img { object-position: center 48%; }
    .client-login-card { padding: clamp(20px, 6vw, 32px); }
    .client-login-logo { width: 96px; margin-bottom: 12px; }
}
</style>
<?php require __DIR__ . '/includes/password_visibility_assets.php'; ?>
</head>
<body>
<main class="client-login-shell" aria-labelledby="client-login-title">
  <div class="client-login-image">
    <img src="<?= h(app_url('assets/gallery-celebration-evening-optimized.jpg')) ?>" alt="Anantha Event Lawns set for an evening celebration">
  </div>
  <div class="client-login-card">
    <img class="client-login-logo" src="<?= h(app_url('assets/anantha-logo.png')) ?>" width="640" height="366" alt="Anantha Event Lawns">
    <h1 id="client-login-title">Client login</h1>
    <p class="client-login-hint">Use the 10-digit mobile number on your booking as your client ID and initial password.</p>
    <?php if ($error !== ''): ?>
        <p class="client-login-error" role="alert"><?= h($error) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= h(app_url('client-login.php' . $paymentQuery)) ?>">
        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
        <label for="clientPhone">Mobile number</label>
        <div class="client-login-field">
            <input id="clientPhone" name="phone" type="tel" inputmode="numeric" autocomplete="username" maxlength="32" required value="<?= h($phoneInput) ?>">
        </div>
        <label for="clientPassword">Password</label>
        <div class="client-login-field">
            <input id="clientPassword" name="password" type="password" autocomplete="current-password" maxlength="72" required>
        </div>
        <button class="client-login-submit" type="submit">Sign in</button>
    </form>
    <nav class="client-login-links" aria-label="Help and home">
        <a href="<?= h(app_url('')) ?>">Back to Anantha</a>
        <a href="<?= h('https://wa.me/' . WHATSAPP_NUMBER) ?>">Booking help</a>
    </nav>
  </div>
</main>
</body>
</html>
