<?php
require_once __DIR__ . '/private-image-upload.php';

function ensure_employee_schema(): void
{
    static $initialized = false;
    if ($initialized) return;
    db()->exec("CREATE TABLE IF NOT EXISTS employees (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL, email VARCHAR(160) NOT NULL UNIQUE,
        designation VARCHAR(120) NOT NULL DEFAULT '', phone VARCHAR(32) NOT NULL DEFAULT '', address VARCHAR(500) NOT NULL DEFAULT '',
        password_hash VARCHAR(255) NOT NULL, must_change_password TINYINT(1) NOT NULL DEFAULT 1,
        active TINYINT(1) NOT NULL DEFAULT 1, session_version INT UNSIGNED NOT NULL DEFAULT 1,
        permissions TEXT NOT NULL, last_login_at DATETIME DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS employee_documents (
        employee_id INT UNSIGNED NOT NULL, kind ENUM('profile','aadhaar') NOT NULL,
        mime VARCHAR(24) NOT NULL, image_data MEDIUMBLOB NOT NULL,
        PRIMARY KEY (employee_id, kind), FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
    $initialized = true;
}

function employee_screens(): array
{
    return ['leads' => 'Leads', 'bookings' => 'Bookings & Payments', 'vendors' => 'Vendors', 'packages' => 'Packages',
        'referrals' => 'Referrals & Logs', 'rate-card' => 'Rate Card', 'terms' => 'Terms', 'reviews' => 'Reviews',
        'gallery' => 'Gallery', 'blog-images' => 'Blog Images'];
}

function employee_operations(string $screen): array
{
    return $screen === 'referrals' ? ['view', 'edit'] : ['view', 'add', 'edit', 'delete'];
}

function employee_permissions(mixed $values): array
{
    if (!is_array($values)) return [];
    $permissions = [];
    foreach (array_keys(employee_screens()) as $screen) {
        $supported = employee_operations($screen);
        $requested = $values[$screen] ?? null;
        // Screen-only records predate granular permissions and retain their previous access.
        if (in_array($screen, $values, true)) {
            $permissions[$screen] = $supported;
        } elseif (is_array($requested)) {
            $granted = array_values(array_filter($supported, static fn(string $operation): bool => in_array($operation, $requested, true)));
            if ($granted) $permissions[$screen] = array_values(array_unique(['view', ...$granted]));
        }
    }
    return $permissions;
}

function employee_action_screen(string $action): ?string
{
    return match ($action) {
        'save_lead', 'delete_lead', 'import_leads', 'update_lead_status', 'update_lead_followup', 'convert_lead_to_booking' => 'leads',
        'save_booking_details', 'quick_update_booking_status', 'save_referral', 'add_booking', 'update_booking', 'add_payment',
        'save_payment_tab', 'update_payment', 'record_refund', 'request_booking_review', 'issue_review_reward', 'credit_customer_wallet',
        'save_event_inspection', 'add_penalty', 'delete_penalty', 'update_penalty',
        'add_consumed_item', 'update_consumed_item', 'delete_consumed_item' => 'bookings',
        'save_review', 'delete_review', 'save_reviews_bulk', 'review_status', 'add_review' => 'reviews',
        'add_gallery', 'save_gallery_image', 'save_gallery_category', 'delete_gallery' => 'gallery',
        'add_blog_image', 'save_blog_image', 'delete_blog_image' => 'blog-images',
        'save_packages_bulk', 'save_package', 'delete_package' => 'packages',
        'replace_referral_code', 'save_referral_settings' => 'referrals',
        'save_rate_setting', 'save_rate_settings_bulk', 'delete_rate_setting' => 'rate-card',
        'save_term', 'save_terms_bulk', 'delete_term' => 'terms',
        default => null,
    };
}

function employee_action_permissions(string $action, array $input): array
{
    $screen = employee_action_screen($action);
    if ($screen === null) return [];
    $operations = match ($action) {
        'add_booking', 'add_payment', 'request_booking_review', 'issue_review_reward', 'credit_customer_wallet', 'add_penalty',
        'add_consumed_item', 'add_review', 'add_gallery', 'add_blog_image' => ['add'],
        'delete_lead', 'delete_penalty', 'delete_consumed_item', 'delete_review', 'delete_gallery', 'delete_blog_image',
        'delete_package', 'delete_rate_setting', 'delete_term' => ['delete'],
        'save_booking_details' => [(int) ($input['booking_id'] ?? 0) > 0 ? 'edit' : 'add'],
        'save_lead' => [(int) ($input['lead_id'] ?? 0) > 0 ? 'edit' : 'add'],
        'save_review' => [(int) ($input['review_id'] ?? 0) > 0 ? 'edit' : 'add'],
        'save_package' => [(int) ($input['package_id'] ?? 0) > 0 ? 'edit' : 'add'],
        'save_term' => [(int) ($input['term_id'] ?? 0) > 0 ? 'edit' : 'add'],
        'save_rate_setting' => [trim(is_string($input['setting_key'] ?? null) ? $input['setting_key'] : '') === '' ? 'add' : 'edit'],
        'save_payment_tab' => ($input['save_pricing'] ?? '') === '1' ? ['edit'] : ['add', 'edit'],
        'record_refund', 'import_leads', 'save_gallery_category' => ['add', 'edit'],
        'save_packages_bulk' => employee_package_changes($input),
        default => ['edit'],
    };
    $required = [$screen => $operations];
    if ($action === 'convert_lead_to_booking') $required['bookings'] = ['add'];
    if ($action === 'save_booking_details' && array_key_exists('review_status', $input)
        && $input['review_status'] !== ($input['previous_review_status'] ?? null)) $required['reviews'] = ['edit'];
    if ($action === 'save_booking_details' && array_key_exists('review_request_override', $input)
        && $input['review_request_override'] !== ($input['previous_review_request_override'] ?? null)) $required['reviews'] = ['edit'];
    return $required;
}

function employee_package_changes(array $input): array
{
    $operations = [];
    foreach ((array) ($input['packages'] ?? []) as $key => $row) {
        $operations[] = ctype_digit((string) $key) ? 'edit' : 'add';
    }
    if (!empty($input['deleted_packages'])) $operations[] = 'delete';
    return array_values(array_unique($operations)) ?: ['edit'];
}

function employee_find(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM employees WHERE id=?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function employee_field(array $input, string $key, int $limit): string
{
    $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    if (mb_strlen($value) > $limit) {
        throw new InvalidArgumentException(ucfirst($key) . " must be $limit characters or fewer.");
    }
    return $value;
}

function employee_password_hash(string $password): string
{
    if (mb_strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new InvalidArgumentException('Use at least 12 characters and no more than 72 bytes for the password.');
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

function employee_uploaded_images(array $files, array $input): array
{
    $images = [];
    foreach (['profile' => 'Profile photo', 'aadhaar' => 'Masked Aadhaar photo'] as $kind => $label) {
        $image = private_image_upload($files[$kind . '_photo'] ?? [], $label);
        if (!$image) continue;
        if ($kind === 'aadhaar' && ($input['aadhaar_masked'] ?? '') !== '1') {
            throw new InvalidArgumentException('Confirm that the Aadhaar photo shows only the last four digits.');
        }
        $images[$kind] = $image;
    }
    return $images;
}

function employee_save_images(int $id, array $images, array $input): void
{
    foreach (['profile', 'aadhaar'] as $kind) {
        if (isset($images[$kind])) {
            db()->prepare('INSERT INTO employee_documents (employee_id,kind,mime,image_data) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE mime=VALUES(mime),image_data=VALUES(image_data)')->execute([$id, $kind, ...$images[$kind]]);
        } elseif (($input['remove_' . $kind] ?? '') === '1') {
            db()->prepare('DELETE FROM employee_documents WHERE employee_id=? AND kind=?')->execute([$id, $kind]);
        }
    }
}

function employee_document_kinds(int $id): array
{
    $stmt = db()->prepare('SELECT kind FROM employee_documents WHERE employee_id=?');
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function employee_save_account(int $id, array $input, array $images): void
{
    $name = employee_field($input, 'name', 120);
    $email = strtolower(employee_field($input, 'email', 160));
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a name and valid email address.');
    }
    $password = is_string($input['password'] ?? null) ? $input['password'] : '';
    $hash = $id === 0 || $password !== '' ? employee_password_hash($password) : null;
    $fields = [$name, $email, employee_field($input, 'designation', 120), employee_field($input, 'phone', 32),
        employee_field($input, 'address', 500), ($input['active'] ?? '') === '1' ? 1 : 0,
        json_encode(employee_permissions($input['permissions'] ?? []), JSON_THROW_ON_ERROR)];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($id === 0) {
            $pdo->prepare('INSERT INTO employees (name,email,designation,phone,address,active,permissions,password_hash) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([...$fields, $hash]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $passwordSql = $hash === null ? '' : ',password_hash=?,must_change_password=1';
            $params = $hash === null ? $fields : [...$fields, $hash];
            $stmt = $pdo->prepare('UPDATE employees SET name=?,email=?,designation=?,phone=?,address=?,active=?,permissions=?,session_version=session_version+1'
                . $passwordSql . ' WHERE id=?');
            $stmt->execute([...$params, $id]);
            if (!$stmt->rowCount()) throw new InvalidArgumentException('Employee account could not be found.');
        }
        employee_save_images($id, $images, $input);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
            throw new InvalidArgumentException('An employee already uses that email address.');
        }
        throw $e;
    }
}

function employee_save_profile(array $employee, array $input, array $images): void
{
    $phone = employee_field($input, 'phone', 32);
    $address = employee_field($input, 'address', 500);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT session_version FROM employees WHERE id=? AND active=1 AND must_change_password=0 FOR UPDATE');
        $stmt->execute([$employee['id']]);
        if ((int) $stmt->fetchColumn() !== (int) $employee['session_version']) {
            throw new InvalidArgumentException('Your session changed. Sign in again to update your profile.');
        }
        $pdo->prepare('UPDATE employees SET phone=?,address=? WHERE id=?')->execute([$phone, $address, $employee['id']]);
        employee_save_images((int) $employee['id'], $images, $input);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
