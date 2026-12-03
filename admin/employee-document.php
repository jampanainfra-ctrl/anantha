<?php
require_once __DIR__ . '/../includes/admin_auth.php';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
$staff = require_staff('employee-profile');
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$kind = $_GET['kind'] ?? '';
if (!$id || !in_array($kind, ['profile', 'aadhaar'], true)
    || (isset($staff['permissions']) && ((int) $staff['id'] !== $id || $staff['must_change_password']))) {
    http_response_code(404);
    exit('Employee photo not found.');
}
ensure_employee_schema();
$stmt = db()->prepare('SELECT mime,image_data FROM employee_documents WHERE employee_id=? AND kind=?');
$stmt->execute([$id, $kind]);
$image = $stmt->fetch();
if (!$image || !in_array($image['mime'], ['image/jpeg', 'image/png'], true)) {
    http_response_code(404);
    exit('Employee photo not found.');
}
header('Content-Type: ' . $image['mime']);
header('Content-Disposition: inline; filename="employee-photo.' . ($image['mime'] === 'image/png' ? 'png' : 'jpg') . '"');
header('Content-Length: ' . strlen($image['image_data']));
if ($method === 'GET') echo $image['image_data'];
