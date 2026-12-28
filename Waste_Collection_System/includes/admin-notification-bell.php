<?php
$adminNotifications = [];
$adminAccount = current_account();
$adminAccountId = (int) ($adminAccount['id'] ?? 0);
$adminNotificationStatement = $db->prepare(
    "SELECT al.id AS notification_id, al.entity_type, al.entity_id, al.action, al.created_at,
            COALESCE(NULLIF(r.full_name, ''), ua.full_name, 'Resident') AS resident_name,
            (read_notifications.entity_id IS NOT NULL) AS is_read
     FROM activity_logs al
     LEFT JOIN (
         SELECT DISTINCT entity_id
         FROM activity_logs
         WHERE actor_account_id = ?
           AND actor_role = 'admin'
           AND action = 'viewed'
           AND entity_type = 'admin_notification'
     ) AS read_notifications ON read_notifications.entity_id = al.id
     LEFT JOIN user_accounts ua ON ua.id = al.actor_account_id
     LEFT JOIN waste_records wr
       ON al.entity_type = 'waste_record' AND wr.id = al.entity_id
     LEFT JOIN residents r
       ON (al.entity_type = 'resident_profile' AND r.id = al.entity_id)
       OR (al.entity_type = 'waste_record' AND r.id = wr.resident_id)
     WHERE al.actor_role = 'resident'
       AND (
           (al.entity_type = 'waste_record' AND al.action IN ('reported', 'updated'))
           OR (al.entity_type = 'resident_profile' AND al.action = 'updated')
       )
     ORDER BY al.id DESC"
);
$adminNotificationStatement->bind_param('i', $adminAccountId);
$adminNotificationStatement->execute();
$adminNotificationResult = $adminNotificationStatement->get_result();
while ($row = $adminNotificationResult->fetch_assoc()) {
    $isDisposal = $row['entity_type'] === 'waste_record';
    $adminNotifications[] = [
        'id' => (int) $row['notification_id'],
        'resident' => (string) $row['resident_name'],
        'message' => $isDisposal
            ? ($row['action'] === 'updated' ? 'updated a waste disposal' : 'submitted a waste disposal')
            : 'updated their resident card',
        'time' => date('M j, g:i A', strtotime($row['created_at'])),
        'read' => (bool) $row['is_read'],
        'href' => $isDisposal
            ? 'report.php?view_record=' . (int) $row['entity_id'] . '#record-' . (int) $row['entity_id']
            : 'Resident_Registry.php#resident-card-' . (int) $row['entity_id'],
    ];
}
$adminNotificationStatement->close();
$unreadNotifications = array_filter($adminNotifications, static function (array $notification): bool {
    return !$notification['read'];
});
$readNotifications = array_filter($adminNotifications, static function (array $notification): bool {
    return $notification['read'];
});
?>
<details class="admin-notification-bell">
    <summary aria-label="Resident notifications">
        <i class="bi bi-bell-fill" aria-hidden="true"></i>
        <?php if ($unreadNotifications): ?><span class="admin-notification-count"><?php echo count($unreadNotifications); ?></span><?php endif; ?>
    </summary>
    <div class="admin-notification-panel">
        <div class="admin-notification-heading">Resident notifications</div>
        <?php if ($adminNotifications): ?>
            <?php if ($unreadNotifications): ?>
                <div class="admin-notification-section-heading">New</div>
                <?php foreach ($unreadNotifications as $notification): ?>
                    <article class="admin-notification-item">
                        <strong><?php echo h($notification['resident']); ?></strong>
                        <?php echo h($notification['message']); ?>
                        <span class="admin-notification-time"><?php echo h($notification['time']); ?></span>
                        <form class="admin-notification-view-form" method="post" action="notification-view.php">
                            <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                            <input type="hidden" name="notification_id" value="<?php echo $notification['id']; ?>">
                            <button class="admin-notification-view" type="submit">View <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></button>
                        </form>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($readNotifications): ?>
                <div class="admin-notification-section-heading">Already read</div>
                <?php foreach ($readNotifications as $notification): ?>
                    <article class="admin-notification-item is-read">
                        <strong><?php echo h($notification['resident']); ?></strong>
                        <?php echo h($notification['message']); ?>
                        <span class="admin-notification-time"><?php echo h($notification['time']); ?></span>
                        <a class="admin-notification-view" href="<?php echo h($notification['href']); ?>">View again <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php else: ?>
            <div class="admin-notification-empty">No resident notifications yet.</div>
        <?php endif; ?>
    </div>
</details>
