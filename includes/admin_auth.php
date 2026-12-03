<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/admin_recovery.php';
require_once __DIR__ . '/employees.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $sessionPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'sessions';
    if (!is_dir($sessionPath)) {
        mkdir($sessionPath, 0775, true);
    }
    session_save_path($sessionPath);
    session_start();
}

function admin_user(): ?array
{
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    try {
        ensure_admin_recovery_schema();
        $stmt = db()->prepare('SELECT id, name, email, session_version FROM admin_users WHERE id = ?');
        $stmt->execute([$_SESSION['admin_id']]);
        $admin=$stmt->fetch();
        if(!$admin || (int)$admin['session_version']!==(int)($_SESSION['admin_session_version'] ?? 1)){
            unset($_SESSION['admin_id'],$_SESSION['admin_session_version']);
            return null;
        }
        return $admin;
    } catch (Throwable $e) {
        return null;
    }
}

function require_admin(): array
{
    $user = admin_user();
    if (!$user) {
        if (employee_user()) staff_forbidden();
        redirect('login.php');
    }
    return $user;
}

function employee_user(): ?array
{
    static $cacheKey = null, $record = null;
    $id = (int) ($_SESSION['employee_id'] ?? 0);
    $version = (int) ($_SESSION['employee_session_version'] ?? 0);
    if (!$id || !$version) return null;
    $key = "$id:$version";
    if ($cacheKey === $key) return $record;
    $cacheKey = $key;
    $record = null;
    try {
        $employee = employee_find($id);
        if ($employee && (int) $employee['active'] === 1 && (int) $employee['session_version'] === $version) {
            return $record = $employee;
        }
        unset($_SESSION['employee_id'], $_SESSION['employee_session_version']);
    } catch (PDOException $e) {
        error_log('Employee session verification could not reach the database.');
    }
    return null;
}

function employee_can_access(array $employee, ?string $screen, string $operation = 'view'): bool
{
    if ($screen === 'employee-profile') return $operation === 'view';
    if ($employee['must_change_password'] || $screen === null) return false;
    $permissions = employee_permissions(json_decode($employee['permissions'], true));
    return in_array($operation, $permissions[$screen] ?? [], true);
}

function employee_can_submit(array $employee, string $action, array $input): bool
{
    $required = employee_action_permissions($action, $input);
    if (!$required) return false;
    foreach ($required as $screen => $operations) {
        foreach ($operations as $operation) {
            if (!employee_can_access($employee, $screen, $operation)) return false;
        }
    }
    return true;
}

function staff_for_screen(string $screen, string $operation = 'view'): ?array
{
    $admin = admin_user();
    if ($admin) return $admin;
    $employee = employee_user();
    return $employee && employee_can_access($employee, $screen, $operation) ? $employee : null;
}

function staff_forbidden(): never
{
    header('Cache-Control: no-store, private');
    http_response_code(403);
    echo 'You do not have access to this screen. <a href="' . h(app_url('employee-profile.php', 'admin')) . '">Return to your workspace</a>.';
    exit;
}

function require_staff(?string $screen = null, string $operation = 'view'): array
{
    $admin = admin_user();
    if ($admin) return $admin;
    $employee = employee_user();
    if (!$employee) redirect($screen === 'employee-profile' ? 'employee-login.php' : 'login.php');
    if ($screen !== null && !employee_can_access($employee, $screen, $operation)) staff_forbidden();
    header('Cache-Control: no-store, private');
    return $employee;
}

function employee_sign_in(string $email, string $password, string $ip): bool
{
    ensure_employee_schema();
    ensure_admin_recovery_schema();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $allowed = recovery_limit_allowed('employee:' . $email, 'employee:' . $ip);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    if (!$allowed) return false;

    $stmt = $pdo->prepare('SELECT id,password_hash,active,session_version FROM employees WHERE email=?');
    $stmt->execute([$email]);
    $employee = $stmt->fetch();
    $hash = $employee['password_hash'] ?? '$2y$12$7bTfERfZUqZktS9D.NCsiunRT5pV5pdPAJVnp9OBoHGfR2l7yA7Wa';
    if (!password_verify($password, $hash) || !$employee || (int) $employee['active'] !== 1) return false;

    $pdo->prepare('UPDATE employees SET last_login_at=NOW() WHERE id=? AND session_version=?')->execute([$employee['id'], $employee['session_version']]);
    if (!session_regenerate_id(true)) throw new RuntimeException('Could not renew the employee session.');
    unset($_SESSION['admin_id'], $_SESSION['admin_session_version'], $_SESSION['referral_csrf']);
    $_SESSION['employee_id'] = (int) $employee['id'];
    $_SESSION['employee_session_version'] = (int) $employee['session_version'];
    return true;
}
