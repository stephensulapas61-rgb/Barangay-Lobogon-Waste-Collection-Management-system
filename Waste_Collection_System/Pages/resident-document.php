<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');

$documentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$residentProfile = current_resident_profile($db);
$residentId = (int) ($residentProfile['resident_id'] ?? 0);
if (!$documentId || $residentId < 1) {
    http_response_code(404);
    exit('Document not found.');
}

$statement = $db->prepare('SELECT stored_name, mime_type FROM resident_documents WHERE id = ? AND resident_id = ? LIMIT 1');
$statement->bind_param('ii', $documentId, $residentId);
$statement->execute();
$document = $statement->get_result()->fetch_assoc();
$statement->close();

$allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
if (!$document || !in_array($document['mime_type'], $allowedTypes, true) || !preg_match('/^[a-f0-9]{64}\.(jpg|png|webp)$/', $document['stored_name'])) {
    http_response_code(404);
    exit('Document not found.');
}

$documentPath = __DIR__ . '/../uploads/resident_documents/' . $document['stored_name'];
if (!is_file($documentPath)) {
    http_response_code(404);
    exit('Document not found.');
}

header('Content-Type: ' . $document['mime_type']);
header('Content-Length: ' . (string) filesize($documentPath));
header('Content-Disposition: inline; filename="resident-document"');
header('X-Content-Type-Options: nosniff');
readfile($documentPath);
