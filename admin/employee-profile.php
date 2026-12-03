<?php
require_once __DIR__ . '/../includes/admin_layout.php';

$employee = require_staff('employee-profile');
if (!isset($employee['permissions'])) redirect('employees.php');
header('Referrer-Policy: no-referrer');
$employeeId = (int) $employee['id'];
$mustChange = (bool) $employee['must_change_password'];
$error = '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}
if ($method === 'POST') {
    try {
        require_referral_csrf();
    } catch (RuntimeException $e) {
        http_response_code(403);
        $error = $e->getMessage();
    }
    if ($error === '') {
        try {
            if (($_POST['action'] ?? '') === 'password') {
                $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
                $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
                $confirmation = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
                if (strlen($current) > 72 || str_contains($current, "\0") || !password_verify($current, $employee['password_hash'])) {
                    throw new InvalidArgumentException('The current password is incorrect.');
                }
                if (!hash_equals($new, $confirmation)) throw new InvalidArgumentException('The new passwords do not match.');
                if (hash_equals($new, $current)) throw new InvalidArgumentException('Choose a different password.');
                $hash = employee_password_hash($new);
                if (!session_regenerate_id(true)) {
                    throw new InvalidArgumentException('Could not renew your session. Sign in again and try once more.');
                }
                $stmt = db()->prepare('UPDATE employees SET password_hash=?,must_change_password=0,session_version=session_version+1
                    WHERE id=? AND session_version=? AND active=1');
                $stmt->execute([$hash, $employeeId, $employee['session_version']]);
                if (!$stmt->rowCount()) throw new InvalidArgumentException('Your session changed. Sign in again.');
                $_SESSION['employee_session_version'] = (int) $employee['session_version'] + 1;
                unset($_SESSION['referral_csrf']);
                set_flash('ok', 'Password changed.');
            } elseif (($_POST['action'] ?? '') === 'profile' && !$mustChange) {
                employee_save_profile($employee, $_POST, employee_uploaded_images($_FILES, $_POST));
                set_flash('ok', 'Your profile was updated.');
            } else {
                throw new InvalidArgumentException($mustChange ? 'Change your temporary password first.' : 'Select a valid profile action.');
            }
            header('Location: ' . app_url('employee-profile.php', 'admin'), true, 303);
            exit;
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $error = $e->getMessage();
        } catch (PDOException $e) {
            http_response_code(503);
            $error = 'Your profile could not be updated. Please try again.';
            error_log('Could not update the employee profile.');
        }
    }
}
$documentKinds = $mustChange ? [] : employee_document_kinds($employeeId);
$screens = employee_screens();
$permissions = $mustChange ? [] : employee_permissions(json_decode($employee['permissions'], true));
admin_page_start('My profile', 'employee-profile');
admin_screen_header('My profile', $mustChange ? 'Set a new password to open your assigned screens.' : 'Manage your contact details and photos.', null);
show_flash();
?>
<?php if ($error !== ''): ?><p class="msg err" role="alert"><?= h($error) ?></p><?php endif; ?>
<?php if (!$mustChange): ?>
    <section class="card employee-panel">
        <h2><?= h($employee['name']) ?></h2>
        <dl class="employee-summary">
            <div><dt>Work email</dt><dd><?= h($employee['email']) ?></dd></div>
            <div><dt>Designation</dt><dd><?= h($employee['designation'] ?: '—') ?></dd></div>
        </dl>
        <form class="employee-form" method="post" enctype="multipart/form-data">
            <input type="hidden" name="action" value="profile">
            <label>Phone<input name="phone" type="tel" maxlength="32" autocomplete="tel" value="<?= h($employee['phone']) ?>"></label>
            <label>Address<textarea name="address" rows="2" maxlength="500" autocomplete="street-address"><?= h($employee['address']) ?></textarea></label>
            <p class="form-note employee-wide">Photos are optional. Upload JPEG or PNG files up to 2 MB each.</p>
            <?php require __DIR__ . '/../includes/employee-image-fields.php'; ?>
            <div class="employee-actions employee-wide"><button class="btn gold" type="submit">Save profile</button></div>
        </form>
    </section>
    <section class="card employee-panel">
        <h2>Assigned screens</h2>
        <?php if (!$permissions): ?><p class="form-note">Your administrator has yet to assign any screens.</p><?php else: ?>
            <div class="employee-actions"><?php foreach ($permissions as $key => $granted): ?><a class="btn" href="<?= h(app_url($key . '.php', 'admin')) ?>"><?= h($screens[$key]) ?></a><?php endforeach; ?></div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<section class="card employee-panel">
    <h2>Change password</h2>
    <form class="employee-form" method="post">
        <input type="hidden" name="action" value="password">
        <label><?= $mustChange ? 'Temporary password' : 'Current password' ?><input name="current_password" type="password" maxlength="72" autocomplete="current-password" required></label>
        <label>New password<input type="password" name="new_password" minlength="12" maxlength="72" autocomplete="new-password" required><small>Use at least 12 characters.</small></label>
        <label>Confirm new password<input type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
        <div class="employee-actions employee-wide"><button class="btn gold" type="submit">Save password</button></div>
    </form>
</section>
<?php admin_page_end(); ?>
