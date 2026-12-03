<?php
require_once __DIR__ . '/private-image-upload.php';

function ensure_vendor_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS vendors (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        vendor_name VARCHAR(120) NOT NULL,
        business_name VARCHAR(160) NOT NULL DEFAULT '',
        service_category VARCHAR(100) NOT NULL,
        phone VARCHAR(32) NOT NULL DEFAULT '',
        email VARCHAR(160) NOT NULL DEFAULT '',
        gstin CHAR(15) DEFAULT NULL,
        aadhaar_last_four CHAR(4) DEFAULT NULL,
        address VARCHAR(500) NOT NULL DEFAULT '',
        notes TEXT NOT NULL,
        status ENUM('active','inactive','pending') NOT NULL DEFAULT 'active',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_vendors_service_status (service_category, status),
        KEY idx_vendors_name (vendor_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS vendor_documents (
        vendor_id INT UNSIGNED NOT NULL,
        kind ENUM('profile','gst','aadhaar','pan') NOT NULL,
        mime VARCHAR(24) NOT NULL,
        image_data MEDIUMBLOB NOT NULL,
        PRIMARY KEY (vendor_id, kind),
        FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
}

function vendor_document_labels(): array
{
    return ['profile' => 'Vendor photo', 'gst' => 'GST certificate', 'aadhaar' => 'Masked Aadhaar', 'pan' => 'PAN card'];
}

function vendor_document_kinds(int $id): array
{
    $stmt = db()->prepare('SELECT kind FROM vendor_documents WHERE vendor_id=?');
    $stmt->execute([$id]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function vendor_uploaded_documents(array $files, array $input): array
{
    $documents = [];
    foreach (vendor_document_labels() as $kind => $label) {
        $image = private_image_upload($files['document_' . $kind] ?? [], $label);
        if (!$image) continue;
        if ($kind === 'aadhaar' && ($input['aadhaar_masked'] ?? '') !== '1') {
            throw new InvalidArgumentException('Confirm that the Aadhaar image shows only the last four digits.');
        }
        $documents[$kind] = $image;
    }
    return $documents;
}

function vendor_statuses(): array
{
    return ['active' => 'Active', 'inactive' => 'Inactive', 'pending' => 'Pending'];
}

function vendor_categories(): array
{
    return ['Electrical & Power', 'Event Lighting', 'Carpentry', 'Decor & Florals', 'Catering', 'Sound & DJ',
        'Photography & Video', 'Tent & Furniture Rental', 'Transport', 'Security', 'Cleaning'];
}

function vendor_input(array $input): array
{
    $vendor = [];
    foreach (['vendor_name', 'business_name', 'service_category', 'phone', 'email', 'gstin', 'aadhaar_last_four', 'address', 'notes', 'status'] as $field) {
        $vendor[$field] = is_string($input[$field] ?? null) ? trim($input[$field]) : '';
    }
    $vendor['gstin'] = strtoupper($vendor['gstin']);
    return $vendor;
}

function vendor_find(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM vendors WHERE id=?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function vendor_save(int $id, array $vendor, array $documents = [], array $remove = []): void
{
    foreach (['vendor_name' => 'vendor name', 'service_category' => 'service category'] as $field => $label) {
        if ($vendor[$field] === '') throw new InvalidArgumentException('Enter the ' . $label . '.');
    }
    foreach (['vendor_name'=>120, 'business_name'=>160, 'service_category'=>100, 'phone'=>32, 'email'=>160, 'address'=>500, 'notes'=>2000] as $field => $limit) {
        if (mb_strlen($vendor[$field]) > $limit) {
            throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $field)) . " must be $limit characters or fewer.");
        }
    }
    if ($vendor['email'] !== '' && !filter_var($vendor['email'], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    if ($vendor['phone'] !== '' && (!preg_match('/\A\+?[0-9 ().-]+\z/', $vendor['phone'])
        || !preg_match('/\A[0-9]{7,15}\z/', preg_replace('/\D/', '', $vendor['phone'])))) {
        throw new InvalidArgumentException('Enter a valid phone number.');
    }
    if ($vendor['gstin'] !== '' && !preg_match('/\A[0-9]{2}[A-Z0-9]{13}\z/', $vendor['gstin'])) {
        throw new InvalidArgumentException('Enter a 15-character GSTIN starting with its two-digit state code.');
    }
    if ($vendor['aadhaar_last_four'] !== '' && !preg_match('/\A[0-9]{4}\z/', $vendor['aadhaar_last_four'])) {
        throw new InvalidArgumentException('Enter only the last four digits of Aadhaar.');
    }
    if (!isset(vendor_statuses()[$vendor['status']])) throw new InvalidArgumentException('Select a valid vendor status.');

    $values = [$vendor['vendor_name'], $vendor['business_name'], $vendor['service_category'], $vendor['phone'], $vendor['email'],
        $vendor['gstin'] ?: null, $vendor['aadhaar_last_four'] === '' ? null : $vendor['aadhaar_last_four'],
        $vendor['address'], $vendor['notes'], $vendor['status']];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($id === 0) {
            $pdo->prepare('INSERT INTO vendors (vendor_name, business_name, service_category, phone, email, gstin, aadhaar_last_four, address, notes, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute($values);
            $id = (int) $pdo->lastInsertId();
        } else {
            $stmt = $pdo->prepare('UPDATE vendors SET vendor_name=?, business_name=?, service_category=?, phone=?, email=?, gstin=?,
                aadhaar_last_four=?, address=?, notes=?, status=? WHERE id=?');
            $stmt->execute([...$values, $id]);
            if (!$stmt->rowCount() && !vendor_find($id)) throw new InvalidArgumentException('Vendor record could not be found.');
        }
        foreach (array_keys(vendor_document_labels()) as $kind) {
            if (isset($documents[$kind])) {
                $pdo->prepare('INSERT INTO vendor_documents (vendor_id, kind, mime, image_data) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE mime=VALUES(mime), image_data=VALUES(image_data)')
                    ->execute([$id, $kind, ...$documents[$kind]]);
            } elseif (in_array($kind, $remove, true)) {
                $pdo->prepare('DELETE FROM vendor_documents WHERE vendor_id=? AND kind=?')->execute([$id, $kind]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
