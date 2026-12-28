<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');
$residentProfile = current_resident_profile($db);
$currentResidentId = (int) ($residentProfile['resident_id'] ?? 0);
$currentAccountId = (int) current_account()['id'];
$residentZone = normalized_purok((string) ($residentProfile['purok'] ?? ''));
log_page_view($db, 'resident', 'collection_schedule');

$disposalErrors = [];
$disposalValues = [
    'date' => date('Y-m-d'),
    'waste_type' => 'Biodegradable',
    'weight' => '',
    'items' => '',
];
$editingRecordId = 0;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if (!in_array($action, ['create_disposal', 'update_disposal'], true)) {
        http_response_code(400);
        exit('Invalid disposal action.');
    }

    $disposalValues = [
        'date' => trim((string) ($_POST['collection_date'] ?? '')),
        'waste_type' => trim((string) ($_POST['waste_type'] ?? '')),
        'weight' => trim((string) ($_POST['weight_kg'] ?? '')),
        'items' => trim((string) ($_POST['items'] ?? '')),
    ];
    $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($action === 'update_disposal') {
        if ($recordId === false) {
            http_response_code(400);
            exit('Invalid disposal record.');
        }
        $editingRecordId = (int) $recordId;
        $ownership = $db->prepare(
            'SELECT id FROM waste_records
             WHERE id = ? AND resident_id = ? AND user_account_id = ?
             LIMIT 1'
        );
        $ownership->bind_param('iii', $editingRecordId, $currentResidentId, $currentAccountId);
        $ownership->execute();
        $ownsRecord = (bool) $ownership->get_result()->fetch_assoc();
        $ownership->close();
        if (!$ownsRecord) {
            http_response_code(404);
            exit('Disposal record not found.');
        }
    } elseif ($recordId !== false) {
        http_response_code(400);
        exit('Invalid disposal record.');
    }

    if ($currentResidentId < 1 || $residentZone === '') {
        $disposalErrors[] = 'Your account must be linked to a resident profile with a Purok before you can log waste disposal.';
    }
    $disposalDate = DateTimeImmutable::createFromFormat('!Y-m-d', $disposalValues['date']);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$disposalDate || $disposalDate->format('Y-m-d') !== $disposalValues['date']
        || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))
        || $disposalValues['date'] > date('Y-m-d')) {
        $disposalErrors[] = 'Choose a valid disposal date that is not in the future.';
    }
    if (!in_array($disposalValues['waste_type'], ['Biodegradable', 'Recyclable', 'Residual'], true)) {
        $disposalErrors[] = 'Choose a valid waste type.';
    }
    $weight = filter_var($disposalValues['weight'], FILTER_VALIDATE_FLOAT);
    if ($weight === false || $weight < 0.01 || $weight > 99999999.99) {
        $disposalErrors[] = 'Enter a weight from 0.01 to 99,999,999.99 kg.';
    } else {
        $disposalValues['weight'] = number_format((float) $weight, 2, '.', '');
    }
    if ($disposalValues['items'] === '' || strlen($disposalValues['items']) > 2000) {
        $disposalErrors[] = 'List the discarded items (up to 2,000 characters).';
    }

    if (!$disposalErrors) {
        $scheduleCheck = $db->prepare(
            "SELECT id
             FROM collection_schedule
             WHERE zone = ? AND collection_date = ?
               AND (waste_type = ? OR (? = 'Recyclable' AND waste_type = 'Recycle'))
               AND LOWER(status) <> 'cancelled'
             LIMIT 1"
        );
        $scheduleCheck->bind_param(
            'ssss',
            $residentZone,
            $disposalValues['date'],
            $disposalValues['waste_type'],
            $disposalValues['waste_type']
        );
        $scheduleCheck->execute();
        $hasSchedule = (bool) $scheduleCheck->get_result()->fetch_assoc();
        $scheduleCheck->close();
        if (!$hasSchedule) {
            $disposalErrors[] = 'The date and waste type must match a non-cancelled collection schedule for your Purok.';
        }
    }

    if (!$disposalErrors) {
        $residentName = (string) ($residentProfile['full_name'] ?? current_account()['full_name']);
        $db->begin_transaction();
        try {
            if ($action === 'create_disposal') {
                $insert = $db->prepare(
                    "INSERT INTO waste_records
                        (resident_id, user_account_id, collection_date, purok, waste_type, weight_kg, status, notes)
                     VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)"
                );
                $insert->bind_param(
                    'iisssds',
                    $currentResidentId,
                    $currentAccountId,
                    $disposalValues['date'],
                    $residentZone,
                    $disposalValues['waste_type'],
                    $disposalValues['weight'],
                    $disposalValues['items']
                );
                $insert->execute();
                $recordId = (int) $insert->insert_id;
                $insert->close();
                $activityAction = 'reported';
                $notice = 'disposal_saved';
            } else {
                $update = $db->prepare(
                    'UPDATE waste_records
                     SET collection_date = ?, waste_type = ?, weight_kg = ?, notes = ?
                     WHERE id = ? AND resident_id = ? AND user_account_id = ?'
                );
                $update->bind_param(
                    'ssdsiii',
                    $disposalValues['date'],
                    $disposalValues['waste_type'],
                    $disposalValues['weight'],
                    $disposalValues['items'],
                    $editingRecordId,
                    $currentResidentId,
                    $currentAccountId
                );
                $update->execute();
                $update->close();
                $recordId = $editingRecordId;
                $activityAction = 'updated';
                $notice = 'disposal_updated';
            }
            log_activity(
                $db,
                $currentAccountId,
                'resident',
                $activityAction,
                'waste_record',
                $recordId,
                sprintf(
                    '%s %s waste disposal for %s in %s (%s, %s kg): %s',
                    $residentName,
                    $action === 'create_disposal' ? 'reported' : 'updated',
                    $disposalValues['date'],
                    $residentZone,
                    $disposalValues['waste_type'],
                    $disposalValues['weight'],
                    $disposalValues['items']
                )
            );
            $db->commit();
            header('Location: user-collection-schedule.php?' . $notice . '=1#disposal-entry');
            exit;
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    }
} elseif (isset($_GET['edit'])) {
    $requestedRecordId = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requestedRecordId === false) {
        http_response_code(400);
        exit('Invalid disposal record.');
    }
    $editQuery = $db->prepare(
        'SELECT id, collection_date, waste_type, weight_kg, notes
         FROM waste_records
         WHERE id = ? AND resident_id = ? AND user_account_id = ?
         LIMIT 1'
    );
    $editQuery->bind_param('iii', $requestedRecordId, $currentResidentId, $currentAccountId);
    $editQuery->execute();
    $editRecord = $editQuery->get_result()->fetch_assoc();
    $editQuery->close();
    if (!$editRecord) {
        http_response_code(404);
        exit('Disposal record not found.');
    }
    $editingRecordId = (int) $editRecord['id'];
    $disposalValues = [
        'date' => $editRecord['collection_date'],
        'waste_type' => $editRecord['waste_type'] === 'Recycle' ? 'Recyclable' : $editRecord['waste_type'],
        'weight' => (string) $editRecord['weight_kg'],
        'items' => (string) ($editRecord['notes'] ?? ''),
    ];
}

// Resident schedule page
$portalTitle = "Barangay Lobogon";
$portalSubtitle = "Waste collection management";
$activeRole = "resident";
$activePage = "schedule";
$householdBadgeCount = 0;

$resident = [
    "name" => $residentProfile['full_name'] ?? current_account()['full_name'],
    "initials" => strtoupper(substr($residentProfile['full_name'] ?? current_account()['full_name'], 0, 1)),
    "role" => "Barangay resident",
    "helper_text" => "Monitor collections, schedules, and household docs from one place."
];

$pageHeader = [
    "title" => "Collection Schedule",
    "subtitle" => "View collection dates published for all Puroks by your barangay administrator."
];

$selectedType = trim((string) ($_GET['type'] ?? 'All Waste Types'));
$typeResult = $db->query('SELECT DISTINCT waste_type FROM collection_schedule ORDER BY waste_type');
$types = ['All Waste Types'];
while ($typeRow = $typeResult->fetch_assoc()) {
    $type = $typeRow['waste_type'] === 'Recycle' ? 'Recyclable' : $typeRow['waste_type'];
    if (!in_array($type, $types, true)) {
        $types[] = $type;
    }
}
if (!in_array($selectedType, $types, true)) $selectedType = 'All Waste Types';

$scheduleQuery = $db->prepare(
    "SELECT collection_date, start_time, end_time, zone, waste_type, status
     FROM collection_schedule
     WHERE (? = 'All Waste Types' OR waste_type = ? OR (? = 'Recyclable' AND waste_type = 'Recycle'))
     ORDER BY collection_date, start_time, id"
);
$scheduleQuery->bind_param('sss', $selectedType, $selectedType, $selectedType);
$scheduleQuery->execute();
$scheduleRows = $scheduleQuery->get_result()->fetch_all(MYSQLI_ASSOC);
$scheduleQuery->close();
$schedules = [];
foreach ($scheduleRows as $row) {
    $schedules[] = [
        'date_value' => $row['collection_date'],
        'date' => date('F j, Y', strtotime($row['collection_date'])),
        'day' => date('l', strtotime($row['collection_date'])),
        'time' => ($row['start_time'] ? date('g:ia', strtotime($row['start_time'])) : '7:00am') . ' - ' . ($row['end_time'] ? date('g:ia', strtotime($row['end_time'])) : '12:00pm'),
        'purok' => $row['zone'],
        'type' => $row['waste_type'] === 'Recycle' ? 'Recyclable' : $row['waste_type'],
        'status' => ucfirst(strtolower($row['status'])),
    ];
}
$filteredSchedules = $schedules;
if (isset($_GET['purok']) || isset($_GET['type'])) {
    $filterDetails = 'Schedule filters: zone=all; type=' . $selectedType;
    log_activity($db, (int) current_account()['id'], 'resident', 'filtered', 'collection_schedule', null, $filterDetails);
}

$ownRecords = [];
if ($currentResidentId > 0) {
    $recordsQuery = $db->prepare(
        'SELECT id, collection_date, waste_type, weight_kg, status, notes, updated_at
         FROM waste_records
         WHERE resident_id = ? AND user_account_id = ?
         ORDER BY collection_date DESC, id DESC
         LIMIT 20'
    );
    $recordsQuery->bind_param('ii', $currentResidentId, $currentAccountId);
    $recordsQuery->execute();
    $ownRecords = $recordsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
    $recordsQuery->close();
}

$reminder = [
    "title" => "Collection Reminder",
    "message" => "Residents are notified to put out segregated waste before 7:00am on the scheduled collection date."
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?php echo htmlspecialchars($portalTitle); ?> — Collection Schedule</title>

  <!-- Bootstrap 5.3.3 CSS CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <!-- Bootstrap Icons 1.11.3 CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-sky: #bce9f3;
      --bg-road: #939a9e;
      --surface-white: #ffffff;
      --border-light: #e5e7eb;
      --border-filter: #d1d5db;
      --text-dark: #111827;
      --text-body: #374151;
      --text-muted: #6b7280;
      --green-dark: #007d34;
      --green-footer: #008236;
      --green-title: #00a63e;
      --green-bright: #00d25b;
      --green-toggle: #008236;
      --green-soft: #dcfce7;
      --mint-banner: #bbf7d0;
      --pill-rescheduled-bg: #fef3c7;
      --pill-rescheduled-text: #d97706;
      --pill-completed-bg: #dcfce7;
      --pill-completed-text: #166534;
      --pill-upcoming-bg: #e5e7eb;
      --pill-upcoming-text: #4b5563;
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
      font-size: 14px;
      color: var(--text-dark);
      background-color: var(--bg-sky);
      min-height: 100vh;
      display: flex;
      flex-direction: column;
    }

    /* Main Split Layout */
    .app-shell {
      display: flex;
      flex: 1 1 auto;
      min-height: calc(100vh - 28px);
    }

    /* Left Sidebar */
    .sidebar {
      width: 235px;
      min-width: 235px;
      background-color: var(--surface-white);
      border-right: 1px solid var(--border-light);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 18px 14px 14px;
      z-index: 20;
    }

    .brand-box {
      text-align: center;
      margin-bottom: 14px;
    }

    .brand-logo {
      width: 46px;
      height: 46px;
      border-radius: 50%;
      object-fit: cover;
      border: 1px solid var(--border-light);
      margin-bottom: 6px;
    }

    .brand-title {
      font-size: 13.5px;
      font-weight: 700;
      color: var(--text-dark);
      margin: 0;
      line-height: 1.25;
    }

    .brand-subtitle {
      font-size: 11px;
      color: var(--text-muted);
      margin: 2px 0 0;
    }

    /* Resident / Admin Switcher */
    .role-toggle {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 6px;
      background-color: #f3f9f5;
      border: 1px solid #d1fae5;
      border-radius: 9px;
      padding: 4px;
      margin-bottom: 12px;
    }

    .role-btn {
      border-radius: 6px;
      padding: 5px 8px;
      font-size: 12px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      text-decoration: none;
      transition: all 0.15s ease;
    }

    .role-btn.is-active {
      background-color: var(--green-toggle);
      color: #ffffff;
    }

    .role-btn:not(.is-active) {
      background-color: transparent;
      color: var(--text-body);
    }

    /* Search Input */
    .search-input-wrap {
      margin-bottom: 12px;
    }

    .search-input {
      width: 100%;
      height: 33px;
      border: 1px solid var(--border-light);
      border-radius: 7px;
      padding: 0 10px;
      font-size: 12px;
      color: var(--text-body);
      background-color: var(--surface-white);
    }

    .search-input::placeholder {
      color: #9ca3af;
    }

    .search-input:focus {
      outline: none;
      border-color: var(--green-bright);
      box-shadow: 0 0 0 2px rgba(0, 210, 91, 0.14);
    }

    /* Sidebar Navigation */
    .nav-list {
      display: flex;
      flex-direction: column;
      gap: 4px;
    }

    .nav-link-item {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 8px 11px;
      border-radius: 7px;
      font-size: 12.5px;
      font-weight: 500;
      color: var(--text-body);
      text-decoration: none;
      transition: background-color 0.15s ease, color 0.15s ease;
    }

    .nav-link-item .nav-left {
      display: flex;
      align-items: center;
      gap: 9px;
    }

    .nav-link-item i {
      font-size: 14px;
    }

    .nav-link-item:hover:not(.active):not(.admin-link) {
      background-color: #f3f4f6;
      color: var(--text-dark);
    }

    .nav-link-item.active {
      background-color: var(--green-bright);
      color: #ffffff;
      font-weight: 600;
    }

    .nav-link-item.admin-link {
      color: var(--green-dark);
      font-weight: 600;
    }

    .nav-badge {
      background-color: var(--green-soft);
      color: var(--green-dark);
      font-size: 10.5px;
      font-weight: 700;
      padding: 1px 7px;
      border-radius: 999px;
      line-height: 1.4;
    }

    /* Sidebar Bottom User Card */
    .sidebar-user-card {
      border: 1px solid #f1f5f9;
      border-radius: 10px;
      padding: 10px;
      background-color: #ffffff;
      margin-top: 16px;
    }

    .user-row {
      display: flex;
      align-items: center;
      gap: 9px;
      margin-bottom: 6px;
    }

    .user-initials {
      width: 30px;
      height: 30px;
      border-radius: 50%;
      background-color: #dbeafe;
      color: #2563eb;
      font-size: 11px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .user-name {
      font-size: 12px;
      font-weight: 700;
      color: var(--text-dark);
      line-height: 1.2;
    }

    .user-role {
      font-size: 10.5px;
      color: var(--text-muted);
      line-height: 1.2;
    }

    .user-helper {
      font-size: 10px;
      color: var(--text-muted);
      line-height: 1.35;
      margin: 0;
    }

    /* Right Main Canvas (Two-Tone Sky + Ground Backdrop) */
    .main-canvas {
      flex: 1 1 auto;
      background: linear-gradient(180deg, var(--bg-sky) 0%, var(--bg-sky) 74%, var(--bg-road) 74%, var(--bg-road) 100%);
      padding: 32px 24px 42px;
      display: flex;
      justify-content: center;
      align-items: flex-start;
      overflow-x: hidden;
    }

    .schedule-card-shell {
      width: 100%;
      max-width: 960px;
      background-color: var(--surface-white);
      border-radius: 16px;
      box-shadow: 0 10px 28px rgba(17, 24, 39, 0.08);
      padding: 28px 30px 26px;
    }

    /* Header Section */
    .page-title-group {
      display: flex;
      align-items: center;
      gap: 14px;
      margin-bottom: 20px;
    }

    .title-icon-badge {
      width: 44px;
      height: 44px;
      border-radius: 11px;
      background-color: var(--green-bright);
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 20px;
      flex-shrink: 0;
    }

    .page-title {
      font-size: 21px;
      font-weight: 700;
      color: var(--green-title);
      margin: 0;
      line-height: 1.2;
    }

    .page-subtitle {
      font-size: 12px;
      color: var(--text-muted);
      margin: 2px 0 0;
    }

    /* Filter Bar + Legend */
    .filter-toolbar {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 14px;
      margin-bottom: 18px;
    }

    .filter-boxes {
      display: flex;
      flex-wrap: wrap;
      gap: 12px;
    }

    .filter-box {
      border: 1px solid var(--border-filter);
      border-radius: 8px;
      padding: 6px 12px;
      background-color: var(--surface-white);
      min-width: 118px;
    }

    .filter-box-label {
      display: block;
      font-size: 10px;
      color: var(--text-muted);
      line-height: 1.2;
      margin-bottom: 2px;
    }

    .filter-select {
      border: none;
      background: transparent;
      font-size: 12.5px;
      font-weight: 600;
      color: var(--text-dark);
      padding: 0 18px 0 0;
      width: 100%;
      cursor: pointer;
      appearance: none;
      -webkit-appearance: none;
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' fill='%23111827' viewBox='0 0 16 16'%3E%3Cpath fill-rule='evenodd' d='M1.646 4.646a.5.5 0 0 1 .708 0L8 10.293l5.646-5.647a.5.5 0 0 1 .708.708l-6 6a.5.5 0 0 1-.708 0l-6-6a.5.5 0 0 1 0-.708z'/%3E%3C/svg%3E");
      background-repeat: no-repeat;
      background-position: right 0 center;
      background-size: 11px;
    }

    .filter-select:focus {
      outline: none;
    }

    .legend-group {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 14px;
      font-size: 11.5px;
      font-weight: 500;
      color: var(--text-body);
    }

    .legend-item {
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }

    .legend-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      display: inline-block;
    }

    /* Schedule Table */
    .table-wrapper {
      border: 1px solid var(--border-light);
      border-radius: 10px;
      overflow: hidden;
    }

    .schedule-table {
      width: 100%;
      border-collapse: collapse;
      margin: 0;
      font-size: 12px;
    }

    .schedule-table thead th {
      background-color: var(--green-dark);
      color: #ffffff;
      font-weight: 600;
      font-size: 12px;
      padding: 11px 16px;
      border: none;
      white-space: nowrap;
    }

    .schedule-table tbody td {
      padding: 11.5px 16px;
      border-bottom: 1px solid #f1f5f9;
      color: var(--text-body);
      vertical-align: middle;
      white-space: nowrap;
    }

    .schedule-table tbody tr:last-child td {
      border-bottom: none;
    }

    .schedule-table tbody tr:hover {
      background-color: #f9fafb;
    }

    .col-date {
      font-weight: 700;
      color: var(--text-dark);
    }

    .col-day,
    .col-time {
      color: var(--text-muted);
    }

    .col-purok {
      font-weight: 600;
      color: var(--text-dark);
    }

    .waste-type-cell {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      font-weight: 500;
      color: var(--text-dark);
    }

    .bio-dot {
      width: 9px;
      height: 9px;
      border-radius: 50%;
      background-color: #16a34a;
      display: inline-block;
    }

    /* Status Badges */
    .status-badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-width: 86px;
      padding: 3.5px 12px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 600;
      line-height: 1.3;
    }

    .status-rescheduled {
      background-color: var(--pill-rescheduled-bg);
      color: var(--pill-rescheduled-text);
    }

    .status-completed {
      background-color: var(--pill-completed-bg);
      color: var(--pill-completed-text);
    }

    .status-cancelled {
      background-color: #ffedd5;
      color: #c2410c;
    }

    .status-upcoming {
      background-color: var(--pill-upcoming-bg);
      color: var(--pill-upcoming-text);
    }

    /* Collection Reminder Banner */
    .reminder-banner {
      background-color: var(--mint-banner);
      border: 1px solid #86efac;
      border-radius: 10px;
      padding: 13px 16px;
      display: flex;
      align-items: center;
      gap: 12px;
      margin-top: 20px;
    }

    .reminder-bell {
      width: 30px;
      height: 30px;
      border-radius: 8px;
      background-color: var(--green-bright);
      color: #facc15;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 14px;
      flex-shrink: 0;
    }

    .reminder-title {
      font-size: 12px;
      font-weight: 700;
      color: var(--text-dark);
      margin: 0;
    }

    .reminder-text {
      font-size: 11.5px;
      color: var(--text-body);
      margin: 1px 0 0;
    }

    /* Bottom Footer Strip */
    .bottom-portal-bar {
      background-color: var(--green-footer);
      color: #ffffff;
      font-size: 11px;
      font-weight: 600;
      padding: 6px 14px;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    /* Responsive Breakpoints */
    @media (max-width: 991.98px) {
      .app-shell {
        flex-direction: column;
      }

      .sidebar {
        width: 100%;
        min-width: 100%;
        border-right: none;
        border-bottom: 1px solid var(--border-light);
      }

      .main-canvas {
        padding: 20px 14px 28px;
      }
    }

    @media (max-width: 575.98px) {
      .schedule-card-shell {
        padding: 18px 14px;
        border-radius: 12px;
      }

      .page-title {
        font-size: 18px;
      }
    }
  </style>
<link rel="stylesheet" href="../asset/site-background.css">
<link rel="stylesheet" href="../asset/resident-portal-theme.css">
</head>
<body>

  <div class="app-shell">
    <!-- Left Navigation Sidebar -->
    <aside class="sidebar" aria-label="Portal Navigation">
      <div>
        <div class="brand-box">
          <img
            src="../asset/Logo.png"
            alt="<?php echo htmlspecialchars($portalTitle); ?> emblem"
            class="brand-logo"
          />
          <h1 class="brand-title"><?php echo htmlspecialchars($portalTitle); ?></h1>
          <p class="brand-subtitle"><?php echo htmlspecialchars($portalSubtitle); ?></p>
        </div>

        <nav class="nav-list" id="sidebarNavList">
          <a href="Dashboard.php" class="nav-link-item">
            <span class="nav-left">
              <i class="bi bi-house-door"></i>
              <span>Dashboard</span>
            </span>
          </a>
          <a href="user-collection-schedule.php" class="nav-link-item active" aria-current="page">
            <span class="nav-left">
              <i class="bi bi-calendar3"></i>
              <span>Collection Schedule</span>
            </span>
          </a>
          <a href="Residents.php" class="nav-link-item">
            <span class="nav-left"><i class="bi bi-people"></i><span>Residents</span></span>
          </a>
          <a href="My_Household.php" class="nav-link-item">
            <span class="nav-left">
              <i class="bi bi-file-earmark-text"></i>
              <span>My Household</span>
            </span>
            <span class="nav-badge"><?php echo (int) $householdBadgeCount; ?></span>
          </a>
          <a href="user-profile.php" class="nav-link-item">
            <span class="nav-left">
              <i class="bi bi-person"></i>
              <span>Profile</span>
            </span>
          </a>
          <a href="login.php?logout=1" class="nav-link-item">
            <span class="nav-left"><i class="bi bi-box-arrow-right"></i><span>Log Out</span></span>
          </a>
        </nav>
      </div>

      <div class="sidebar-user-card">
        <div class="user-row">
          <span class="user-initials"><?php echo htmlspecialchars($resident["initials"]); ?></span>
          <div>
            <div class="user-name"><?php echo htmlspecialchars($resident["name"]); ?></div>
            <div class="user-role"><?php echo htmlspecialchars($resident["role"]); ?></div>
          </div>
        </div>
        <p class="user-helper"><?php echo htmlspecialchars($resident["helper_text"]); ?></p>
      </div>
    </aside>

    <!-- Main Content Area -->
    <main class="main-canvas">
      <section class="schedule-card-shell" aria-labelledby="scheduleHeading">

        <!-- Title Row -->
        <header class="page-title-group">
          <div class="title-icon-badge" aria-hidden="true">
            <i class="bi bi-calendar3"></i>
          </div>
          <div>
            <h2 class="page-title" id="scheduleHeading"><?php echo htmlspecialchars($pageHeader["title"]); ?></h2>
            <p class="page-subtitle"><?php echo htmlspecialchars($pageHeader["subtitle"]); ?></p>
          </div>
        </header>

        <?php if (isset($_GET['disposal_saved'])): ?>
          <div class="alert alert-success py-2" role="status">Your disposal was recorded. The administrator can review the items you listed.</div>
        <?php elseif (isset($_GET['disposal_updated'])): ?>
          <div class="alert alert-success py-2" role="status">Your disposal record was updated and the administrator has been notified.</div>
        <?php endif; ?>
        <?php foreach ($disposalErrors as $disposalError): ?>
          <div class="alert alert-danger py-2" role="alert"><?php echo h($disposalError); ?></div>
        <?php endforeach; ?>

        <!-- Filter Controls & Category Legend -->
        <form method="GET" class="filter-toolbar" aria-label="Schedule Filters">
          <div class="filter-boxes">
            <div class="filter-box">
              <span class="filter-box-label">Schedule Coverage</span>
              <span class="fw-semibold">All Puroks</span>
            </div>

            <div class="filter-box">
              <label for="typeFilter" class="filter-box-label">Waste Category</label>
              <select id="typeFilter" name="type" class="filter-select" onchange="this.form.submit()">
                <?php
                foreach ($types as $type):
                ?>
                  <option value="<?php echo htmlspecialchars($type); ?>" <?php echo $selectedType === $type ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($type); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="legend-group" aria-label="Waste Category Legend">
            <span class="legend-item">
              <span class="legend-dot" style="background-color: #16a34a;"></span>
              <span>Biodegradable</span>
            </span>
            <span class="legend-item">
              <span class="legend-dot" style="background-color: #2563eb;"></span>
              <span>Recycle</span>
            </span>
            <span class="legend-item">
              <span class="legend-dot" style="background-color: #1f2937;"></span>
              <span>Residual</span>
            </span>
          </div>
        </form>

        <!-- Collection Schedule Table -->
        <div class="table-wrapper">
          <div class="table-responsive">
            <table class="schedule-table">
              <thead>
                <tr>
                  <th>Dates</th>
                  <th>Day</th>
                  <th>Time</th>
                  <th>Purok/Zone</th>
                  <th>Waste Type</th>
                  <th class="text-center">Status</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($filteredSchedules)): ?>
                  <tr>
                    <td colspan="6" class="text-center py-4 text-muted">
                      No collection schedules match the selected filters.
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($filteredSchedules as $row): ?>
                    <?php
                    $statusClass = 'status-upcoming';
                    if (strcasecmp($row['status'], 'Cancelled') === 0) {
                        $statusClass = 'status-cancelled';
                    } elseif ($row['status'] === 'Rescheduled') {
                        $statusClass = 'status-rescheduled';
                    } elseif ($row['status'] === 'Completed') {
                        $statusClass = 'status-completed';
                    }
                    ?>
                    <tr>
                      <td class="col-date"><?php echo htmlspecialchars($row["date"]); ?></td>
                      <td class="col-day"><?php echo htmlspecialchars($row["day"]); ?></td>
                      <td class="col-time"><?php echo htmlspecialchars($row["time"]); ?></td>
                      <td class="col-purok"><?php echo htmlspecialchars($row["purok"]); ?></td>
                      <td>
                        <span class="waste-type-cell">
                          <?php if ($row["type"] === "Recyclable"): ?>
                            <i class="bi bi-arrow-repeat text-primary"></i>
                          <?php elseif ($row["type"] === "Residual"): ?>
                            <i class="bi bi-trash2-fill text-secondary"></i>
                          <?php else: ?>
                            <span class="bio-dot"></span>
                          <?php endif; ?>
                          <span><?php echo htmlspecialchars($row["type"]); ?></span>
                        </span>
                      </td>
                      <td class="text-center">
                        <span class="status-badge <?php echo $statusClass; ?>">
                          <?php echo htmlspecialchars($row["status"]); ?>
                        </span>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>

        <section class="mt-4 p-3 p-md-4 border rounded-3 bg-light" id="disposal-entry" aria-labelledby="disposalEntryHeading">
          <h3 class="h5 text-success mb-1" id="disposalEntryHeading">
            <i class="bi bi-recycle me-1" aria-hidden="true"></i>
            <?php echo $editingRecordId > 0 ? 'Update your disposal' : 'Log your waste disposal'; ?>
          </h3>
          <p class="small text-secondary mb-3">
            Record the date and exact items you discarded for a scheduled collection in <?php echo $residentZone !== '' ? h($residentZone) : 'your Purok'; ?>.
            Your report will be sent to the administrator for review.
          </p>
          <?php if ($currentResidentId > 0 && $residentZone !== ''): ?>
            <form method="post" action="user-collection-schedule.php#disposal-entry" class="row g-3">
              <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
              <input type="hidden" name="action" value="<?php echo $editingRecordId > 0 ? 'update_disposal' : 'create_disposal'; ?>">
              <?php if ($editingRecordId > 0): ?>
                <input type="hidden" name="record_id" value="<?php echo $editingRecordId; ?>">
              <?php endif; ?>
              <div class="col-12 col-sm-6">
                <label for="disposalDate" class="form-label fw-semibold">Disposal date</label>
                <input type="date" id="disposalDate" name="collection_date" class="form-control" max="<?php echo h(date('Y-m-d')); ?>" value="<?php echo h($disposalValues['date']); ?>" required>
              </div>
              <div class="col-12 col-sm-6">
                <label for="disposalType" class="form-label fw-semibold">Scheduled waste type</label>
                <select id="disposalType" name="waste_type" class="form-select" required>
                  <?php foreach (['Biodegradable', 'Recyclable', 'Residual'] as $wasteType): ?>
                    <option value="<?php echo h($wasteType); ?>"<?php echo $disposalValues['waste_type'] === $wasteType ? ' selected' : ''; ?>><?php echo h($wasteType); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12 col-sm-6">
                <label for="disposalWeight" class="form-label fw-semibold">Weight (kg)</label>
                <input type="number" id="disposalWeight" name="weight_kg" class="form-control" min="0.01" max="99999999.99" step="0.01" value="<?php echo h($disposalValues['weight']); ?>" required>
              </div>
              <div class="col-12">
                <label for="disposalItems" class="form-label fw-semibold">Items discarded</label>
                <textarea id="disposalItems" name="items" class="form-control" rows="3" maxlength="2000" placeholder="For example: vegetable scraps, cardboard box, and two plastic bottles" required><?php echo h($disposalValues['items']); ?></textarea>
                <div class="form-text">Be specific so the administrator knows exactly what was disposed of. Maximum 2,000 characters.</div>
              </div>
              <div class="col-12 d-flex gap-2">
                <button type="submit" class="btn btn-success">
                  <i class="bi bi-check2-circle me-1" aria-hidden="true"></i>
                  <?php echo $editingRecordId > 0 ? 'Update disposal' : 'Submit disposal'; ?>
                </button>
                <?php if ($editingRecordId > 0): ?>
                  <a class="btn btn-outline-secondary" href="user-collection-schedule.php#disposal-entry">Cancel</a>
                <?php endif; ?>
              </div>
            </form>
          <?php else: ?>
            <div class="alert alert-warning mb-0" role="status">Your account must be linked to a resident profile with a Purok before you can submit a disposal report.</div>
          <?php endif; ?>

          <h4 class="h6 mt-4 mb-2">Your recent disposal records</h4>
          <?php if ($ownRecords): ?>
            <div class="table-responsive">
              <table class="table table-sm table-bordered align-middle bg-white mb-0">
                <thead class="table-light">
                  <tr><th>Date</th><th>Waste type</th><th>Weight</th><th>Items discarded</th><th>Status</th><th>Action</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($ownRecords as $record): ?>
                    <tr>
                      <td><?php echo h(date('M j, Y', strtotime($record['collection_date']))); ?></td>
                      <td><?php echo h($record['waste_type'] === 'Recycle' ? 'Recyclable' : $record['waste_type']); ?></td>
                      <td><?php echo h(number_format((float) $record['weight_kg'], 2)); ?> kg</td>
                      <td><?php echo nl2br(h($record['notes'] ?: 'No item details provided')); ?></td>
                      <td><?php echo h(ucfirst((string) $record['status'])); ?></td>
                      <td><a class="btn btn-sm btn-outline-success" href="user-collection-schedule.php?edit=<?php echo (int) $record['id']; ?>#disposal-entry">Edit</a></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php else: ?>
            <p class="small text-secondary mb-0">You have not submitted any disposal records yet.</p>
          <?php endif; ?>
        </section>

        <!-- Bottom Reminder Callout -->
        <div class="reminder-banner" role="note">
          <div class="reminder-bell" aria-hidden="true">
            <i class="bi bi-bell-fill"></i>
          </div>
          <div>
            <p class="reminder-title"><?php echo htmlspecialchars($reminder["title"]); ?></p>
            <p class="reminder-text"><?php echo htmlspecialchars($reminder["message"]); ?></p>
          </div>
        </div>

      </section>
    </main>
  </div>

  <!-- Bottom Portal Status Strip -->
  <footer class="bottom-portal-bar">
    <span>|</span>
    <span>Resident Front-End Portal</span>
  </footer>

  <!-- Bootstrap 5.3.3 JS Bundle -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
