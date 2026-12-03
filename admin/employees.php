<?php
require_once __DIR__ . '/../includes/admin_layout.php';
require_admin();

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$route = app_url('employees.php', 'admin');
$employeeId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) ?: 0;
$editing = $employeeId > 0 || ($_GET['add'] ?? '') === '1';
$editor = ['active' => 1];
$selected = $list = $documentKinds = [];
$error = '';
$ready = true;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

try {
    ensure_employee_schema();
    if ($method === 'POST') {
        try {
            require_referral_csrf();
        } catch (RuntimeException $e) {
            http_response_code(403);
            $error = $e->getMessage();
        }
        if ($error === '') {
            $editing = true;
            $postedId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            try {
                if ($postedId === false) throw new InvalidArgumentException('Select a valid employee.');
                $employeeId = $postedId;
                foreach (['name'=>120, 'email'=>160, 'designation'=>120, 'phone'=>32, 'address'=>500] as $field => $limit) {
                    if (is_string($_POST[$field] ?? null)) $editor[$field] = mb_substr($_POST[$field], 0, $limit);
                }
                $editor['active'] = ($_POST['active'] ?? '') === '1';
                $selected = employee_permissions($_POST['permissions'] ?? []);
                employee_save_account($employeeId, $_POST, employee_uploaded_images($_FILES, $_POST));
                set_flash('ok', $employeeId ? 'Employee account updated.' : 'Employee account created.');
                header('Location: ' . $route, true, 303);
                exit;
            } catch (InvalidArgumentException $e) {
                http_response_code(422);
                $error = $e->getMessage();
            }
        }
    } elseif ($employeeId > 0) {
        $record = employee_find($employeeId);
        if ($record) {
            $editor = $record;
            $selected = employee_permissions(json_decode($record['permissions'], true));
        } else {
            http_response_code(404);
            $error = 'Employee account could not be found.';
            $editing = false;
        }
    }
    if ($employeeId > 0 && $editing) $documentKinds = employee_document_kinds($employeeId);
    $list = db()->query('SELECT id,name,email,designation,active,permissions,last_login_at FROM employees ORDER BY name,id')->fetchAll();
} catch (PDOException $e) {
    $ready = false;
    http_response_code(503);
    error_log('Could not access employee records.');
}

$screens = employee_screens();
admin_page_start('Employees', 'employees');
admin_screen_header('Employees', 'Create employee accounts and assign the screens each person can manage.', null, actions: $ready ? static function () use ($route): void {
    ?><a class="admin-screen-button" href="<?= h($route) ?>?add=1#employee-editor">Add employee</a><?php
} : null);
show_flash();
?>
<?php if (!$ready): ?>
    <p class="msg err" role="alert">Employee records are temporarily unavailable.</p>
<?php else: ?>
    <?php if ($error !== ''): ?><p class="msg err" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($editing): ?>
    <section class="card employee-panel" id="employee-editor">
        <h2><?= $employeeId ? 'Edit employee' : 'Create employee' ?></h2>
        <form class="employee-form" method="post" action="<?= h($route) ?>" enctype="multipart/form-data" autocomplete="off">
            <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
            <label>Full name<input name="name" maxlength="120" value="<?= h($editor['name'] ?? '') ?>" required></label>
            <label>Work email<input name="email" type="email" maxlength="160" value="<?= h($editor['email'] ?? '') ?>" required></label>
            <label>Designation<input name="designation" maxlength="120" value="<?= h($editor['designation'] ?? '') ?>"></label>
            <label>Phone<input name="phone" type="tel" maxlength="32" value="<?= h($editor['phone'] ?? '') ?>"></label>
            <label class="employee-address">Address<textarea name="address" rows="2" maxlength="500"><?= h($editor['address'] ?? '') ?></textarea></label>
            <label>Status<select name="active"><option value="1" <?= $editor['active'] ? 'selected' : '' ?>>Active</option><option value="0" <?= !$editor['active'] ? 'selected' : '' ?>>Inactive</option></select></label>
            <label><?= $employeeId ? 'New temporary password (optional)' : 'Temporary password' ?>
                <input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" <?= $employeeId ? '' : 'required' ?>>
                <small><?= $employeeId ? 'Leave blank to keep the current password.' : 'Use at least 12 characters. The employee changes it on first sign-in.' ?></small>
            </label>
            <fieldset class="employee-permissions">
                <legend>Screen access</legend>
                <p class="form-note">Add, Edit, and Delete include View. In Bookings &amp; Payments, Delete applies to charges. Use Edit to replace referral codes.</p>
                <div class="table-wrap employee-permission-scroll" tabindex="0" role="region" aria-label="Employee screen permissions">
                    <table class="employee-permission-table">
                        <thead><tr><th scope="col">Screen</th><th scope="col">View</th><th scope="col">Add</th><th scope="col">Edit</th><th scope="col">Delete</th></tr></thead>
                        <tbody><?php foreach ($screens as $key => $label): ?>
                            <tr><th scope="row"><?= h($label) ?></th>
                                <?php foreach (['view', 'add', 'edit', 'delete'] as $operation): ?>
                                    <td><?php if (in_array($operation, employee_operations($key), true)): ?>
                                        <input type="checkbox" name="permissions[<?= h($key) ?>][]" value="<?= h($operation) ?>"
                                            aria-label="<?= h(ucfirst($operation) . ' ' . $label) ?>"
                                            <?= in_array($operation, $selected[$key] ?? [], true) ? 'checked' : '' ?>>
                                    <?php else: ?><span aria-label="Unavailable">&mdash;</span><?php endif; ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?></tbody>
                    </table>
                </div>
            </fieldset>
            <p class="form-note employee-wide">Photos are optional. Upload JPEG or PNG files up to 2 MB each.</p>
            <?php require __DIR__ . '/../includes/employee-image-fields.php'; ?>
            <div class="employee-actions employee-wide"><button class="btn gold" type="submit">Save employee</button><a class="btn" href="<?= h($route) ?>">Cancel</a></div>
        </form>
    </section>
    <?php endif; ?>
    <section class="card employee-panel">
        <h2>Employee accounts</h2>
        <?php if (!$list): ?><div class="empty-state">No employee accounts yet.</div><?php else: ?>
        <div class="table-wrap" role="region" aria-label="Employee accounts" tabindex="0"><table class="employee-table">
            <thead><tr><th scope="col">Employee</th><th scope="col">Designation</th><th scope="col">Status</th><th scope="col">Screen access</th><th scope="col">Last sign-in</th><th scope="col">Manage</th></tr></thead>
            <tbody><?php foreach ($list as $item): $access = employee_permissions(json_decode($item['permissions'], true)); ?>
                <tr>
                    <td><strong><?= h($item['name']) ?></strong><small><?= h($item['email']) ?></small></td>
                    <td><?= h($item['designation'] ?: '—') ?></td>
                    <td><span class="badge <?= $item['active'] ? 'confirmed' : '' ?>"><?= $item['active'] ? 'Active' : 'Inactive' ?></span></td>
                    <td><?php if (!$access): ?>Profile only<?php else: foreach ($access as $key => $granted): ?>
                        <small><?= h($screens[$key] . ' — ' . implode(', ', array_map('ucfirst', $granted))) ?></small>
                    <?php endforeach; endif; ?></td>
                    <td><?= h($item['last_login_at'] ?: 'Never') ?></td>
                    <td><a class="btn" href="<?= h($route) ?>?edit=<?= (int) $item['id'] ?>#employee-editor">Edit</a></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php admin_page_end(); ?>
