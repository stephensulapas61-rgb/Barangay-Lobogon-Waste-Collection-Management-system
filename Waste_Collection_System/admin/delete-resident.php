<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

verify_csrf();
$residentId = filter_input(INPUT_POST, 'resident_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$residentId) {
    header('Location: Resident_Household.php?delete_error=1');
    exit;
}

$documentNames = [];
$transactionStarted = false;
try {
    $findResident = $db->prepare('SELECT full_name FROM residents WHERE id = ? LIMIT 1');
    $findResident->bind_param('i', $residentId);
    $findResident->execute();
    $resident = $findResident->get_result()->fetch_assoc();
    $findResident->close();
    if (!$resident) {
        header('Location: Resident_Household.php?delete_error=1');
        exit;
    }

    $findDocuments = $db->prepare('SELECT stored_name FROM resident_documents WHERE resident_id = ?');
    $findDocuments->bind_param('i', $residentId);
    $findDocuments->execute();
    $documentResult = $findDocuments->get_result();
    while ($document = $documentResult->fetch_assoc()) {
        if (preg_match('/^[a-f0-9]{64}\.(jpg|png|webp)$/', $document['stored_name'])) {
            $documentNames[] = $document['stored_name'];
        }
    }
    $findDocuments->close();

    $db->begin_transaction();
    $transactionStarted = true;

    $deleteTokens = $db->prepare(
        'DELETE art FROM account_remember_tokens art
         JOIN user_accounts ua ON ua.id = art.user_account_id
         WHERE ua.resident_id = ? AND ua.role = \'resident\''
    );
    $deleteTokens->bind_param('i', $residentId);
    $deleteTokens->execute();
    $deleteTokens->close();

    $disableAccount = $db->prepare(
        "UPDATE user_accounts SET resident_id = NULL, status = 'inactive'
         WHERE resident_id = ? AND role = 'resident'"
    );
    $disableAccount->bind_param('i', $residentId);
    $disableAccount->execute();
    $disableAccount->close();

    $deleteDocuments = $db->prepare('DELETE FROM resident_documents WHERE resident_id = ?');
    $deleteDocuments->bind_param('i', $residentId);
    $deleteDocuments->execute();
    $deleteDocuments->close();

    $account = current_account();
    log_activity($db, (int) $account['id'], 'admin', 'deleted', 'resident', $residentId, 'Resident deleted: ' . $resident['full_name']);

    $deleteResident = $db->prepare('DELETE FROM residents WHERE id = ?');
    $deleteResident->bind_param('i', $residentId);
    $deleteResident->execute();
    $deleteResident->close();

    $db->commit();
    $transactionStarted = false;
} catch (Throwable $error) {
    if ($transactionStarted) $db->rollback();
    header('Location: Resident_Household.php?delete_error=1');
    exit;
}

$uploadDirectory = realpath(__DIR__ . '/../uploads/resident_documents');
if ($uploadDirectory !== false) {
    foreach ($documentNames as $storedName) {
        $path = $uploadDirectory . DIRECTORY_SEPARATOR . $storedName;
        if (is_file($path)) @unlink($path);
    }
}

header('Location: Resident_Household.php?deleted=1');
exit;
