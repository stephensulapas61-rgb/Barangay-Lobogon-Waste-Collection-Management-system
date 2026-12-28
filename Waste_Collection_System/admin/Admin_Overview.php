<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');
log_page_view($db, 'admin', 'dashboard');

$errors = [];
$notices = [
    'weigh_in_saved' => 'Waste weigh-in saved successfully.',
    'schedule_saved' => 'Collection schedule published successfully.',
];
$statusNotice = $notices[(string) ($_GET['notice'] ?? '')] ?? '';
$account = current_account();
$accountId = (int) $account['id'];
$scheduleForm = [
    'date' => date('Y-m-d', strtotime('+1 day')),
    'start_time' => '07:00',
    'end_time' => '12:00',
    'zone' => 'Purok - 1',
    'type' => 'Biodegradable',
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $zones = ['Purok - 1', 'Purok - 2', 'Purok - 3', 'Purok - 4', 'Purok - 5'];
    $wasteTypes = ['Biodegradable', 'Recyclable', 'Residual'];

    if ($action === 'quick_weigh_in') {
        $zone = trim((string) ($_POST['zone'] ?? ''));
        $type = trim((string) ($_POST['type'] ?? ''));
        $weight = filter_var($_POST['weight'] ?? null, FILTER_VALIDATE_FLOAT);

        if (!in_array($zone, $zones, true) || !in_array($type, $wasteTypes, true) || $weight === false || $weight <= 0 || $weight >= 100000000) {
            $errors[] = 'Choose a valid zone and waste type and enter a positive weight.';
        } else {
            $db->begin_transaction();
            try {
                $insert = $db->prepare(
                    "INSERT INTO waste_records (collection_date, purok, waste_type, weight_kg, status, recorded_by)
                     VALUES (CURDATE(), ?, ?, ?, 'collected', ?)"
                );
                $insert->bind_param('ssdi', $zone, $type, $weight, $accountId);
                $insert->execute();
                $recordId = (int) $insert->insert_id;
                $insert->close();
                log_activity($db, $accountId, 'admin', 'created', 'waste_record', $recordId, 'Recorded a waste weigh-in');
                $db->commit();
                header('Location: ' . $_SERVER['PHP_SELF'] . '?notice=weigh_in_saved');
                exit;
            } catch (Throwable $error) {
                $db->rollback();
                throw $error;
            }
        }
    } elseif ($action === 'quick_schedule') {
        $scheduleForm = [
            'date' => trim((string) ($_POST['sched_date'] ?? '')),
            'start_time' => trim((string) ($_POST['sched_start_time'] ?? '')),
            'end_time' => trim((string) ($_POST['sched_end_time'] ?? '')),
            'zone' => trim((string) ($_POST['sched_zone'] ?? '')),
            'type' => trim((string) ($_POST['sched_type'] ?? '')),
        ];
        $collectionDate = DateTimeImmutable::createFromFormat('!Y-m-d', $scheduleForm['date']);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $startTime = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $scheduleForm['start_time'])
            ? $scheduleForm['start_time'] . ':00'
            : false;
        $endTime = preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $scheduleForm['end_time'])
            ? $scheduleForm['end_time'] . ':00'
            : false;

        if (!$collectionDate || $collectionDate->format('Y-m-d') !== $scheduleForm['date']
            || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))) {
            $errors[] = 'Choose a valid collection date.';
        }
        if ($startTime === false || $endTime === false || ($startTime !== false && $endTime !== false && $endTime <= $startTime)) {
            $errors[] = 'Choose valid start and end times, with the end time after the start time.';
        }
        if (!in_array($scheduleForm['zone'], $zones, true) || !in_array($scheduleForm['type'], $wasteTypes, true)) {
            $errors[] = 'Choose a valid zone and waste type.';
        }

        if (!$errors) {
            $db->begin_transaction();
            try {
                $insert = $db->prepare(
                    "INSERT INTO collection_schedule (zone, waste_type, collection_date, start_time, end_time, status, created_by)
                     VALUES (?, ?, ?, ?, ?, 'upcoming', ?)"
                );
                $insert->bind_param('sssssi', $scheduleForm['zone'], $scheduleForm['type'], $scheduleForm['date'], $startTime, $endTime, $accountId);
                $insert->execute();
                $scheduleId = (int) $insert->insert_id;
                $insert->close();
                log_activity($db, $accountId, 'admin', 'created', 'collection_schedule', $scheduleId, 'Published an upcoming collection schedule');
                $db->commit();
                header('Location: ' . $_SERVER['PHP_SELF'] . '?notice=schedule_saved');
                exit;
            } catch (Throwable $error) {
                $db->rollback();
                throw $error;
            }
        }
    } else {
        http_response_code(400);
        exit('Invalid dashboard action.');
    }
}

$admin = [
    'registered_households' => (int) $db->query(
        "SELECT COUNT(DISTINCT CASE
                    WHEN household_number IS NULL OR household_number = '' THEN CONCAT('resident-', id)
                    ELSE household_number
                END) AS total
         FROM residents
         WHERE account_status = 'active'"
    )->fetch_assoc()['total'],
    'upcoming_pickups' => (int) $db->query(
        "SELECT COUNT(*) AS total
         FROM collection_schedule
         WHERE LOWER(status) = 'upcoming' AND collection_date >= CURDATE()"
    )->fetch_assoc()['total'],
    'pending_approvals' => (int) $db->query(
        "SELECT COUNT(*) AS total FROM residents WHERE account_status = 'pending'"
    )->fetch_assoc()['total'],
];

$wasteTotals = $db->query(
    "SELECT COALESCE(SUM(weight_kg), 0) AS total,
            COALESCE(SUM(CASE WHEN LOWER(waste_type) = 'biodegradable' THEN weight_kg ELSE 0 END), 0) AS biodegradable,
            COALESCE(SUM(CASE WHEN LOWER(waste_type) IN ('recyclable', 'recycle') THEN weight_kg ELSE 0 END), 0) AS recyclable,
            COALESCE(SUM(CASE WHEN LOWER(waste_type) = 'residual' THEN weight_kg ELSE 0 END), 0) AS residual
     FROM waste_records
     WHERE status = 'collected'"
)->fetch_assoc();
$admin['total_waste_kg'] = (float) $wasteTotals['total'];
$admin['biodegradable_kg'] = (float) $wasteTotals['biodegradable'];
$admin['recyclable_kg'] = (float) $wasteTotals['recyclable'];
$admin['residual_kg'] = (float) $wasteTotals['residual'];

$admin['pending_resident_disposals'] = (int) $db->query(
    "SELECT COUNT(*) AS total
     FROM waste_records
     WHERE user_account_id IS NOT NULL AND status = 'pending'"
)->fetch_assoc()['total'];

$recentResult = $db->query(
    "SELECT wr.id, wr.collection_date, wr.purok, wr.waste_type, wr.weight_kg,
            wr.status, wr.notes, r.full_name AS resident_name
     FROM waste_records wr
     LEFT JOIN residents r ON r.id = wr.resident_id
     ORDER BY wr.updated_at DESC, wr.id DESC
     LIMIT 8"
);
$admin['recent_logs'] = [];
while ($row = $recentResult->fetch_assoc()) {
    $admin['recent_logs'][] = [
        'ref_id' => sprintf('WLR-%s-%03d', date('Y', strtotime($row['collection_date'])), (int) $row['id']),
        'date' => date('F j, Y', strtotime($row['collection_date'])),
        'resident' => $row['resident_name'] ?: 'Community',
        'zone' => $row['purok'],
        'type' => $row['waste_type'] === 'Recycle' ? 'Recyclable' : $row['waste_type'],
        'weight' => (float) $row['weight_kg'],
        'status' => ucfirst((string) $row['status']),
        'items' => (string) ($row['notes'] ?? ''),
    ];
}

$totalWaste = (float) $admin['total_waste_kg'];
$bioPct = $totalWaste > 0 ? round(((float) $admin['biodegradable_kg'] / $totalWaste) * 100, 2) : 0;
$recPct = $totalWaste > 0 ? round(((float) $admin['recyclable_kg'] / $totalWaste) * 100, 2) : 0;
$resPct = $totalWaste > 0 ? round(((float) $admin['residual_kg'] / $totalWaste) * 100, 2) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Barangay Lobogon Control Center — Administrator Back-End</title>

  <!-- Google Fonts: Plus Jakarta Sans & Inter -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet" />

  <!-- Bootstrap 5.3.3 CSS & Bootstrap Icons 1.11.3 -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-canvas-start: #b5c7d3;
      --bg-canvas-end: #9db0be;
      --sidebar-bg: #0c141d;
      --sidebar-border: #1b2836;
      --sidebar-active-green: #00c853;
      --card-white: #ffffff;
      --text-primary: #0f172a;
      --text-secondary: #475569;
      --text-muted-slate: #64748b;
      --border-light: #e2e8f0;
      --kpi-mint-bg: #a7f3d0;
      --kpi-mint-text: #065f46;
      --kpi-sky-bg: #bfdbfe;
      --kpi-sky-text: #1e40af;
      --kpi-peach-bg: #fed7aa;
      --kpi-peach-text: #9a3412;
      --kpi-yellow-bg: #fef08a;
      --kpi-yellow-text: #854d0e;
      --btn-green-bg: #00a651;
      --btn-green-hover: #008f45;
      --btn-dark-bg: #111827;
      --footer-bg: #0c141d;
      --dot-green: #00a651;
      --dot-orange: #f97316;
      --dot-red: #ef4444;
      --sidebar-w: 245px;
      --footer-h: 32px;
    }

    * {
      box-sizing: border-box;
    }

    html, body {
      margin: 0;
      padding: 0;
      min-height: 100vh;
      font-family: 'Inter', 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
      color: var(--text-primary);
      background: linear-gradient(125deg, var(--bg-canvas-start) 0%, #a9bcc9 48%, var(--bg-canvas-end) 100%);
      overflow-x: hidden;
    }

    /* Outer Layout */
    .layout-shell {
      display: flex;
      min-height: calc(100vh - var(--footer-h));
      padding-bottom: var(--footer-h);
    }

    /* Fixed Left Sidebar (#0c141d) */
    .admin-sidebar {
      width: var(--sidebar-w);
      background-color: var(--sidebar-bg);
      color: #ffffff;
      position: fixed;
      top: 0;
      left: 0;
      bottom: var(--footer-h);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 20px 14px 14px;
      z-index: 1030;
      transition: transform 0.22s ease;
    }

    .brand-box {
      text-align: center;
      padding-bottom: 12px;
    }

    .brand-seal {
      width: 56px;
      height: 56px;
      border-radius: 50%;
      background-color: #ffffff;
      margin: 0 auto 8px;
      display: flex;
      align-items: center;
      justify-content: center;
      overflow: hidden;
    }

    .brand-seal img {
      width: 52px;
      height: 52px;
      border-radius: 50%;
      object-fit: cover;
    }

    .brand-name {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 15px;
      font-weight: 700;
      color: #ffffff;
      line-height: 1.25;
      margin-bottom: 2px;
    }

    .brand-role {
      font-size: 10.5px;
      font-weight: 700;
      letter-spacing: 0.04em;
      color: #34d399;
      text-transform: uppercase;
    }

    /* Sidebar Navigation */
    .sidebar-nav {
      list-style: none;
      margin: 6px 0 0;
      padding: 0;
      display: flex;
      flex-direction: column;
      gap: 4px;
    }

    .sidebar-link {
      width: 100%;
      display: flex;
      align-items: center;
      justify-content: space-between;
      min-height: 40px;
      padding: 10px 14px;
      border-radius: 8px;
      border: none;
      background: transparent;
      color: #cbd5e1;
      font-size: 13px;
      font-weight: 500;
      text-align: left;
      text-decoration: none;
      cursor: pointer;
      transition: background-color 0.15s ease, color 0.15s ease;
    }

    .sidebar-link:hover {
      background-color: rgba(255, 255, 255, 0.07);
      color: #ffffff;
    }

    .sidebar-link:focus-visible,
    .btn-new-schedule:focus-visible,
    .btn-log-weighin:focus-visible,
    .btn-manage-logs:focus-visible {
      outline: 3px solid #34d399;
      outline-offset: 2px;
    }

    .sidebar-link.active {
      background-color: var(--sidebar-active-green);
      color: #ffffff;
      font-weight: 600;
    }

    .sidebar-link-left {
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .sidebar-link i {
      font-size: 15px;
    }

    .pending-pill {
      background-color: #f59e0b;
      color: #0f172a;
      font-size: 9px;
      font-weight: 700;
      padding: 1px 6px;
      border-radius: 999px;
      line-height: 1.3;
    }

    /* Bottom Admin Profile Box */
    .admin-desk-card {
      background-color: #131f2d;
      border: 1px solid var(--sidebar-border);
      border-radius: 10px;
      padding: 10px;
    }

    .admin-avatar-ad {
      width: 30px;
      height: 30px;
      border-radius: 50%;
      background-color: #00a651;
      color: #ffffff;
      font-size: 11px;
      font-weight: 700;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .admin-desk-title {
      font-size: 11px;
      font-weight: 700;
      color: #ffffff;
      line-height: 1.2;
    }

    .admin-desk-sub {
      font-size: 9px;
      color: #94a3b8;
      line-height: 1.25;
      margin-top: 1px;
    }

    .desk-footer-row {
      margin-top: 9px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 6px;
    }

    .status-online-text {
      font-size: 9px;
      font-weight: 600;
      color: #10b981;
      display: inline-flex;
      align-items: center;
      gap: 4px;
    }

    .status-online-dot {
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background-color: #10b981;
      display: inline-block;
    }

    .btn-reset-data {
      background-color: #1e293b;
      color: #e2e8f0;
      border: 1px solid #334155;
      border-radius: 4px;
      padding: 2px 7px;
      font-size: 9px;
      font-weight: 600;
      cursor: pointer;
    }

    .btn-reset-data:hover {
      background-color: #334155;
      color: #ffffff;
    }

    /* Main Content Area */
    .main-viewport {
      margin-left: var(--sidebar-w);
      flex: 1;
      padding: 24px 26px 28px;
      display: flex;
      justify-content: center;
      align-items: flex-start;
    }

    .control-center-card {
      width: 100%;
      max-width: 1080px;
      background-color: var(--card-white);
      border-radius: 16px;
      box-shadow: 0 12px 30px rgba(15, 23, 42, 0.12);
      padding: 24px 26px 26px;
    }

    /* Top Header Row */
    .header-icon-sq {
      width: 44px;
      height: 44px;
      border-radius: 8px;
      background-color: #0c141d;
      color: #10b981;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 20px;
      flex-shrink: 0;
    }

    .control-title {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 21px;
      font-weight: 800;
      color: var(--text-primary);
      margin: 0;
      line-height: 1.2;
    }

    .badge-admin-backend {
      background-color: #111827;
      color: #ffffff;
      font-size: 9.5px;
      font-weight: 600;
      padding: 2px 8px;
      border-radius: 999px;
      line-height: 1.3;
    }

    .control-subtitle {
      font-size: 12px;
      color: var(--text-muted-slate);
      margin: 3px 0 0;
    }

    .btn-new-schedule {
      background-color: var(--btn-green-bg);
      color: #ffffff;
      border: none;
      border-radius: 7px;
      min-height: 40px;
      padding: 8px 14px;
      font-size: 13px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      cursor: pointer;
      transition: background-color 0.15s ease;
    }

    .btn-new-schedule:hover {
      background-color: var(--btn-green-hover);
      color: #ffffff;
    }

    .btn-log-weighin {
      background-color: var(--btn-dark-bg);
      color: #ffffff;
      border: none;
      border-radius: 7px;
      min-height: 40px;
      padding: 8px 14px;
      font-size: 13px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      cursor: pointer;
      transition: opacity 0.15s ease;
      text-decoration: none;
    }

    .btn-log-weighin:hover {
      opacity: 0.9;
      color: #ffffff;
    }

    /* 4 KPI Stat Boxes */
    .stat-box {
      border-radius: 10px;
      padding: 13px 12px;
      text-align: center;
      height: 100%;
    }

    .stat-box-mint {
      background-color: var(--kpi-mint-bg);
      color: var(--kpi-mint-text);
    }

    .stat-box-sky {
      background-color: var(--kpi-sky-bg);
      color: var(--kpi-sky-text);
    }

    .stat-box-peach {
      background-color: var(--kpi-peach-bg);
      color: var(--kpi-peach-text);
    }

    .stat-box-yellow {
      background-color: var(--kpi-yellow-bg);
      color: var(--kpi-yellow-text);
    }

    .stat-label {
      font-size: 10px;
      font-weight: 600;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 4px;
      margin-bottom: 5px;
    }

    .stat-number {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 19px;
      font-weight: 800;
      color: var(--text-primary);
      line-height: 1.15;
      margin-bottom: 3px;
    }

    .stat-caption {
      font-size: 9px;
      opacity: 0.85;
    }

    /* Lower Two-Column Panels */
    .panel-card {
      border: 1px solid var(--border-light);
      border-radius: 10px;
      padding: 15px 16px;
      background-color: #ffffff;
      height: 100%;
    }

    .panel-heading {
      font-family: 'Plus Jakarta Sans', sans-serif;
      font-size: 12px;
      font-weight: 700;
      color: var(--text-primary);
      display: flex;
      align-items: center;
      gap: 6px;
      margin: 0;
    }

    .stream-row-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 10.5px;
      font-weight: 600;
      color: var(--text-primary);
      margin-bottom: 5px;
    }

    .stream-dot {
      width: 6px;
      height: 6px;
      border-radius: 50%;
      display: inline-block;
      margin-right: 5px;
    }

    .stream-track {
      width: 100%;
      height: 6px;
      background-color: #e2e8f0;
      border-radius: 999px;
      overflow: hidden;
    }

    .stream-fill-bio {
      height: 100%;
      background-color: var(--dot-green);
      border-radius: 999px;
    }

    .stream-fill-rec {
      height: 100%;
      background-color: var(--dot-orange);
      border-radius: 999px;
    }

    .stream-fill-res {
      height: 100%;
      background-color: var(--dot-red);
      border-radius: 999px;
    }

    .stream-note {
      font-size: 9.5px;
      color: var(--text-muted-slate);
      line-height: 1.4;
      margin-top: 14px;
      margin-bottom: 0;
    }

    .btn-manage-logs {
      background-color: #ffffff;
      color: var(--text-secondary);
      border: 1px solid #cbd5e1;
      border-radius: 6px;
      min-height: 36px;
      padding: 6px 12px;
      font-size: 12px;
      font-weight: 600;
      cursor: pointer;
    }

    .btn-manage-logs:hover {
      background-color: #f8fafc;
      color: var(--text-primary);
    }

    .activity-table {
      width: 100%;
      border-collapse: collapse;
      margin-top: 14px;
    }

    .activity-table thead th {
      font-size: 10px;
      font-weight: 700;
      color: var(--text-primary);
      padding: 0 8px 8px;
      border-bottom: 1px solid var(--border-light);
      text-align: left;
    }

    .activity-table thead th:last-child {
      text-align: right;
    }

    .activity-table tbody td {
      font-size: 10.5px;
      color: var(--text-secondary);
      padding: 10px 8px;
      border-bottom: 1px solid #f1f5f9;
      vertical-align: middle;
    }

    .activity-table tbody td:last-child {
      text-align: right;
      font-weight: 700;
      color: var(--btn-green-bg);
    }

    /* Bottom Footer Strip (#0c141d) */
    .bottom-console-bar {
      position: fixed;
      left: 0;
      right: 0;
      bottom: 0;
      height: var(--footer-h);
      background-color: var(--footer-bg);
      color: #ffffff;
      font-size: 10.5px;
      font-weight: 600;
      display: flex;
      align-items: center;
      padding: 0 16px;
      z-index: 1040;
    }

    .console-bar-marker {
      width: 2px;
      height: 11px;
      background-color: var(--sidebar-active-green);
      display: inline-block;
      margin-right: 8px;
    }

    /* Mobile Header & Drawer */
    .mobile-header {
      display: none;
      background-color: var(--sidebar-bg);
      color: #ffffff;
      padding: 8px 14px;
      align-items: center;
      justify-content: space-between;
      position: sticky;
      top: 0;
      z-index: 1025;
    }

    .drawer-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.5);
      z-index: 1020;
    }

    @media (max-width: 991.98px) {
      .mobile-header {
        display: flex;
      }

      .admin-sidebar {
        transform: translateX(-100%);
      }

      .admin-sidebar.show-drawer {
        transform: translateX(0);
      }

      .drawer-backdrop.show-backdrop {
        display: block;
      }

      .main-viewport {
        margin-left: 0;
        padding: 20px 14px 28px;
      }

      .control-center-card {
        padding: 20px 18px;
      }
    }
  </style>
  <link rel="stylesheet" href="../asset/admin-portal-theme.css">
  <link rel="stylesheet" href="../asset/admin-notification-bell.css">
</head>
<body>

  <!-- Mobile Top Header (shown on smaller viewports) -->
  <header class="mobile-header">
    <div class="d-flex align-items-center gap-2">
      <button type="button" class="btn btn-sm btn-outline-light py-0 px-2" id="drawerToggleBtn" aria-label="Open Navigation" aria-expanded="false" aria-controls="adminSidebar">
        <i class="bi bi-list"></i>
      </button>
      <span class="fw-bold" style="font-size: 12px;">Barangay Lobogon</span>
    </div>
    <span class="badge bg-success" style="font-size: 10px;">Admin Back-End</span>
  </header>

  <div class="drawer-backdrop" id="drawerBackdrop"></div>

  <div class="layout-shell">
    <!-- Left Sidebar -->
    <aside class="admin-sidebar" id="adminSidebar">
      <div>
        <div class="brand-box">
          <div class="brand-seal">
            <img
              src="../asset/Logo.png"
              alt="Barangay Lobogon Emblem"
            />
          </div>
          <div class="brand-name">Barangay Lobogon</div>
          <div class="brand-role">ADMINISTRATOR BACK-END</div>
        </div>

        <ul class="sidebar-nav">
          <li>
            <a href="Admin_Overview.php" class="sidebar-link active" aria-current="page">
              <span class="sidebar-link-left">
                <i class="bi bi-speedometer2"></i>
                <span>Dashboard Overview</span>
              </span>
            </a>
          </li>
          <li>
            <a href="Collection_Schedule.php" class="sidebar-link">
              <span class="sidebar-link-left">
                <i class="bi bi-calendar-event"></i>
                <span>Collection Schedules</span>
              </span>
            </a>
          </li>
          <li>
            <a href="report.php" class="sidebar-link">
              <span class="sidebar-link-left">
                <i class="bi bi-bar-chart-line"></i>
                <span>Waste Weigh-In Logs</span>
              </span>
            </a>
          </li>
          <li>
            <a href="Resident_Registry.php" class="sidebar-link">
              <span class="sidebar-link-left">
                <i class="bi bi-people"></i>
                <span>Resident Households</span>
              </span>
              <span class="pending-pill"><?php echo (int) $admin['pending_approvals']; ?></span>
            </a>
          </li>
          <li>
            <a href="profile.php" class="sidebar-link">
              <span class="sidebar-link-left">
                <i class="bi bi-person"></i>
                <span>Admin Profile</span>
              </span>
            </a>
          </li>
          <li>
            <a href="Database_Backup.php" class="sidebar-link">
              <span class="sidebar-link-left">
                <i class="bi bi-database-lock"></i>
                <span>Database Backup &amp; Restore</span>
              </span>
            </a>
          </li>
          <li>
            <a href="login.php?logout=1" class="sidebar-link">
              <span class="sidebar-link-left">
                <i class="bi bi-box-arrow-right"></i>
                <span>Log Out</span>
              </span>
            </a>
          </li>
        </ul>
      </div>

      <!-- Bottom Admin Desk Card -->
      <div class="admin-desk-card">
        <div class="d-flex align-items-center gap-2">
          <div class="admin-avatar-ad">AD</div>
          <div>
            <div class="admin-desk-title">Brgy. Admin Desk</div>
            <div class="admin-desk-sub">Del Carmen, Surigao del Norte</div>
          </div>
        </div>

        <div class="desk-footer-row">
          <span class="status-online-text">
            <span class="status-online-dot"></span>System Online
          </span>
        </div>
      </div>
    </aside>

    <!-- Main Control Center Viewport -->
    <main class="main-viewport" id="overview">
      <section class="control-center-card">

        <?php foreach ($errors as $error): ?>
          <div class="alert alert-danger py-2 px-3 mb-3" role="alert" style="font-size: 11px;"><?php echo h($error); ?></div>
        <?php endforeach; ?>
        <?php if ($statusNotice !== ''): ?>
          <div class="alert alert-success alert-dismissible fade show py-2 px-3 mb-3" role="alert" style="font-size: 11px;">
            <i class="bi bi-check-circle-fill me-1"></i>
            <?php echo htmlspecialchars($statusNotice, ENT_QUOTES, 'UTF-8'); ?>
            <button type="button" class="btn-close btn-sm p-2" data-bs-dismiss="alert" aria-label="Close"></button>
          </div>
        <?php endif; ?>

        <!-- Title & Action Buttons -->
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
          <div class="d-flex align-items-center gap-2">
            <div class="header-icon-sq">
              <i class="bi bi-shield-lock-fill"></i>
            </div>
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2">
                <h1 class="control-title">Barangay Lobogon Control Center</h1>
                <span class="badge-admin-backend">Admin Back-End</span>
              </div>
              <p class="control-subtitle">
                Manage public collection schedules, record household weigh-ins, and verify resident accounts.
              </p>
            </div>
          </div>

          <div class="d-flex flex-wrap align-items-center gap-2">
            <?php require __DIR__ . '/../includes/admin-notification-bell.php'; ?>
            <button type="button" class="btn-new-schedule" data-bs-toggle="modal" data-bs-target="#scheduleModal">
              <i class="bi bi-plus-lg"></i>
              <span>New Schedule</span>
            </button>
            <a href="report.php" class="btn-log-weighin">
              <i class="bi bi-clipboard-data"></i>
              <span>Log Weigh-In</span>
            </a>
          </div>
        </div>

        <!-- 4 KPI Cards Row -->
        <div class="row g-2 mb-3">
          <div class="col-6 col-md-3">
            <div class="stat-box stat-box-mint">
              <div class="stat-label">
                <i class="bi bi-people-fill"></i>
                <span>Registered Households</span>
              </div>
              <div class="stat-number"><?php echo (int) $admin['registered_households']; ?></div>
              <div class="stat-caption">Purok 1 to Purok 5</div>
            </div>
          </div>

          <div class="col-6 col-md-3">
            <div class="stat-box stat-box-sky">
              <div class="stat-label">
                <i class="bi bi-calendar-check"></i>
                <span>Upcoming Pickups</span>
              </div>
              <div class="stat-number"><?php echo (int) $admin['upcoming_pickups']; ?></div>
              <div class="stat-caption">Active in Resident Portal</div>
            </div>
          </div>

          <div class="col-6 col-md-3">
            <div class="stat-box stat-box-peach">
              <div class="stat-label">
                <i class="bi bi-trash3-fill"></i>
                <span>Total Waste Collected</span>
              </div>
              <div class="stat-number"><?php echo number_format((float) $admin['total_waste_kg'], 2); ?> kg</div>
              <div class="stat-caption">Verified Barangay Logs</div>
            </div>
          </div>

          <div class="col-6 col-md-3">
            <div class="stat-box stat-box-yellow">
              <div class="stat-label">
                <i class="bi bi-person-exclamation"></i>
                <span>Pending Approvals</span>
              </div>
              <div class="stat-number"><?php echo (int) $admin['pending_approvals']; ?></div>
              <div class="stat-caption">Requires ID / Doc check</div>
            </div>
          </div>
        </div>

        <!-- Bottom 2-Column Section -->
        <div class="row g-3">
          <!-- Left: Barangay Waste Stream Summary -->
          <div class="col-lg-5">
            <div class="panel-card">
              <h2 class="panel-heading mb-3">
                <i class="bi bi-pie-chart-fill" style="color: #00a651;"></i>
                <span>Barangay Waste Stream Summary</span>
              </h2>

              <div class="mb-3">
                <div class="stream-row-top">
                  <span><span class="stream-dot" style="background-color: #00a651;"></span>Biodegradable</span>
                  <span><?php echo number_format((float) $admin['biodegradable_kg'], 2); ?> kg</span>
                </div>
                <div class="stream-track">
                  <div class="stream-fill-bio" style="width: <?php echo $bioPct; ?>%;"></div>
                </div>
              </div>

              <div class="mb-3">
                <div class="stream-row-top">
                  <span><span class="stream-dot" style="background-color: #f97316;"></span>Recyclable</span>
                  <span><?php echo number_format((float) $admin['recyclable_kg'], 2); ?> kg</span>
                </div>
                <div class="stream-track">
                  <div class="stream-fill-rec" style="width: <?php echo $recPct; ?>%;"></div>
                </div>
              </div>

              <div>
                <div class="stream-row-top">
                  <span><span class="stream-dot" style="background-color: #ef4444;"></span>Residual</span>
                  <span><?php echo number_format((float) $admin['residual_kg'], 2); ?> kg</span>
                </div>
                <div class="stream-track">
                  <div class="stream-fill-res" style="width: <?php echo $resPct; ?>%;"></div>
                </div>
              </div>

              <p class="stream-note">
                All logged weigh-ins automatically recalculate segregation ratios.
              </p>
            </div>
          </div>

          <!-- Right: Recent Barangay Weigh-In Activity -->
          <div class="col-lg-7">
            <div class="panel-card" id="weigh-ins">
              <div class="d-flex justify-content-between align-items-center">
                <h2 class="panel-heading">
                  <i class="bi bi-clock-history" style="color: #2563eb;"></i>
                  <span>Recent Resident Disposal &amp; Weigh-In Activity</span>
                </h2>
                <a href="report.php" class="btn-manage-logs text-decoration-none">
                  Manage All Logs
                </a>
              </div>
              <?php if ($admin['pending_resident_disposals'] > 0): ?>
                <div class="alert alert-info py-2 mt-3 mb-2" role="status">
                  <i class="bi bi-bell-fill me-1" aria-hidden="true"></i>
                  <strong><?php echo (int) $admin['pending_resident_disposals']; ?> new resident disposal report(s)</strong> are awaiting review. The items residents listed appear below.
                </div>
              <?php endif; ?>

              <div class="table-responsive">
                <table class="activity-table">
                  <thead>
                    <tr>
                      <th>Ref ID</th>
                      <th>Resident</th>
                      <th>Date</th>
                      <th>Zone</th>
                      <th>Type</th>
                      <th>Items discarded</th>
                      <th>Status</th>
                      <th>Weight</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($admin['recent_logs'] as $log): ?>
                      <tr>
                        <td><?php echo htmlspecialchars($log['ref_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($log['resident'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($log['date'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($log['zone'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($log['type'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo $log['items'] !== '' ? nl2br(htmlspecialchars($log['items'], ENT_QUOTES, 'UTF-8')) : '—'; ?></td>
                        <td><?php echo htmlspecialchars($log['status'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo (float) $log['weight'] > 0 ? number_format((float) $log['weight'], 2) . ' kg' : 'Not weighed'; ?></td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

      </section>
    </main>
  </div>

  <!-- Bottom Console Footer Bar -->
  <footer class="bottom-console-bar">
    <span class="console-bar-marker"></span>
    <span>Barangay Lobogon &mdash; Administrator Back-End Console</span>
  </footer>

  <!-- Modal: New Schedule -->
  <div class="modal fade" id="scheduleModal" tabindex="-1" aria-labelledby="scheduleModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content rounded-3 border-0 shadow">
        <div class="modal-header py-2 px-3 bg-dark text-white">
          <h2 class="modal-title fw-bold mb-0 fs-6" id="scheduleModalTitle">Publish Collection Schedule</h2>
          <button type="button" class="btn-close btn-close-white btn-sm" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>" />
          <input type="hidden" name="action" value="quick_schedule" />
          <div class="modal-body p-3">
            <?php if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'quick_schedule'): ?>
              <?php foreach ($errors as $error): ?><div class="alert alert-danger py-2 px-3 mb-2" role="alert"><?php echo h($error); ?></div><?php endforeach; ?>
            <?php endif; ?>
            <div class="mb-2">
              <label for="scheduleDate" class="form-label small fw-semibold mb-1">Collection Date</label>
              <input type="date" id="scheduleDate" name="sched_date" class="form-control form-control-sm" value="<?php echo h($scheduleForm['date']); ?>" required />
            </div>
            <div class="row g-2 mb-2">
              <div class="col">
                <label for="scheduleStartTime" class="form-label small fw-semibold mb-1">Start Time</label>
                <input type="time" id="scheduleStartTime" name="sched_start_time" class="form-control form-control-sm" value="<?php echo h($scheduleForm['start_time']); ?>" required />
              </div>
              <div class="col">
                <label for="scheduleEndTime" class="form-label small fw-semibold mb-1">End Time</label>
                <input type="time" id="scheduleEndTime" name="sched_end_time" class="form-control form-control-sm" value="<?php echo h($scheduleForm['end_time']); ?>" required />
              </div>
            </div>
            <div class="mb-2">
              <label for="scheduleZone" class="form-label small fw-semibold mb-1">Purok / Zone</label>
              <select id="scheduleZone" name="sched_zone" class="form-select form-select-sm">
                <?php foreach (['Purok - 1', 'Purok - 2', 'Purok - 3', 'Purok - 4', 'Purok - 5'] as $zone): ?>
                  <option value="<?php echo h($zone); ?>"<?php echo $scheduleForm['zone'] === $zone ? ' selected' : ''; ?>><?php echo h($zone); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="mb-1">
              <label for="scheduleType" class="form-label small fw-semibold mb-1">Waste Category</label>
              <select id="scheduleType" name="sched_type" class="form-select form-select-sm">
                <?php foreach (['Biodegradable', 'Recyclable', 'Residual'] as $type): ?>
                  <option value="<?php echo h($type); ?>"<?php echo $scheduleForm['type'] === $type ? ' selected' : ''; ?>><?php echo h($type); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="modal-footer py-2 px-3 border-0">
            <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-sm text-white fw-semibold" style="background-color: #00a651;">Publish</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Modal: Log Weigh-In -->
  <div class="modal fade" id="weighInModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
      <div class="modal-content rounded-3 border-0 shadow">
        <div class="modal-header py-2 px-3 bg-dark text-white">
          <h6 class="modal-title fw-bold mb-0" style="font-size: 12px;">Log Waste Weigh-In</h6>
          <button type="button" class="btn-close btn-close-white btn-sm" data-bs-dismiss="modal"></button>
        </div>
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>" />
          <input type="hidden" name="action" value="quick_weigh_in" />
          <div class="modal-body p-3">
            <div class="mb-2">
              <label class="form-label small fw-semibold mb-1">Purok / Zone</label>
              <select name="zone" class="form-select form-select-sm">
                <option value="Purok - 1">Purok - 1</option>
                <option value="Purok - 2">Purok - 2</option>
                <option value="Purok - 3">Purok - 3</option>
                <option value="Purok - 4">Purok - 4</option>
                <option value="Purok - 5">Purok - 5</option>
              </select>
            </div>
            <div class="mb-2">
              <label class="form-label small fw-semibold mb-1">Waste Type</label>
              <select name="type" class="form-select form-select-sm">
                <option value="Biodegradable">Biodegradable</option>
                <option value="Recyclable">Recyclable</option>
                <option value="Residual">Residual</option>
              </select>
            </div>
            <div class="mb-1">
              <label class="form-label small fw-semibold mb-1">Weight (kg)</label>
              <input type="number" step="0.01" min="0.1" name="weight" class="form-control form-control-sm" placeholder="e.g. 15.00" required />
            </div>
          </div>
          <div class="modal-footer py-2 px-3 border-0">
            <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-sm btn-dark fw-semibold">Save Log</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Bootstrap 5.3.3 JS Bundle -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
  <script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
  <script>
    const drawerToggleBtn = document.getElementById('drawerToggleBtn');
    const adminSidebar = document.getElementById('adminSidebar');
    const drawerBackdrop = document.getElementById('drawerBackdrop');

    if (drawerToggleBtn) {
      drawerToggleBtn.addEventListener('click', function () {
        const isOpen = adminSidebar.classList.toggle('show-drawer');
        drawerBackdrop.classList.toggle('show-backdrop', isOpen);
        drawerToggleBtn.setAttribute('aria-expanded', String(isOpen));
      });
    }

    if (adminSidebar) {
      adminSidebar.querySelectorAll('.sidebar-link[href]').forEach(function (link) {
        link.addEventListener('click', function () {
          adminSidebar.classList.remove('show-drawer');
          drawerBackdrop.classList.remove('show-backdrop');
          if (drawerToggleBtn) drawerToggleBtn.setAttribute('aria-expanded', 'false');
        });
      });
    }

    if (drawerBackdrop) {
      drawerBackdrop.addEventListener('click', function () {
        adminSidebar.classList.remove('show-drawer');
        drawerBackdrop.classList.remove('show-backdrop');
        if (drawerToggleBtn) drawerToggleBtn.setAttribute('aria-expanded', 'false');
      });
    }

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && adminSidebar && adminSidebar.classList.contains('show-drawer')) {
        adminSidebar.classList.remove('show-drawer');
        drawerBackdrop.classList.remove('show-backdrop');
        if (drawerToggleBtn) {
          drawerToggleBtn.setAttribute('aria-expanded', 'false');
          drawerToggleBtn.focus();
        }
      }
    });

    <?php if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'quick_schedule' && $errors): ?>
      bootstrap.Modal.getOrCreateInstance(document.getElementById('scheduleModal')).show();
    <?php endif; ?>
  </script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
