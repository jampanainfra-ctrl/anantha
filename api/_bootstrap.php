<?php
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json; charset=utf-8');

function json_response(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_require_db(): void
{
    if (!db_ready()) {
        json_response(['ok' => false, 'error' => 'The database is temporarily unavailable. Please try again later.'], 503);
    }
}

function api_require_admin(?string $screen = null, string $operation = 'view'): void
{
    require_once __DIR__ . '/../includes/admin_auth.php';
    if (!($screen === null ? admin_user() : staff_for_screen($screen, $operation))) {
        if (employee_user()) json_response(['ok' => false, 'error' => 'You do not have access to this screen.'], 403);
        json_response(['ok' => false, 'error' => 'Admin login required.'], 401);
    }
}
