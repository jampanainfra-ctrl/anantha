<?php
require_once __DIR__ . '/includes/client_auth.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') client_redirect('client-dashboard.php');
$provided = (string) ($_POST['csrf_token'] ?? '');
if ($provided === '' || !hash_equals(client_csrf_token(), $provided)) {
    http_response_code(403);
    exit('Your sign-out request expired. Please refresh and try again.');
}
client_clear_session();
session_regenerate_id(true);
client_redirect('client-login.php');
