<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');
$residentProfile = current_resident_profile($db);
$currentResidentId = (int) ($residentProfile['resident_id'] ?? 0);
$currentAccountId = (int) current_account()['id'];
log_page_view($db, 'resident', 'residents');

$editErrors = [];
$includeProfile = false;
$includeDisposal = true;
$dateWasCorrected = false;
$editValues = [
    'full_name' => $residentProfile['full_name'] ?? current_account()['full_name'],
    'email' => $residentProfile['email'] ?? current_account()['email'],
    'phone' => $residentProfile['phone'] ?? '',
    'address' => $residentProfile['address'] ?? '',
    'purok' => $residentProfile['purok'] ?? '',
    'household_number' => $residentProfile['household_number'] ?? '',
    'disposal_date' => date('Y-m-d'),
    'waste_type' => 'Biodegradable',
    'weight' => '',
    'items' => '',
];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'save_profile_and_disposal') {
    verify_csrf();
    $editValues = [
        'full_name' => trim((string) ($_POST['full_name'] ?? ($residentProfile['full_name'] ?? current_account()['full_name']))),
        'email' => strtolower(trim((string) ($_POST['email'] ?? ($residentProfile['email'] ?? current_account()['email'])))),
        'phone' => trim((string) ($_POST['phone'] ?? ($residentProfile['phone'] ?? ''))),
        'address' => trim((string) ($_POST['address'] ?? ($residentProfile['address'] ?? ''))),
        'purok' => trim((string) ($_POST['purok'] ?? ($residentProfile['purok'] ?? ''))),
        'household_number' => trim((string) ($_POST['household_number'] ?? ($residentProfile['household_number'] ?? ''))),
        'disposal_date' => trim((string) ($_POST['disposal_date'] ?? date('Y-m-d'))),
        'waste_type' => trim((string) ($_POST['waste_type'] ?? 'Biodegradable')),
        'weight' => trim((string) ($_POST['weight_kg'] ?? '')),
        'items' => trim((string) ($_POST['items'] ?? '')),
    ];
    $includeProfile = ($_POST['include_profile'] ?? '') === '1';
    $includeDisposal = ($_POST['include_disposal'] ?? '') === '1';
    $dateWasCorrected = false;

    if (!$includeProfile && !$includeDisposal) {
        $editErrors['general'][] = 'Choose whether to update your information, submit a disposal report, or do both.';
    }

    if ($includeProfile) {
        if ($editValues['full_name'] === '' || strlen($editValues['full_name']) > 100) $editErrors['full_name'][] = 'Enter a name up to 100 characters.';
        if (!filter_var($editValues['email'], FILTER_VALIDATE_EMAIL) || strlen($editValues['email']) > 100) $editErrors['email'][] = 'Enter a valid email address up to 100 characters.';
        if (strlen($editValues['phone']) > 30) $editErrors['phone'][] = 'Phone number must be 30 characters or fewer.';
        if ($editValues['address'] === '' || strlen($editValues['address']) > 50) $editErrors['address'][] = 'Enter an address up to 50 characters.';
        if (strlen($editValues['purok']) > 80) $editErrors['purok'][] = 'Purok must be 80 characters or fewer.';
        if (strlen($editValues['household_number']) > 80) $editErrors['household_number'][] = 'Household number must be 80 characters or fewer.';
    }

    if ($includeProfile && !$editErrors) {
        $emailCheck = $db->prepare(
            "SELECT id FROM user_accounts WHERE email = ? AND id <> ?
             UNION
             SELECT id FROM residents WHERE email = ? AND id <> ? AND account_status <> 'rejected'
             LIMIT 1"
        );
        $emailCheck->bind_param('sisi', $editValues['email'], $currentAccountId, $editValues['email'], $currentResidentId);
        $emailCheck->execute();
        $duplicateEmail = $emailCheck->get_result()->fetch_assoc();
        $emailCheck->close();
        if ($duplicateEmail) {
            $editErrors['email'][] = 'That email address is already in use.';
        }
    }

    $updatedPurok = $includeProfile
        ? normalized_purok($editValues['purok'])
        : normalized_purok((string) ($residentProfile['purok'] ?? ''));
    if ($includeDisposal) {
        if ($currentResidentId < 1 && !$includeProfile) {
            $editErrors['general'][] = 'Select “Update my personal information” so your disposal can be linked to your account.';
        }
        $disposalDate = DateTimeImmutable::createFromFormat('!Y-m-d', $editValues['disposal_date']);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (!$disposalDate || $disposalDate->format('Y-m-d') !== $editValues['disposal_date']
            || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))
            || $editValues['disposal_date'] > date('Y-m-d')) {
            $editValues['disposal_date'] = date('Y-m-d');
            $dateWasCorrected = true;
        }
        if (!in_array($editValues['waste_type'], ['Biodegradable', 'Recyclable', 'Residual', 'All types'], true)) {
            $editErrors['waste_type'][] = 'Choose a valid scheduled waste type.';
        }
        $weight = filter_var($editValues['weight'], FILTER_VALIDATE_FLOAT);
        if ($weight === false || $weight < 0.01 || $weight > 99999999.99) {
            $editErrors['weight'][] = 'Enter a weight from 0.01 to 99,999,999.99 kg.';
        } else {
            $editValues['weight'] = number_format((float) $weight, 2, '.', '');
        }
        if ($editValues['items'] === '' || strlen($editValues['items']) > 2000) {
            $editErrors['items'][] = 'List the discarded items (up to 2,000 characters).';
        }
        if ($updatedPurok === '') {
            $editErrors['general'][] = 'Update your Purok in personal information before logging a disposal.';
        }
    }

    if (!$editErrors) {
        $profileOriginalValues = [
            'full_name' => (string) ($residentProfile['full_name'] ?? current_account()['full_name']),
            'email' => (string) ($residentProfile['email'] ?? current_account()['email']),
            'phone' => (string) ($residentProfile['phone'] ?? ''),
            'address' => (string) ($residentProfile['address'] ?? ''),
            'purok' => (string) ($residentProfile['purok'] ?? ''),
            'household_number' => (string) ($residentProfile['household_number'] ?? ''),
        ];
        $profileFieldLabels = [
            'full_name' => 'Name',
            'email' => 'Email',
            'phone' => 'Phone',
            'address' => 'Address',
            'purok' => 'Purok',
            'household_number' => 'Household number',
        ];
        $profileChangeDetails = [];
        if ($includeProfile) {
            foreach ($profileFieldLabels as $field => $label) {
                $oldValue = trim($profileOriginalValues[$field]);
                $newValue = trim($field === 'purok' ? $updatedPurok : $editValues[$field]);
                if ($oldValue !== $newValue) {
                    $profileChangeDetails[] = $label . ' changed from "' . $oldValue . '" to "' . $newValue . '"';
                }
            }
        }

        $db->begin_transaction();
        try {
            $disposalResidentId = $currentResidentId;
            if ($includeProfile) {
                $updateAccount = $db->prepare(
                    "UPDATE user_accounts
                     SET full_name = ?, email = ?, phone = ?, address = ?
                     WHERE id = ? AND role = 'resident'"
                );
                $updateAccount->bind_param(
                    'ssssi',
                    $editValues['full_name'],
                    $editValues['email'],
                    $editValues['phone'],
                    $editValues['address'],
                    $currentAccountId
                );
                $updateAccount->execute();
                $updateAccount->close();
            }

            if ($includeProfile && $currentResidentId > 0) {
                $updateResident = $db->prepare(
                    'UPDATE residents
                     SET full_name = ?, email = ?, contact_number = ?, address = ?, purok = ?, household_number = ?
                     WHERE id = ?'
                );
                $updateResident->bind_param(
                    'ssssssi',
                    $editValues['full_name'],
                    $editValues['email'],
                    $editValues['phone'],
                    $editValues['address'],
                    $updatedPurok,
                    $editValues['household_number'],
                    $currentResidentId
                );
                $updateResident->execute();
                $updateResident->close();
                $disposalResidentId = $currentResidentId;
            } elseif ($includeProfile) {
                $insertResident = $db->prepare(
                    "INSERT INTO residents (full_name, address, contact_number, email, purok, household_number, account_status)
                     VALUES (?, ?, ?, ?, ?, ?, 'active')"
                );
                $insertResident->bind_param(
                    'ssssss',
                    $editValues['full_name'],
                    $editValues['address'],
                    $editValues['phone'],
                    $editValues['email'],
                    $updatedPurok,
                    $editValues['household_number']
                );
                $insertResident->execute();
                $disposalResidentId = (int) $insertResident->insert_id;
                $insertResident->close();
                $linkResident = $db->prepare(
                    "UPDATE user_accounts SET resident_id = ?
                     WHERE id = ? AND role = 'resident'"
                );
                $linkResident->bind_param('ii', $disposalResidentId, $currentAccountId);
                $linkResident->execute();
                $linkResident->close();
            }

            if ($profileChangeDetails) {
                log_activity(
                    $db,
                    $currentAccountId,
                    'resident',
                    'updated',
                    'resident_profile',
                    $disposalResidentId,
                    sprintf(
                        'Resident card updated by %s (resident #%d). Changes: %s',
                        $editValues['full_name'],
                        $disposalResidentId,
                        implode('; ', $profileChangeDetails)
                    )
                );
            }
            if ($includeDisposal) {
                $residentNameForLog = $includeProfile
                    ? $editValues['full_name']
                    : (string) ($residentProfile['full_name'] ?? current_account()['full_name']);
                $insertDisposal = $db->prepare(
                    "INSERT INTO waste_records
                        (resident_id, user_account_id, collection_date, purok, waste_type, weight_kg, status, notes)
                     VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)"
                );
                $insertDisposal->bind_param(
                    'iisssds',
                    $disposalResidentId,
                    $currentAccountId,
                    $editValues['disposal_date'],
                    $updatedPurok,
                    $editValues['waste_type'],
                    $editValues['weight'],
                    $editValues['items']
                );
                $insertDisposal->execute();
                $disposalRecordId = (int) $insertDisposal->insert_id;
                $insertDisposal->close();

                log_activity(
                    $db,
                    $currentAccountId,
                    'resident',
                    'reported',
                    'waste_record',
                    $disposalRecordId,
                    sprintf(
                        '%s reported waste disposal for %s in %s (%s, %s kg): %s',
                        $residentNameForLog,
                        $editValues['disposal_date'],
                        $updatedPurok,
                        $editValues['waste_type'],
                        $editValues['weight'],
                        $editValues['items']
                    )
                );
            }
            $db->commit();
            if ($includeProfile) {
                $_SESSION['account']['full_name'] = $editValues['full_name'];
                $_SESSION['account']['email'] = $editValues['email'];
            }
            $successFlags = [];
            if ($includeProfile) $successFlags[] = 'profile_updated=1';
            if ($includeDisposal) $successFlags[] = 'disposal_saved=1';
            if ($dateWasCorrected) $successFlags[] = 'date_corrected=1';
            header('Location: Residents.php?' . implode('&', $successFlags));
            exit;
        } catch (mysqli_sql_exception $error) {
            $db->rollback();
            if ($error->getCode() === 1062) {
                $editErrors['email'][] = 'That email address is already in use.';
            } else {
                throw $error;
            }
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    }
}

$resident = [
    'name' => $residentProfile['full_name'] ?? current_account()['full_name'],
    'initials' => strtoupper(substr($residentProfile['full_name'] ?? current_account()['full_name'], 0, 1)),
    'role' => 'Barangay resident',
    'helper_text' => 'Monitor collections, schedules, and household docs from one place.',
];
$pageHeader = [
    'title' => 'Residents',
    'subtitle' => "Browse resident contact details and today's recorded waste disposal activity.",
];

$formErrors = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'add_resident') {
    verify_csrf();
    $newResident = [
        'full_name' => trim((string) ($_POST['full_name'] ?? '')),
        'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
        'phone' => trim((string) ($_POST['phone'] ?? '')),
        'address' => trim((string) ($_POST['address'] ?? '')),
        'purok' => trim((string) ($_POST['purok'] ?? '')),
        'household_number' => trim((string) ($_POST['household_number'] ?? '')),
    ];
    if ($newResident['full_name'] === '' || strlen($newResident['full_name']) > 100) $formErrors[] = 'Enter a full name up to 100 characters.';
    if (!filter_var($newResident['email'], FILTER_VALIDATE_EMAIL) || strlen($newResident['email']) > 100) $formErrors[] = 'Enter a valid email address up to 100 characters.';
    if ($newResident['address'] === '' || strlen($newResident['address']) > 50) $formErrors[] = 'Enter an address up to 50 characters.';
    if (strlen($newResident['phone']) > 30 || strlen($newResident['purok']) > 80 || strlen($newResident['household_number']) > 80) $formErrors[] = 'Phone, purok, or household number is too long.';

    if (!$formErrors) {
        $emailCheck = $db->prepare("SELECT id FROM residents WHERE email = ? AND account_status <> 'rejected' UNION SELECT id FROM user_accounts WHERE email = ? LIMIT 1");
        $emailCheck->bind_param('ss', $newResident['email'], $newResident['email']);
        $emailCheck->execute();
        $alreadyListed = $emailCheck->get_result()->fetch_assoc();
        $emailCheck->close();
        if ($alreadyListed) {
            $formErrors[] = 'A resident with that email is already listed.';
        } else {
            $addRequest = $db->prepare("INSERT INTO residents (full_name, address, contact_number, email, purok, household_number, account_status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
            $addRequest->bind_param('ssssss', $newResident['full_name'], $newResident['address'], $newResident['phone'], $newResident['email'], $newResident['purok'], $newResident['household_number']);
            $addRequest->execute();
            $requestId = (int) $addRequest->insert_id;
            $addRequest->close();
            log_activity($db, (int) current_account()['id'], 'resident', 'added', 'resident', $requestId, 'Resident added a community resident');
            header('Location: Residents.php?added=1');
            exit;
        }
    }
}

$residents = [];
$result = $db->query(
    "SELECT id, full_name, email, address, contact_number, purok, household_number
     FROM residents
     WHERE account_status = 'active'
     ORDER BY id DESC"
);
while ($row = $result->fetch_assoc()) {
    $residents[] = $row;
}
$residentWasteActivity = [];
    $activityResult = $db->query(
        "SELECT resident_id, collection_date, created_at, waste_type, weight_kg
         FROM waste_records
         WHERE resident_id IS NOT NULL
           AND status = 'collected'
           AND collection_date = CURDATE()
         ORDER BY resident_id, created_at DESC, id DESC"
    );
    while ($activity = $activityResult->fetch_assoc()) {
        $residentWasteActivity[(int) $activity['resident_id']][] = $activity;
}
$ownDisposalRecords = [];
if ($currentResidentId > 0) {
    $ownDisposalsQuery = $db->prepare(
        "SELECT collection_date, waste_type, weight_kg, status
         FROM waste_records
         WHERE resident_id = ? AND user_account_id = ?
         ORDER BY updated_at DESC, id DESC
         LIMIT 1"
    );
    $ownDisposalsQuery->bind_param('ii', $currentResidentId, $currentAccountId);
    $ownDisposalsQuery->execute();
    $ownDisposalRecords = $ownDisposalsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
    $ownDisposalsQuery->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?php echo h($pageHeader['title']); ?> — Barangay Lobogon</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <style>
    :root { --bg-sky: #bce9f3; --bg-road: #939a9e; --surface-white: #fff; --border-light: #e5e7eb; --text-dark: #111827; --text-muted: #6b7280; --green-footer: #008236; --green-title: #00a63e; --green-bright: #00d25b; --green-toggle: #008236; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; font-size: 14px; color: var(--text-dark); background: var(--bg-sky); min-height: 100vh; display: flex; flex-direction: column; }
    .app-shell { display: flex; flex: 1 1 auto; min-height: calc(100vh - 28px); }
    .sidebar { width: 235px; min-width: 235px; background: var(--surface-white); border-right: 1px solid var(--border-light); display: flex; flex-direction: column; justify-content: space-between; padding: 18px 14px 14px; z-index: 20; }
    .brand-box { text-align: center; margin-bottom: 14px; }
    .brand-logo { width: 46px; height: 46px; border-radius: 50%; object-fit: cover; border: 1px solid var(--border-light); margin-bottom: 6px; }
    .brand-title { font-size: 13.5px; font-weight: 700; color: var(--text-dark); margin: 0; line-height: 1.25; }
    .brand-subtitle { font-size: 11px; color: var(--text-muted); margin: 2px 0 0; }
    .nav-list { display: grid; gap: 3px; }
    .nav-link-item { display: flex; align-items: center; justify-content: space-between; padding: 9px 10px; color: #374151; text-decoration: none; border-radius: 7px; font-size: 12px; }
    .nav-link-item:hover { background: #f3f4f6; color: var(--text-dark); }
    .nav-link-item.active { background: #dcfce7; color: var(--green-toggle); font-weight: 700; }
    .nav-left { display: inline-flex; align-items: center; gap: 9px; }
    .nav-left i { font-size: 15px; }
    .nav-badge { min-width: 19px; text-align: center; background: #d1fae5; color: #047857; padding: 1px 6px; border-radius: 999px; font-size: 10px; }
    .sidebar-user-card { border: 1px solid #f1f5f9; border-radius: 10px; padding: 10px; background: #fff; margin-top: 16px; }
    .user-row { display: flex; align-items: center; gap: 9px; margin-bottom: 6px; }
    .user-initials { width: 30px; height: 30px; border-radius: 50%; background: #dbeafe; color: #2563eb; font-size: 11px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .user-name { font-size: 12px; font-weight: 700; line-height: 1.2; }
    .user-role, .user-helper { font-size: 10px; color: var(--text-muted); line-height: 1.35; }
    .user-helper { margin: 0; }
    .main-canvas { flex: 1 1 auto; background: linear-gradient(180deg, var(--bg-sky) 0%, var(--bg-sky) 74%, var(--bg-road) 74%, var(--bg-road) 100%); padding: 32px 24px 42px; display: flex; justify-content: center; align-items: flex-start; overflow-x: hidden; }
    .residents-card-shell { width: 100%; max-width: 960px; background: var(--surface-white); border-radius: 16px; box-shadow: 0 10px 28px rgba(17,24,39,.08); padding: 28px 30px 26px; }
    .page-title-group { display: flex; align-items: center; gap: 14px; margin-bottom: 20px; }
    .title-icon-badge { width: 44px; height: 44px; border-radius: 11px; background: var(--green-bright); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
    .page-title { font-size: 21px; font-weight: 700; color: var(--green-title); margin: 0; line-height: 1.2; }
    .page-subtitle { font-size: 12px; color: var(--text-muted); margin: 2px 0 0; }
    .add-resident-panel { border: 1px solid #d1fae5; border-radius: 12px; background: #f3fbf6; padding: 18px; margin-bottom: 22px; }
    .add-resident-panel h3 { font-size: 16px; color: #087c3d; margin: 0 0 4px; }
    .add-resident-help { color: var(--text-muted); font-size: 12px; margin: 0 0 14px; }
    .request-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .request-fields label { display: block; font-size: 12px; font-weight: 650; margin-bottom: 5px; }
    .request-actions { display: flex; justify-content: flex-end; margin-top: 14px; }
    .directory-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 11px 14px; margin-bottom: 16px; border: 1px solid var(--border-light); border-radius: 9px; color: #374151; }
    .directory-count { color: var(--green-toggle); background: #dcfce7; border-radius: 999px; padding: 4px 10px; font-size: 11px; font-weight: 700; white-space: nowrap; }
    .resident-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 12px; }
    .resident-card { border: 1px solid var(--border-light); border-radius: 10px; padding: 14px; display: flex; align-items: center; gap: 11px; min-width: 0; }
    .resident-avatar { width: 38px; height: 38px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; background: #dcfce7; color: var(--green-toggle); font-weight: 700; }
    .resident-name { font-size: 13px; font-weight: 700; margin: 0; overflow-wrap: anywhere; }
    .resident-address { display: block; color: var(--text-muted); font-size: 11px; margin-top: 3px; }
    .resident-contact { display: block; color: #4b5563; font-size: 11px; margin-top: 3px; overflow-wrap: anywhere; }
    .resident-card-body { min-width: 0; flex: 1; }
    .resident-details { margin-top: 7px; }
    .resident-details summary { display: flex; align-items: center; justify-content: space-between; gap: 8px; list-style: none; cursor: pointer; border-radius: 6px; padding: 6px 8px; background: #f3f4f6; color: #374151; font-size: 11px; font-weight: 650; }
    .resident-details summary::-webkit-details-marker { display: none; }
    .resident-details summary:focus-visible { outline: 2px solid #008236; outline-offset: 2px; }
    .resident-details-arrow { transition: transform 0.15s ease; }
    .resident-details[open] .resident-details-arrow { transform: rotate(180deg); }
    .resident-details-content { padding: 8px 2px 0; }
    .resident-activity { margin-top: 9px; padding-top: 8px; border-top: 1px solid #e5e7eb; font-size: 10px; }
    .resident-activity-title { display: block; color: #087c3d; font-weight: 700; margin-bottom: 4px; }
    .resident-activity-list { display: grid; gap: 3px; color: #4b5563; margin: 0; padding: 0; list-style: none; }
    .resident-activity-list li { line-height: 1.4; }
    .resident-document-link { display: inline-flex; align-items: center; gap: 5px; margin-top: 9px; border: 0; border-radius: 6px; padding: 6px 9px; font-size: 11px; font-weight: 650; text-decoration: none; cursor: pointer; }
    .resident-document-link { background: #e7f6ec; color: #087c3d; }
    .resident-document-link:hover { background: #d1fae5; color: #075b35; }
    .empty-state { color: var(--text-muted); text-align: center; padding: 32px 12px; border: 1px dashed #d1d5db; border-radius: 10px; }
    .bottom-portal-bar { background: var(--green-footer); color: #fff; font-size: 11px; font-weight: 600; padding: 6px 14px; display: flex; align-items: center; gap: 8px; }
    @media (max-width: 991.98px) { .app-shell { flex-direction: column; } .sidebar { width: 100%; min-width: 100%; border-right: 0; border-bottom: 1px solid var(--border-light); } .main-canvas { padding: 20px 14px 28px; } }
    @media (max-width: 575.98px) { .residents-card-shell { padding: 18px 14px; border-radius: 12px; } .page-title { font-size: 18px; } .request-fields { grid-template-columns: 1fr; } }
  </style>
  <link rel="stylesheet" href="../asset/site-background.css">
  <link rel="stylesheet" href="../asset/resident-portal-theme.css">
</head>
<body>
  <div class="app-shell">
    <aside class="sidebar" aria-label="Portal Navigation">
      <div>
        <div class="brand-box">
          <img src="../asset/Logo.png" alt="Barangay Lobogon emblem" class="brand-logo">
          <h1 class="brand-title">Barangay Lobogon</h1>
          <p class="brand-subtitle">Waste collection management</p>
        </div>
        <nav class="nav-list">
          <a href="Dashboard.php" class="nav-link-item"><span class="nav-left"><i class="bi bi-house-door"></i><span>Dashboard</span></span></a>
          <a href="user-collection-schedule.php" class="nav-link-item"><span class="nav-left"><i class="bi bi-calendar3"></i><span>Collection Schedule</span></span></a>
          <a href="Residents.php" class="nav-link-item active" aria-current="page"><span class="nav-left"><i class="bi bi-people"></i><span>Residents</span></span></a>
          <a href="My_Household.php" class="nav-link-item"><span class="nav-left"><i class="bi bi-file-earmark-text"></i><span>My Household</span></span></a>
          <a href="user-profile.php" class="nav-link-item"><span class="nav-left"><i class="bi bi-person"></i><span>Profile</span></span></a>
          <a href="login.php?logout=1" class="nav-link-item"><span class="nav-left"><i class="bi bi-box-arrow-right"></i><span>Log Out</span></span></a>
        </nav>
      </div>
      <div class="sidebar-user-card">
        <div class="user-row"><span class="user-initials"><?php echo h($resident['initials']); ?></span><div><div class="user-name"><?php echo h($resident['name']); ?></div><div class="user-role"><?php echo h($resident['role']); ?></div></div></div>
        <p class="user-helper"><?php echo h($resident['helper_text']); ?></p>
      </div>
    </aside>
    <main class="main-canvas">
      <section class="residents-card-shell" aria-labelledby="residentsHeading">
        <header class="page-title-group">
          <div class="title-icon-badge" aria-hidden="true"><i class="bi bi-people"></i></div>
          <div><h2 class="page-title" id="residentsHeading"><?php echo h($pageHeader['title']); ?></h2><p class="page-subtitle"><?php echo h($pageHeader['subtitle']); ?></p></div>
          <button type="button" class="btn btn-success ms-auto" data-bs-toggle="modal" data-bs-target="#addResidentModal"><i class="bi bi-person-plus me-1"></i>Add Resident</button>
        </header>
        <?php if (isset($_GET['added'])): ?><div class="alert alert-success py-2" role="status"><i class="bi bi-check-circle me-1"></i>Resident added successfully. You can see them in the directory below.</div><?php endif; ?>
        <?php if (isset($_GET['profile_updated'])): ?><div class="alert alert-success py-2" role="status"><i class="bi bi-check-circle me-1"></i>Your updated information is saved on your resident card.</div><?php endif; ?>
        <?php if (isset($_GET['disposal_saved'])): ?><div class="alert alert-success py-2" role="status"><i class="bi bi-check-circle me-1"></i>Your disposal report was saved and sent to the administrator.</div><?php endif; ?>
        <?php if (isset($_GET['date_corrected'])): ?><div class="alert alert-info py-2" role="status">The disposal date was adjusted to today because the submitted date was blank, invalid, or in the future.</div><?php endif; ?>
        <?php if (isset($_GET['photo_uploaded'])): ?><div class="alert alert-success py-2" role="status"><i class="bi bi-check-circle me-1"></i>Your documentation photo has been uploaded to your own profile.</div><?php endif; ?>
        <?php if ($formErrors): ?><div class="alert alert-danger py-2" role="alert">There was a problem adding this resident. Open the form to review the details.</div><?php endif; ?>
        <div class="directory-toolbar"><span><i class="bi bi-person-lines-fill me-2"></i>Resident directory</span><span class="directory-count"><?php echo count($residents); ?> residents</span></div>
        <?php if ($residents): ?>
          <div class="resident-grid">
            <?php foreach ($residents as $row): ?>
              <article class="resident-card">
                <span class="resident-avatar" aria-hidden="true"><?php echo h(strtoupper(substr(trim((string) $row['full_name']), 0, 1))); ?></span>
                <?php if ($currentResidentId > 0 && (int) $row['id'] !== $currentResidentId): ?>
                    <span class="badge text-bg-secondary ms-2" style="font-size:10px;"><i class="bi bi-lock-fill"></i> Locked</span>
                <?php endif; ?>
                <div class="resident-card-body">
                  <h3 class="resident-name"><?php echo h($row['full_name']); ?></h3>
                  <details class="resident-details">
                    <summary>
                      <span><i class="bi bi-card-text me-1"></i>View details</span>
                      <i class="bi bi-chevron-down resident-details-arrow" aria-hidden="true"></i>
                    </summary>
                    <div class="resident-details-content">
                      <span class="resident-address"><?php echo h(trim((string) ($row['address'] ?? '')) ?: 'Barangay Lobogon'); ?></span>
                      <?php if ($currentResidentId > 0 && (int) $row['id'] === $currentResidentId): ?><span class="resident-contact"><i class="bi bi-envelope me-1"></i><?php echo h($row['email']); ?></span><?php endif; ?>
                      <span class="resident-contact"><i class="bi bi-telephone me-1"></i><?php echo h(trim((string) ($row['contact_number'] ?? '')) ?: 'Contact number not provided'); ?></span>
                      <?php if (!empty($row['purok'])): ?><span class="resident-address"><i class="bi bi-geo-alt me-1"></i><?php echo h($row['purok']); ?><?php if (!empty($row['household_number'])): ?> · Household <?php echo h($row['household_number']); ?><?php endif; ?></span><?php endif; ?>
                      <div class="resident-activity" aria-label="Today's waste disposal activity for <?php echo h($row['full_name']); ?>">
                        <span class="resident-activity-title"><i class="bi bi-recycle me-1"></i>Today's disposal activity</span>
                        <?php $cardWasteActivity = $residentWasteActivity[(int) $row['id']] ?? []; ?>
                        <?php if ($cardWasteActivity): ?>
                          <ul class="resident-activity-list">
                            <?php foreach ($cardWasteActivity as $activity): ?>
                              <li><strong><?php echo h($activity['waste_type'] === 'Recycle' ? 'Recyclable' : $activity['waste_type']); ?></strong> · <?php echo h(number_format((float) $activity['weight_kg'], 2)); ?> kg<br><span class="text-secondary"><?php echo h(date('M j, Y', strtotime($activity['collection_date']))); ?> · Recorded <?php echo h(date('g:i A', strtotime($activity['created_at']))); ?></span></li>
                            <?php endforeach; ?>
                          </ul>
                        <?php else: ?>
                          <span class="text-secondary">No disposal recorded today.</span>
                        <?php endif; ?>
                      </div>
                    </div>
                  </details>
                  <?php if ($currentResidentId > 0 && (int) $row['id'] === $currentResidentId): ?>
                  <?php if ($ownDisposalRecords): ?>
                    <div class="resident-activity" aria-label="Your disposal history">
                      <span class="resident-activity-title"><i class="bi bi-recycle me-1"></i>My disposal history</span>
                      <ul class="resident-activity-list">
                        <?php foreach ($ownDisposalRecords as $disposalRecord): ?>
                          <li>
                            <strong><?php echo h($disposalRecord['waste_type'] === 'Recycle' ? 'Recyclable' : $disposalRecord['waste_type']); ?></strong>
                            · <?php echo h(number_format((float) $disposalRecord['weight_kg'], 2)); ?> kg
                            · <?php echo h(date('M j, Y', strtotime($disposalRecord['collection_date']))); ?>
                          </li>
                        <?php endforeach; ?>
                      </ul>
                    </div>
                  <?php endif; ?>
                  <button type="button" class="btn btn-sm btn-outline-success mt-2" data-bs-toggle="modal" data-bs-target="#editResidentModal" aria-label="Edit your account and disposal details">
                    <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit
                  </button>
                  <form method="post" action="My_Household.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                    <input type="hidden" name="action" value="upload_document">
                    <input type="hidden" name="return_to" value="Residents.php">
                    <input class="resident-photo-input visually-hidden" type="file" id="residentPhoto<?php echo (int) $row['id']; ?>" name="document_photo" accept="image/jpeg,image/png,image/webp" required>
                    <label class="resident-document-link" for="residentPhoto<?php echo (int) $row['id']; ?>" aria-label="Choose a documentation photo for your own profile"><i class="bi bi-image"></i>Add my documentation photo</label>
                  </form>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="empty-state"><i class="bi bi-people fs-3 d-block mb-2"></i>No approved residents to display yet.</div>
        <?php endif; ?>
      </section>
      <?php if ($currentResidentId > 0): ?>
      <div class="modal fade" id="editResidentModal" tabindex="-1" aria-labelledby="editResidentTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
          <div class="modal-content border-0 shadow">
            <div class="modal-header bg-success text-white">
              <h2 class="modal-title fs-5" id="editResidentTitle"><i class="bi bi-pencil-square me-2"></i>Edit my details</h2>
              <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" action="Residents.php">
              <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
              <input type="hidden" name="action" value="save_profile_and_disposal">
              <div class="modal-body">
                <?php foreach ($editErrors['general'] ?? [] as $editError): ?>
                  <div class="alert alert-danger py-2" role="alert"><?php echo h($editError); ?></div>
                <?php endforeach; ?>
                <h3 class="h6 text-success">Your information</h3>
                <div class="form-check mb-3">
                  <input class="form-check-input" type="checkbox" id="includeProfile" name="include_profile" value="1"<?php echo $includeProfile ? ' checked' : ''; ?>>
                  <label class="form-check-label fw-semibold" for="includeProfile">Update my personal information</label>
                </div>
                <div class="request-fields">
                  <div>
                    <label for="editResidentName">Full name</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['full_name']) ? ' is-invalid' : ''; ?>" id="editResidentName" name="full_name" data-profile-field data-profile-required maxlength="100"<?php echo $includeProfile ? ' required' : ' disabled'; ?> value="<?php echo h($editValues['full_name']); ?>">
                    <?php foreach ($editErrors['full_name'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editResidentEmail">Email address</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['email']) ? ' is-invalid' : ''; ?>" id="editResidentEmail" type="email" name="email" data-profile-field data-profile-required maxlength="100"<?php echo $includeProfile ? ' required' : ' disabled'; ?> value="<?php echo h($editValues['email']); ?>">
                    <?php foreach ($editErrors['email'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editResidentPhone">Phone number</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['phone']) ? ' is-invalid' : ''; ?>" id="editResidentPhone" name="phone" data-profile-field maxlength="30"<?php echo $includeProfile ? '' : ' disabled'; ?> value="<?php echo h($editValues['phone']); ?>">
                    <?php foreach ($editErrors['phone'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editResidentAddress">Address</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['address']) ? ' is-invalid' : ''; ?>" id="editResidentAddress" name="address" data-profile-field data-profile-required maxlength="50"<?php echo $includeProfile ? ' required' : ' disabled'; ?> value="<?php echo h($editValues['address']); ?>">
                    <?php foreach ($editErrors['address'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editResidentPurok">Purok / Zone</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['purok']) ? ' is-invalid' : ''; ?>" id="editResidentPurok" name="purok" data-profile-field maxlength="80"<?php echo $includeProfile ? '' : ' disabled'; ?> value="<?php echo h($editValues['purok']); ?>">
                    <?php foreach ($editErrors['purok'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editResidentHousehold">Household number</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['household_number']) ? ' is-invalid' : ''; ?>" id="editResidentHousehold" name="household_number" data-profile-field maxlength="80"<?php echo $includeProfile ? '' : ' disabled'; ?> value="<?php echo h($editValues['household_number']); ?>">
                    <?php foreach ($editErrors['household_number'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                </div>
                <hr>
                <h3 class="h6 text-success">Your garbage disposal</h3>
                <p class="text-secondary small">Disposal reporting is selected by default. A date does not need to match a schedule; a blank, invalid, or future date is automatically changed to today.</p>
                <div class="form-check mb-3">
                  <input class="form-check-input" type="checkbox" id="includeDisposal" name="include_disposal" value="1"<?php echo $includeDisposal ? ' checked' : ''; ?>>
                  <label class="form-check-label fw-semibold" for="includeDisposal">Also submit a garbage disposal report</label>
                  <?php foreach ($editErrors['include_disposal'] ?? [] as $editError): ?><div class="text-danger small"><?php echo h($editError); ?></div><?php endforeach; ?>
                </div>
                <div class="request-fields">
                  <div>
                    <label for="editDisposalDate">Disposal date</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['disposal_date']) ? ' is-invalid' : ''; ?>" type="date" id="editDisposalDate" name="disposal_date" data-disposal-field max="<?php echo h(date('Y-m-d')); ?>" value="<?php echo h($editValues['disposal_date']); ?>">
                    <?php if ($dateWasCorrected): ?><div class="form-text text-warning">The date was adjusted to today. Review it before saving.</div><?php endif; ?>
                    <?php foreach ($editErrors['disposal_date'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editDisposalType">Scheduled waste type</label>
                    <select class="form-select form-select-sm<?php echo isset($editErrors['waste_type']) ? ' is-invalid' : ''; ?>" id="editDisposalType" name="waste_type" data-disposal-field data-disposal-required>
                     <?php foreach (['Biodegradable', 'Recyclable', 'Residual', 'All types'] as $wasteType): ?>
                      <option value="<?php echo h($wasteType); ?>"<?php echo $editValues['waste_type'] === $wasteType ? ' selected' : ''; ?>><?php echo h($wasteType); ?></option>
                    <?php endforeach; ?>
                    </select>
                    <?php foreach ($editErrors['waste_type'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div>
                    <label for="editDisposalWeight">Weight (kg)</label>
                    <input class="form-control form-control-sm<?php echo isset($editErrors['weight']) ? ' is-invalid' : ''; ?>" type="number" id="editDisposalWeight" name="weight_kg" data-disposal-field data-disposal-required min="0.01" max="99999999.99" step="0.01" value="<?php echo h($editValues['weight']); ?>" required>
                    <?php foreach ($editErrors['weight'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                  <div style="grid-column: 1 / -1;">
                    <label for="editDisposalItems">Garbage items under this scheduled waste type</label>
                    <textarea class="form-control form-control-sm<?php echo isset($editErrors['items']) ? ' is-invalid' : ''; ?>" id="editDisposalItems" name="items" data-disposal-field data-disposal-required rows="3" maxlength="2000" placeholder="List each item, for example: vegetable scraps, cardboard, plastic bottles"><?php echo h($editValues['items']); ?></textarea>
                    <?php foreach ($editErrors['items'] ?? [] as $editError): ?><div class="invalid-feedback d-block"><?php echo h($editError); ?></div><?php endforeach; ?>
                  </div>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success"><i class="bi bi-check2-circle me-1"></i>Save my changes</button>
              </div>
            </form>
          </div>
        </div>
      </div>
      <?php endif; ?>
      <div class="modal fade" id="addResidentModal" tabindex="-1" aria-labelledby="addResidentTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content border-0 shadow">
            <div class="modal-header bg-success text-white">
              <h2 class="modal-title fs-5" id="addResidentTitle"><i class="bi bi-person-plus me-2"></i>Add Resident</h2>
              <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" action="Residents.php">
              <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
              <input type="hidden" name="action" value="add_resident">
              <div class="modal-body">
                <p class="text-secondary small">Fill in the new resident's community information. This adds a directory record and does not create a login account.</p>
                <?php foreach ($formErrors as $formError): ?><div class="alert alert-danger py-2" role="alert"><?php echo h($formError); ?></div><?php endforeach; ?>
                <div class="request-fields">
                  <div><label for="newResidentName">Full name</label><input class="form-control form-control-sm" id="newResidentName" name="full_name" maxlength="100" required value="<?php echo h($newResident['full_name'] ?? ''); ?>"></div>
                  <div><label for="newResidentEmail">Email address</label><input class="form-control form-control-sm" id="newResidentEmail" type="email" name="email" maxlength="100" required value="<?php echo h($newResident['email'] ?? ''); ?>"></div>
                  <div><label for="newResidentPhone">Phone number</label><input class="form-control form-control-sm" id="newResidentPhone" name="phone" maxlength="30" value="<?php echo h($newResident['phone'] ?? ''); ?>"></div>
                  <div><label for="newResidentAddress">Address</label><input class="form-control form-control-sm" id="newResidentAddress" name="address" maxlength="50" required value="<?php echo h($newResident['address'] ?? ''); ?>"></div>
                  <div><label for="newResidentPurok">Purok / Zone</label><input class="form-control form-control-sm" id="newResidentPurok" name="purok" maxlength="80" placeholder="Purok - 1" value="<?php echo h($newResident['purok'] ?? ''); ?>"></div>
                  <div><label for="newResidentHousehold">Household number</label><input class="form-control form-control-sm" id="newResidentHousehold" name="household_number" maxlength="80" value="<?php echo h($newResident['household_number'] ?? ''); ?>"></div>
                </div>
              </div>
              <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="bi bi-person-plus me-1"></i>Add Resident</button></div>
            </form>
          </div>
        </div>
      </div>
    </main>
  </div>
  <footer class="bottom-portal-bar"><span>|</span><span>Resident Front-End Portal</span></footer>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    document.querySelectorAll('.resident-photo-input').forEach(function (input) {
      input.addEventListener('change', function () {
        if (input.files && input.files.length > 0) input.form.submit();
      });
    });
    var includeDisposalCheckbox = document.getElementById('includeDisposal');
    var includeProfileCheckbox = document.getElementById('includeProfile');
    if (includeProfileCheckbox) {
      var updateProfileFields = function () {
        document.querySelectorAll('[data-profile-field]').forEach(function (field) {
          field.disabled = !includeProfileCheckbox.checked;
          field.required = includeProfileCheckbox.checked && field.hasAttribute('data-profile-required');
        });
      };
      includeProfileCheckbox.addEventListener('change', updateProfileFields);
      updateProfileFields();
    }
    if (includeDisposalCheckbox) {
      var updateDisposalFields = function () {
        document.querySelectorAll('[data-disposal-field]').forEach(function (field) {
          field.disabled = !includeDisposalCheckbox.checked;
          field.required = includeDisposalCheckbox.checked && field.hasAttribute('data-disposal-required');
        });
      };
      includeDisposalCheckbox.addEventListener('change', updateDisposalFields);
      updateDisposalFields();
    }
  </script>
  <?php if ($formErrors): ?><script>document.addEventListener('DOMContentLoaded', function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('addResidentModal')).show(); });</script><?php endif; ?>
  <?php if ($editErrors && $currentResidentId > 0): ?>
    <script>
      document.addEventListener('DOMContentLoaded', function () {
        var editModal = document.getElementById('editResidentModal');
        editModal.addEventListener('shown.bs.modal', function () {
          var invalidField = editModal.querySelector('.is-invalid');
          if (invalidField) invalidField.focus();
        }, { once: true });
        bootstrap.Modal.getOrCreateInstance(editModal).show();
      });
    </script>
  <?php endif; ?>
<script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
