<?php
require_once __DIR__ . '/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $sessionPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'sessions';
    if (!is_dir($sessionPath)) mkdir($sessionPath, 0775, true);
    session_save_path($sessionPath);
    session_start();
}

function ensure_client_auth_schema(): void
{
    static $ready = false;
    if ($ready) return;

    db()->exec("CREATE TABLE IF NOT EXISTS client_accounts (
        phone CHAR(10) NOT NULL PRIMARY KEY,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_login_at DATETIME DEFAULT NULL,
        password_hash VARCHAR(255) DEFAULT NULL,
        starter_expires_at DATETIME DEFAULT NULL,
        session_version INT UNSIGNED NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $columns = db()->query('SHOW COLUMNS FROM client_accounts')->fetchAll();
    $existing = array_column($columns, 'Field');
    foreach ([
        'password_hash' => 'VARCHAR(255) DEFAULT NULL',
        'starter_expires_at' => 'DATETIME DEFAULT NULL',
        'session_version' => 'INT UNSIGNED NOT NULL DEFAULT 1',
    ] as $column => $definition) {
        if (in_array($column, $existing, true)) continue;
        try {
            db()->exec("ALTER TABLE client_accounts ADD COLUMN $column $definition");
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1060) throw $e;
        }
    }
    db()->exec("CREATE TABLE IF NOT EXISTS client_login_logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        phone CHAR(10) NOT NULL,
        result ENUM('otp_sent','login_success','login_failed','not_registered','otp_error','rate_limited') NOT NULL,
        attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_client_login_phone_time (phone, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    db()->exec("CREATE TABLE IF NOT EXISTS client_auth_limits (
        bucket CHAR(64) PRIMARY KEY,
        window_start DATETIME NOT NULL,
        attempts INT UNSIGNED NOT NULL,
        INDEX idx_client_auth_limit_window (window_start)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready = true;
}

function client_csrf_token(): string
{
    if (empty($_SESSION['client_csrf_token'])) $_SESSION['client_csrf_token'] = bin2hex(random_bytes(32));
    return (string) $_SESSION['client_csrf_token'];
}

function client_clear_session(): void
{
    unset($_SESSION['client_phone'], $_SESSION['client_expires'], $_SESSION['client_csrf_token'], $_SESSION['client_session_version'], $_SESSION['client_password_changed'], $_SESSION['client_booking_notice']);
}

function client_current_phone(): string
{
    $phone = $_SESSION['client_phone'] ?? '';
    if (!is_string($phone) || !preg_match('/\A[0-9]{10}\z/', $phone) || (int) ($_SESSION['client_expires'] ?? 0) < time() || empty($_SESSION['client_session_version'])) {
        if (isset($_SESSION['client_phone'])) client_clear_session();
        return '';
    }
    try {
        $account = client_password_account($phone);
    } catch (PDOException $e) {
        error_log('Client session verification could not reach the database.');
        return '';
    }
    if (!$account || (int) $account['session_version'] !== $_SESSION['client_session_version']) {
        client_clear_session();
        return '';
    }
    return $phone;
}

function client_normalize_phone(mixed $value): string
{
    if (!is_string($value)) return '';
    $value = trim($value);
    if (!preg_match('/\A\+?[0-9(). -]+\z/', $value)) return '';

    $digits = str_replace([' ', '-', '(', ')', '+', '.'], '', $value);
    $country = preg_quote(MSG91_COUNTRY_CODE, '/');
    $prefix = str_starts_with($value, '+') ? $country : '(?:0|' . $country . ')?';
    return preg_match('/\A' . $prefix . '([0-9]{10})\z/', $digits, $matches) ? $matches[1] : '';
}

function client_booking_phone_values(string $phone): array
{
    return [$phone, '0' . $phone, MSG91_COUNTRY_CODE . $phone];
}

function client_redirect(string $url, int $status = 302): never
{
    header('Location: ' . app_url($url), true, $status);
    exit;
}

function client_require_login(string $loginPath = 'client-login.php'): string
{
    $phone = client_current_phone();
    if ($phone === '') client_redirect($loginPath);
    return $phone;
}

function client_login_log(string $phone, string $result): void
{
    db()->prepare('INSERT INTO client_login_logs(phone,result) VALUES(?,?)')->execute([$phone, $result]);
}

function client_has_booking(string $phone): bool
{
    $digits = booking_contact_digits_sql('phone');
    $stmt = db()->prepare("SELECT id FROM event_bookings WHERE {$digits} IN (?, ?, ?) LIMIT 1");
    $stmt->execute(client_booking_phone_values($phone));
    return (bool) $stmt->fetchColumn();
}

function client_booking_contact_matches(string $phone, string $email): array
{
    $phone = client_normalize_phone($phone);
    $email = strtolower(trim($email));
    $emailMatch = false;
    if (strlen($email) <= 160 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = db()->prepare('SELECT 1 FROM event_bookings WHERE LOWER(TRIM(email)) = ? LIMIT 1');
        $stmt->execute([$email]);
        $emailMatch = (bool) $stmt->fetchColumn();
    }
    return ['phone' => $phone !== '' && client_has_booking($phone), 'email' => $emailMatch];
}

function client_password_account(string $phone): array|false
{
    ensure_client_auth_schema();
    $stmt = db()->prepare('SELECT password_hash, session_version, starter_expires_at FROM client_accounts WHERE phone=?');
    $stmt->execute([$phone]);
    return $stmt->fetch();
}

function client_uses_default_password(array $account): bool
{
    return $account['password_hash'] === null || $account['starter_expires_at'] !== null;
}

function client_start_session(string $phone, int $version): void
{
    if (!session_regenerate_id(true)) throw new RuntimeException('Could not renew the client session.');
    $_SESSION['client_phone'] = $phone;
    $_SESSION['client_expires'] = time() + 14400;
    $_SESSION['client_csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['client_session_version'] = $version;
}

function client_auth_attempt_allowed(string $purpose, string $phone, string $ip): bool
{
    ensure_client_auth_schema();
    $buckets = [
        hash('sha256', "$purpose:ip:$ip") => 50,
        hash('sha256', "$purpose:phone:$phone") => 8,
    ];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $increment = $pdo->prepare('INSERT INTO client_auth_limits (bucket, window_start, attempts) VALUES (?, NOW(), 1)
            ON DUPLICATE KEY UPDATE attempts=IF(window_start <= NOW() - INTERVAL 15 MINUTE, 1, LEAST(attempts + 1, 100000)),
            window_start=IF(window_start <= NOW() - INTERVAL 15 MINUTE, NOW(), window_start)');
        $read = $pdo->prepare('SELECT attempts FROM client_auth_limits WHERE bucket=?');
        foreach ($buckets as $bucket => $limit) {
            $increment->execute([$bucket]);
            $read->execute([$bucket]);
            if ((int) $read->fetchColumn() > $limit) {
                $pdo->commit();
                return false;
            }
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function client_sign_in(string $phone, string $password): bool
{
    $account = client_password_account($phone);
    $usesDefault = !$account || client_uses_default_password($account);
    $hash = $usesDefault ? '$2y$12$7bTfERfZUqZktS9D.NCsiunRT5pV5pdPAJVnp9OBoHGfR2l7yA7Wa' : $account['password_hash'];
    $matchesHash = password_verify($password, $hash);
    $matches = $usesDefault ? hash_equals($phone, $password) : $matchesHash;
    if (!$matches || !client_has_booking($phone)) {
        client_login_log($phone, 'login_failed');
        return false;
    }

    if (!$account) {
        // The booking makes the client eligible. Create the account row on first sign-in.
        db()->prepare('INSERT INTO client_accounts (phone) VALUES (?) ON DUPLICATE KEY UPDATE phone=phone')->execute([$phone]);
        $account = client_password_account($phone);
        if (!$account || !client_uses_default_password($account)) return false;
    }

    $version = (int) $account['session_version'];
    db()->prepare('UPDATE client_accounts SET last_login_at=NOW() WHERE phone=? AND session_version=?')->execute([$phone, $version]);
    client_login_log($phone, 'login_success');
    client_start_session($phone, $version);
    return true;
}

function client_validate_new_password(string $password, string $confirmation): void
{
    if (mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new InvalidArgumentException('Use at least 12 characters and no more than 72 bytes for your new password.');
    }
    if (!hash_equals($password, $confirmation)) throw new InvalidArgumentException('The new passwords do not match.');
}

function client_change_password(string $phone, string $current, string $password, string $confirmation): void
{
    client_validate_new_password($password, $confirmation);
    if (hash_equals($current, $password)) throw new InvalidArgumentException('Choose a password different from your current password.');

    $account = client_password_account($phone);
    $version = $_SESSION['client_session_version'];
    if (!$account || (int) $account['session_version'] !== $version) {
        throw new InvalidArgumentException('Your sign-in has expired. Please sign in again.');
    }
    if (strlen($current) > 72 || str_contains($current, "\0")) {
        throw new InvalidArgumentException('The current password is incorrect.');
    }
    $matches = client_uses_default_password($account)
        ? hash_equals($phone, $current)
        : password_verify($current, $account['password_hash']);
    if (!$matches) {
        throw new InvalidArgumentException('The current password is incorrect.');
    }

    $stmt = db()->prepare('UPDATE client_accounts SET password_hash=?, starter_expires_at=NULL, session_version=session_version+1
        WHERE phone=? AND session_version=?');
    $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $phone, $version]);
    if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('Your sign-in has expired. Please sign in again.');
    client_start_session($phone, $version + 1);
}
