<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');
log_page_view($db, 'admin', 'resident_registry');

$editForm = [
    'id' => '',
    'full_name' => '',
    'contact_number' => '',
    'address' => '',
    'purok' => '',
    'household_number' => '',
];
$editErrors = [];
$editingResidentId = 0;

$communityResidents = [];
$result = $db->query(
    "SELECT r.id, r.full_name, r.email, r.contact_number, r.address, r.purok, r.household_number,
            r.created_at, CASE WHEN ua.id IS NULL THEN 'Directory only' ELSE 'Account created' END AS account_access
     FROM residents r
     LEFT JOIN user_accounts ua ON ua.resident_id = r.id AND ua.role = 'resident'
     WHERE r.account_status = 'active'
     ORDER BY r.id DESC"
);
while ($row = $result->fetch_assoc()) $communityResidents[] = $row;

$residentCardChanges = [];
$residentCardChangesById = [];
$result = $db->query(
    "SELECT al.entity_id AS resident_id, r.full_name AS resident_name,
            ua.full_name AS actor_name, al.details, al.created_at
     FROM activity_logs al
     LEFT JOIN residents r ON r.id = al.entity_id
     LEFT JOIN user_accounts ua ON ua.id = al.actor_account_id
     WHERE al.actor_role = 'resident'
       AND al.action = 'updated'
       AND al.entity_type = 'resident_profile'
     ORDER BY al.id DESC
     LIMIT 10"
);
while ($row = $result->fetch_assoc()) {
    $residentCardChanges[] = $row;
    $changedResidentId = (int) $row['resident_id'];
    if ($changedResidentId > 0) $residentCardChangesById[$changedResidentId] = true;
}

$frontEndAdditions = [];
$result = $db->query(
    "SELECT r.id AS resident_id, r.full_name AS resident_name, ua.full_name AS added_by, al.created_at
     FROM activity_logs al
     JOIN residents r ON r.id = al.entity_id
     LEFT JOIN user_accounts ua ON ua.id = al.actor_account_id
     WHERE al.actor_role = 'resident' AND al.action = 'added' AND al.entity_type = 'resident'
     ORDER BY al.created_at DESC
     LIMIT 10"
);
while ($row = $result->fetch_assoc()) $frontEndAdditions[] = $row;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'update_resident') {
    verify_csrf();
    $editForm = [
        'id' => trim((string) ($_POST['resident_id'] ?? '')),
        'full_name' => trim((string) ($_POST['full_name'] ?? '')),
        'contact_number' => trim((string) ($_POST['contact_number'] ?? '')),
        'address' => trim((string) ($_POST['address'] ?? '')),
        'purok' => trim((string) ($_POST['purok'] ?? '')),
        'household_number' => trim((string) ($_POST['household_number'] ?? '')),
    ];
    $editingResidentId = (int) filter_var($editForm['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editingResidentId < 1) $editErrors[] = 'Choose a valid resident to edit.';
    if ($editForm['full_name'] === '' || strlen($editForm['full_name']) > 100) $editErrors[] = 'Enter a resident name up to 100 characters.';
    if ($editForm['contact_number'] !== '' && strlen($editForm['contact_number']) > 30) $editErrors[] = 'Contact number must be at most 30 characters.';
    if ($editForm['address'] === '' || strlen($editForm['address']) > 50) $editErrors[] = 'Enter an address up to 50 characters.';
    if (strlen($editForm['purok']) > 80 || strlen($editForm['household_number']) > 80) $editErrors[] = 'Purok and household number must be at most 80 characters.';

    if (!$editErrors) {
        $residentCheck = $db->prepare("SELECT id FROM residents WHERE id = ? AND account_status = 'active' LIMIT 1");
        $residentCheck->bind_param('i', $editingResidentId);
        $residentCheck->execute();
        $isActiveResident = (bool) $residentCheck->get_result()->fetch_assoc();
        $residentCheck->close();
        if (!$isActiveResident) $editErrors[] = 'The selected resident is no longer active.';
    }

    if (!$editErrors) {
        $account = current_account();
        $accountId = (int) $account['id'];
        $db->begin_transaction();
        try {
            $updateResident = $db->prepare(
                "UPDATE residents
                 SET full_name = ?, contact_number = ?, address = ?, purok = NULLIF(?, ''),
                     household_number = NULLIF(?, '')
                 WHERE id = ? AND account_status = 'active'"
            );
            $updateResident->bind_param(
                'sssssi',
                $editForm['full_name'],
                $editForm['contact_number'],
                $editForm['address'],
                $editForm['purok'],
                $editForm['household_number'],
                $editingResidentId
            );
            $updateResident->execute();
            $updateResident->close();

            $updateAccountName = $db->prepare("UPDATE user_accounts SET full_name = ? WHERE resident_id = ? AND role = 'resident'");
            $updateAccountName->bind_param('si', $editForm['full_name'], $editingResidentId);
            $updateAccountName->execute();
            $updateAccountName->close();

            log_activity($db, $accountId, 'admin', 'updated', 'resident', $editingResidentId, 'Updated resident contact and household information');
            $db->commit();
            header('Location: Resident_Registry.php?updated=1');
            exit;
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    }
}

// Handle approval of a front-end added resident
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'approve_resident') {
    verify_csrf();
    $rid = (int) ($_POST['resident_id'] ?? 0);
    if ($rid > 0) {
        $stmt = $db->prepare("UPDATE residents SET account_status = 'active' WHERE id = ?");
        $stmt->bind_param('i', $rid);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
        // Remove from front-end additions list so it no longer shows as pending
        $del = $db->prepare("DELETE FROM activity_logs WHERE entity_type = 'resident' AND entity_id = ? AND action = 'added' AND actor_role = 'resident'");
        $del->bind_param('i', $rid);
        $del->execute();
        $del->close();
        if ($changed) {
            $account = current_account();
            log_activity($db, (int) $account['id'], 'admin', 'approved', 'resident', $rid, 'Approved a resident community addition');
        }
    }
    header('Location: Resident_Registry.php?approved=1');
    exit;
}

// Handle removal of a resident from the community
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_resident') {
    verify_csrf();
    $rid = (int) ($_POST['resident_id'] ?? 0);
    if ($rid > 0) {
        $stmt = $db->prepare("UPDATE residents SET account_status = 'inactive' WHERE id = ?");
        $stmt->bind_param('i', $rid);
        $stmt->execute();
        $changed = $stmt->affected_rows > 0;
        $stmt->close();
        if ($changed) {
            $account = current_account();
            log_activity($db, (int) $account['id'], 'admin', 'removed', 'resident', $rid, 'Removed a resident from the active community');
        }
    }
    header('Location: Resident_Registry.php?removed=1');
    exit;
}

$todayWasteByResident = [];
$todayWasteResult = $db->query(
    "SELECT resident_id, collection_date, created_at, waste_type, weight_kg
     FROM waste_records
     WHERE resident_id IS NOT NULL AND status = 'collected' AND collection_date = CURDATE()
     ORDER BY resident_id, created_at DESC, id DESC"
);
while ($wasteRow = $todayWasteResult->fetch_assoc()) {
    $todayWasteByResident[(int) $wasteRow['resident_id']][] = $wasteRow;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Resident Registry - Barangay Lobogon Admin</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="../asset/admin-sidebar.css" rel="stylesheet">
    <style>
        body { margin: 0; background: #dff2f8; color: #111827; font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; }
        .registry-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 26px; box-shadow: 0 10px 28px #0f172a12; }
        .registry-header { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 20px; }
        .registry-header h1 { font-size: 24px; margin: 0; font-weight: 750; }
        .registry-header p { color: #64748b; margin: 5px 0 0; }
        .review-count { background: #fef3c7; color: #92400e; border-radius: 999px; padding: 6px 12px; font-size: 13px; font-weight: 700; white-space: nowrap; }
        .request-table th { white-space: nowrap; font-size: 12px; color: #475569; }
        .request-table td { vertical-align: middle; font-size: 13px; }
        .review-actions { display: flex; gap: 7px; }
        .review-actions .btn { min-height: 36px; }
        .registry-details summary { display: inline-flex; align-items: center; gap: 7px; cursor: pointer; color: #087c3d; font-size: 12px; font-weight: 650; list-style: none; }
        .registry-details summary::-webkit-details-marker { display: none; }
        .registry-details summary:focus-visible { outline: 2px solid #087c3d; outline-offset: 2px; }
        .registry-details[open] .details-arrow { transform: rotate(180deg); }
        .details-arrow { transition: transform 0.15s ease; }
        .resident-edit-form { min-width: 240px; }
        @media (max-width: 575px) { .registry-card { padding: 18px 14px; } .registry-header { align-items: flex-start; flex-direction: column; } }
    </style>
    <link rel="stylesheet" href="../asset/site-background.css">
    <link rel="stylesheet" href="../asset/admin-portal-theme.css">
    <link rel="stylesheet" href="../asset/admin-notification-bell.css">
</head>
<body>
<div class="admin-feature-layout">
    <?php $adminSidebarActive = 'residents'; require __DIR__ . '/../includes/admin-sidebar.php'; ?>
    <main class="admin-feature-main">
        <section class="registry-card" aria-labelledby="registryTitle">
            <header class="registry-header">
                <div><h1 id="registryTitle">Resident Registry</h1><p>Manage resident details, contact information, and today's recorded disposal activity.</p></div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <?php require __DIR__ . '/../includes/admin-notification-bell.php'; ?>
                    <?php if ($frontEndAdditions): ?><span class="review-count"><i class="bi bi-bell-fill me-1"></i><?php echo count($frontEndAdditions); ?> front-end additions</span><?php endif; ?>
                    <a class="btn btn-success" href="add-resident.php"><i class="bi bi-person-plus me-1"></i>New Resident</a>
                </div>
            </header>
            <?php if (isset($_GET['added'])): ?><div class="alert alert-success py-2" role="status">New resident added. They are now listed in the community directory below.</div><?php endif; ?>
<?php if (isset($_GET['approved'])): ?><div class="alert alert-success py-2" role="status">Resident approved and added to the community.</div><?php endif; ?>
<?php if (isset($_GET['removed'])): ?><div class="alert alert-danger py-2" role="status">Resident removed from the community.</div><?php endif; ?>
            <?php if (isset($_GET['updated'])): ?><div class="alert alert-success py-2" role="status">Resident details updated successfully.</div><?php endif; ?>
            <?php foreach ($editErrors as $editError): ?><div class="alert alert-danger py-2" role="alert"><?php echo h($editError); ?></div><?php endforeach; ?>
            <?php if ($frontEndAdditions): ?>
                <div class="alert alert-info py-2" role="status"><i class="bi bi-bell me-1"></i>Residents have added community members from the front end. Recent additions are listed here and in the directory.</div>
                <div class="table-responsive mb-4">
                    <table class="table table-sm request-table align-middle mb-0">
                        <thead><tr><th>New community resident</th><th>Added by resident</th><th>Date added</th><th>Review</th></tr></thead>
                        <tbody>
                        <?php foreach ($frontEndAdditions as $addition): ?>
                            <tr id="resident-card-<?php echo (int) $addition['resident_id']; ?>">
                                <td><strong><?php echo h($addition['resident_name']); ?></strong></td>
                                <td><?php echo h($addition['added_by'] ?: 'Resident account'); ?></td>
                                <td><?php echo h(date('M j, Y g:i A', strtotime($addition['created_at']))); ?></td>
                                <td>
                                    <form method="post" action="Resident_Registry.php">
                                        <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                        <input type="hidden" name="resident_id" value="<?php echo (int) $addition['resident_id']; ?>">
                                        <input type="hidden" name="action" value="approve_resident">
                                        <button class="btn btn-success btn-sm" type="submit"><i class="bi bi-check-lg"></i> Approved</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <hr class="my-4">
            <h2 class="h5 mb-3">Residents in the Community <span class="text-secondary">(<?php echo count($communityResidents); ?>)</span></h2>
            <?php if ($communityResidents): ?>
                <div class="table-responsive">
                    <table class="table table-hover request-table align-middle mb-0">
                        <thead><tr><th>Resident</th><th>Resident Details</th><th>Today's Disposal</th><th>Portal Access</th><th class="text-end">Manage</th></tr></thead>
                        <tbody>
                        <?php foreach ($communityResidents as $resident): ?>
                            <?php
                                $residentId = (int) $resident['id'];
                                $todayWasteLogs = $todayWasteByResident[$residentId] ?? [];
                                $residentEditValues = $editingResidentId === $residentId ? $editForm : $resident;
                            ?>
                            <tr id="resident-card-<?php echo $residentId; ?>">
                                <td>
                                    <strong><?php echo h($resident['full_name']); ?></strong>
                                    <?php if (isset($residentCardChangesById[$residentId])): ?><br><span class="badge text-bg-warning mt-1"><i class="bi bi-bell-fill me-1" aria-hidden="true"></i>Card updated</span><?php endif; ?>
                                    <br><span class="text-secondary"><?php echo h($resident['email']); ?></span>
                                </td>
                                <td>
                                    <details class="registry-details">
                                        <summary><span>View details</span><i class="bi bi-chevron-down details-arrow" aria-hidden="true"></i></summary>
                                        <div class="small mt-2">
                                            <div><strong>Contact:</strong> <?php echo h($resident['contact_number'] ?: 'Not provided'); ?></div>
                                            <div><strong>Address:</strong> <?php echo h($resident['address']); ?></div>
                                            <div><strong>Purok / Zone:</strong> <?php echo h($resident['purok'] ?: 'Not provided'); ?></div>
                                            <div><strong>Household:</strong> <?php echo h($resident['household_number'] ?: '—'); ?></div>
                                        </div>
                                    </details>
                                </td>
                                <td>
                                    <details class="registry-details">
                                        <summary><span><?php echo $todayWasteLogs ? 'View ' . count($todayWasteLogs) . ' record(s)' : 'No disposal recorded today'; ?></span><i class="bi bi-chevron-down details-arrow" aria-hidden="true"></i></summary>
                                        <div class="small mt-2">
                                            <?php if ($todayWasteLogs): ?>
                                                <?php foreach ($todayWasteLogs as $wasteLog): ?>
                                                    <div class="mb-2">
                                                        <strong><?php echo h($wasteLog['waste_type'] === 'Recycle' ? 'Recyclable' : $wasteLog['waste_type']); ?></strong> · <?php echo h(number_format((float) $wasteLog['weight_kg'], 2)); ?> kg<br>
                                                        <span class="text-secondary"><?php echo h(date('M j, Y', strtotime($wasteLog['collection_date']))); ?> · Recorded <?php echo h(date('g:i A', strtotime($wasteLog['created_at']))); ?></span>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <span class="text-secondary">There are no waste records for this resident today.</span>
                                            <?php endif; ?>
                                            <a class="btn btn-outline-success btn-sm mt-1" href="report.php?resident_id=<?php echo $residentId; ?>"><i class="bi bi-plus-circle me-1"></i>Record disposal</a>
                                        </div>
                                    </details>
                                </td>
                                <td><span class="badge <?php echo $resident['account_access'] === 'Account created' ? 'text-bg-success' : 'text-bg-secondary'; ?>"><?php echo h($resident['account_access']); ?></span></td>
                                <td class="text-end">
                                    <details class="registry-details text-start">
                                        <summary><span>Edit details</span><i class="bi bi-chevron-down details-arrow" aria-hidden="true"></i></summary>
                                        <form method="post" action="Resident_Registry.php" class="resident-edit-form mt-2">
                                            <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                            <input type="hidden" name="action" value="update_resident">
                                            <input type="hidden" name="resident_id" value="<?php echo $residentId; ?>">
                                            <div class="mb-2"><label class="form-label small mb-1" for="editResidentName<?php echo $residentId; ?>">Full name</label><input class="form-control form-control-sm" id="editResidentName<?php echo $residentId; ?>" name="full_name" maxlength="100" required value="<?php echo h($residentEditValues['full_name']); ?>"></div>
                                            <div class="mb-2"><label class="form-label small mb-1" for="editResidentPhone<?php echo $residentId; ?>">Contact number</label><input class="form-control form-control-sm" id="editResidentPhone<?php echo $residentId; ?>" name="contact_number" maxlength="30" value="<?php echo h($residentEditValues['contact_number']); ?>"></div>
                                            <div class="mb-2"><label class="form-label small mb-1" for="editResidentAddress<?php echo $residentId; ?>">Address</label><input class="form-control form-control-sm" id="editResidentAddress<?php echo $residentId; ?>" name="address" maxlength="50" required value="<?php echo h($residentEditValues['address']); ?>"></div>
                                            <div class="mb-2"><label class="form-label small mb-1" for="editResidentPurok<?php echo $residentId; ?>">Purok / Zone</label><input class="form-control form-control-sm" id="editResidentPurok<?php echo $residentId; ?>" name="purok" maxlength="80" value="<?php echo h($residentEditValues['purok']); ?>"></div>
                                            <div class="mb-2"><label class="form-label small mb-1" for="editResidentHousehold<?php echo $residentId; ?>">Household number</label><input class="form-control form-control-sm" id="editResidentHousehold<?php echo $residentId; ?>" name="household_number" maxlength="80" value="<?php echo h($residentEditValues['household_number']); ?>"></div>
                                            <button class="btn btn-success btn-sm" type="submit"><i class="bi bi-save me-1"></i>Save</button>
                                        </form>
                                    </details>
                                    <form method="post" action="Resident_Registry.php" class="mt-2" onsubmit="return confirm('Remove this resident from the community?')">
                                        <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                        <input type="hidden" name="resident_id" value="<?php echo $residentId; ?>">
                                        <input type="hidden" name="action" value="remove_resident">
                                        <button class="btn btn-outline-danger btn-sm" type="submit"><i class="bi bi-trash me-1"></i>Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="text-secondary py-3">No approved residents are listed yet.</div>
            <?php endif; ?>
            <a class="btn btn-outline-secondary btn-sm mt-3" href="Resident_Household.php"><i class="bi bi-house-heart me-1"></i>Household overview</a>
        </section>
    </main>
</div>
<script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
