<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/../includes/dashboard_preferences.php';
require_once __DIR__ . '/../includes/client_auth.php';
header('Cache-Control: no-store, private');
api_require_db();

$admin = admin_user();
$clientPhone = client_current_phone();
$scope = (string) ($_GET['scope'] ?? '');
if (($scope === 'admin' || ($scope === '' && $admin)) && $admin) {
    $ownerType = 'admin';
    $ownerKey = (string) (int) $admin['id'];
    $expectedToken = referral_csrf_token();
} elseif (($scope === 'client' || $scope === '') && $clientPhone !== '') {
    $ownerType = 'client';
    $ownerKey = $clientPhone;
    $expectedToken = client_csrf_token();
} else {
    json_response(['ok' => false, 'error' => 'Please sign in to customize your dashboard.'], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    json_response(['ok' => true] + dashboard_preferences_read($ownerType, $ownerKey));
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['ok' => false, 'error' => 'GET or POST is required.'], 405);
}
$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input) || !is_string($input['csrf_token'] ?? null) || $expectedToken === '' || !hash_equals($expectedToken, $input['csrf_token'])) {
    json_response(['ok' => false, 'error' => 'Your session expired. Refresh and try again.'], 403);
}
json_response(['ok' => true] + dashboard_preferences_save($ownerType, $ownerKey, $input));
