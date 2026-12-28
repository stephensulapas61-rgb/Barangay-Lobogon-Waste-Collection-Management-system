<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}

verify_csrf();
$notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($notificationId === false) {
    http_response_code(400);
    exit('Invalid notification.');
}

$notificationLookup = $db->prepare(
    "SELECT entity_type, entity_id
     FROM activity_logs
     WHERE id = ?
       AND actor_role = 'resident'
       AND (
           (entity_type = 'waste_record' AND action IN ('reported', 'updated'))
           OR (entity_type = 'resident_profile' AND action = 'updated')
       )
     LIMIT 1"
);
$notificationLookup->bind_param('i', $notificationId);
$notificationLookup->execute();
$notification = $notificationLookup->get_result()->fetch_assoc();
$notificationLookup->close();

if (!$notification || (int) ($notification['entity_id'] ?? 0) < 1) {
    http_response_code(404);
    exit('Notification not found.');
}

$accountId = (int) current_account()['id'];
$readStatus = $db->prepare(
    "SELECT id
     FROM activity_logs
     WHERE actor_account_id = ?
       AND actor_role = 'admin'
       AND action = 'viewed'
       AND entity_type = 'admin_notification'
       AND entity_id = ?
     LIMIT 1"
);
$readStatus->bind_param('ii', $accountId, $notificationId);
$readStatus->execute();
$alreadyRead = (bool) $readStatus->get_result()->fetch_assoc();
$readStatus->close();

if (!$alreadyRead) {
    log_activity(
        $db,
        $accountId,
        'admin',
        'viewed',
        'admin_notification',
        $notificationId,
        'Marked resident notification as read'
    );
}

$entityId = (int) $notification['entity_id'];
$destination = $notification['entity_type'] === 'waste_record'
    ? 'report.php?view_record=' . $entityId . '#record-' . $entityId
    : 'Resident_Registry.php#resident-card-' . $entityId;
header('Location: ' . $destination);
exit;
