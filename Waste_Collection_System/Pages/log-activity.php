<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

verify_csrf();
$allowedActions = [
    'document_preview_added' => 'Resident previewed a household document upload; the file was not saved.',
    'document_preview_removed' => 'Resident removed a household document preview; no saved file was changed.',
];
$action = $_POST['action'] ?? '';
if (!is_string($action) || !isset($allowedActions[$action])) {
    http_response_code(400);
    exit('Invalid activity.');
}

log_activity($db, (int) current_account()['id'], 'resident', $action, 'household_document', null, $allowedActions[$action]);
http_response_code(204);
