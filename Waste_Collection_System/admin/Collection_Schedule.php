<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');
$errors = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $account = current_account();
    $accountId = (int) $account['id'];
    $targetId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($action === 'publish') {
        $collectionDate = trim((string) ($_POST['collection_date'] ?? ''));
        $timeWindow = trim((string) ($_POST['time_window'] ?? ''));
        $zone = trim((string) ($_POST['purok_zone'] ?? ''));
        $wasteType = trim((string) ($_POST['waste_category'] ?? ''));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $collectionDate);
        $timeParts = preg_split('/\s*-\s*/', $timeWindow);
        $zones = ['Purok - 1', 'Purok - 2', 'Purok - 3', 'Purok - 4', 'Purok - 5'];
        $wasteTypes = ['Biodegradable', 'Residual', 'Recyclable'];
        $parsedTimes = [];

        if (!$date || $date->format('Y-m-d') !== $collectionDate) {
            $errors[] = 'Choose a valid collection date.';
        }
        if (!is_array($timeParts) || count($timeParts) !== 2) {
            $errors[] = 'Enter a time window such as 7:00am - 12:00pm.';
        } else {
            foreach ($timeParts as $timePart) {
                $timePart = strtolower(str_replace(' ', '', $timePart));
                $parsed = preg_match('/^\d{1,2}:\d{2}[ap]m$/', $timePart)
                    ? DateTimeImmutable::createFromFormat('!g:ia', $timePart)
                    : false;
                $parseErrors = DateTimeImmutable::getLastErrors();
                if (!$parsed || ($parseErrors !== false && ($parseErrors['warning_count'] || $parseErrors['error_count']))) {
                    $errors[] = 'Enter a time window such as 7:00am - 12:00pm.';
                    break;
                }
                $parsedTimes[] = $parsed->format('H:i:s');
            }
        }
        if (!in_array($zone, $zones, true) || !in_array($wasteType, $wasteTypes, true)) {
            $errors[] = 'Choose a valid zone and waste category.';
        }

        if (!$errors) {
            $db->begin_transaction();
            try {
                $insert = $db->prepare(
                    "INSERT INTO collection_schedule (zone, waste_type, collection_date, start_time, end_time, status, created_by)
                     VALUES (?, ?, ?, ?, ?, 'upcoming', ?)"
                );
                $insert->bind_param('sssssi', $zone, $wasteType, $collectionDate, $parsedTimes[0], $parsedTimes[1], $accountId);
                $insert->execute();
                $scheduleId = (int) $insert->insert_id;
                $insert->close();
                log_activity($db, $accountId, 'admin', 'created', 'collection_schedule', $scheduleId, 'Published a collection schedule');
                $db->commit();
                header('Location: ' . $_SERVER['PHP_SELF']);
                exit;
            } catch (Throwable $error) {
                $db->rollback();
                throw $error;
            }
        }
    } elseif (in_array($action, ['toggle_status', 'delete'], true) && $targetId) {
        $db->begin_transaction();
        try {
            if ($action === 'toggle_status') {
                $update = $db->prepare(
                    "UPDATE collection_schedule
                     SET status = CASE WHEN LOWER(status) = 'completed' THEN 'upcoming' ELSE 'completed' END
                     WHERE id = ?"
                );
                $update->bind_param('i', $targetId);
                $update->execute();
                $changed = $update->affected_rows > 0;
                $update->close();
                if ($changed) {
                    log_activity($db, $accountId, 'admin', 'updated', 'collection_schedule', $targetId, 'Changed collection schedule status');
                }
            } else {
                $delete = $db->prepare('DELETE FROM collection_schedule WHERE id = ?');
                $delete->bind_param('i', $targetId);
                $delete->execute();
                $changed = $delete->affected_rows > 0;
                $delete->close();
                if ($changed) {
                    log_activity($db, $accountId, 'admin', 'deleted', 'collection_schedule', $targetId, 'Deleted a collection schedule');
                }
            }
            $db->commit();
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    } else {
        http_response_code(400);
        exit('Invalid schedule action.');
    }
}

$result = $db->query(
    'SELECT id, collection_date, start_time, end_time, zone, waste_type, status
     FROM collection_schedule
     ORDER BY collection_date, COALESCE(start_time, \'00:00:00\'), id'
);
$schedules = [];
while ($row = $result->fetch_assoc()) {
    $schedules[] = [
        'id' => (int) $row['id'],
        'date' => date('F j, Y', strtotime($row['collection_date'])),
        'day' => date('l', strtotime($row['collection_date'])),
        'time' => ($row['start_time'] ? date('g:ia', strtotime($row['start_time'])) : '7:00am')
            . ' - ' . ($row['end_time'] ? date('g:ia', strtotime($row['end_time'])) : '12:00pm'),
        'purok' => $row['zone'],
        'waste_type' => $row['waste_type'] === 'Recycle' ? 'Recyclable' : $row['waste_type'],
        'status' => ucfirst(strtolower($row['status'])),
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Barangay Lobogon — Collection Schedules</title>

    <!-- Google Fonts: Inter for crisp SaaS UI typography -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Bootstrap 5.3.3 CSS CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- Bootstrap Icons 1.11.3 CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <style>
        :root {
            --sidebar-bg: #121D27;
            --sidebar-width: 245px;
            --footer-bg: #111821;
            --brand-green: #12C35A;
            --brand-green-hover: #0FAF50;
            --main-bg-top: #B1BDC8;
            --main-bg-bottom: #63798B;
            --card-bg: #FFFFFF;
            --filter-box-bg: #F9FAFB;
            --filter-box-border: #EAEEF2;
            --table-header-bg: #0C1622;
            --text-dark: #182230;
            --text-muted-custom: #667085;
            --border-subtle: #E4E7EC;
        }

        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            margin: 0;
            padding: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            background: linear-gradient(180deg, var(--main-bg-top) 0%, #8FA0AF 52%, var(--main-bg-bottom) 100%);
            color: var(--text-dark);
            overflow-x: hidden;
        }

        /* Wrapper for Sidebar + Main Content */
        .app-shell {
            display: flex;
            flex: 1;
            min-height: calc(100vh - 30px);
        }

        /* Left Sidebar */
        .sidebar {
            width: var(--sidebar-width);
            min-width: var(--sidebar-width);
            background-color: var(--sidebar-bg);
            color: #FFFFFF;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 22px 14px 14px 14px;
            z-index: 1030;
        }

        /* Brand Logo & Header */
        .brand-section {
            text-align: center;
            padding-bottom: 20px;
        }

        .barangay-seal {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background-color: #FFFFFF;
            margin: 0 auto 12px auto;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.25);
            padding: 3px;
        }

        .barangay-seal img {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            object-fit: cover;
        }

        .brand-title {
            font-size: 13.5px;
            font-weight: 700;
            color: #FFFFFF;
            margin-bottom: 2px;
            letter-spacing: 0.1px;
        }

        .brand-subtitle {
            font-size: 9.5px;
            font-weight: 700;
            color: var(--brand-green);
            letter-spacing: 0.6px;
            text-transform: uppercase;
        }

        /* Navigation Links */
        .sidebar-nav {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-top: 4px;
        }

        .nav-item-link {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 14px;
            border-radius: 8px;
            color: #A0AEC0;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 500;
            transition: all 0.15s ease;
        }

        .nav-item-link:hover {
            color: #FFFFFF;
            background-color: rgba(255, 255, 255, 0.05);
        }

        .nav-item-link.active {
            background-color: var(--brand-green);
            color: #FFFFFF;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(18, 195, 90, 0.35);
        }

        .nav-item-left {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .nav-item-left i {
            font-size: 15px;
            line-height: 1;
        }

        .nav-badge-orange {
            background-color: #F59E0B;
            color: #111827;
            font-size: 10px;
            font-weight: 700;
            width: 18px;
            height: 18px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        /* Bottom Admin Profile & Status Card */
        .sidebar-bottom-card {
            background-color: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 10px;
            padding: 12px;
        }

        .admin-profile-row {
            display: flex;
            align-items: center;
            gap: 10px;
            padding-bottom: 10px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            margin-bottom: 9px;
        }

        .admin-avatar {
            width: 34px;
            height: 34px;
            min-width: 34px;
            border-radius: 50%;
            background-color: #0D9648;
            color: #FFFFFF;
            font-size: 11.5px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .admin-name {
            font-size: 11.5px;
            font-weight: 600;
            color: #F3F4F6;
            line-height: 1.25;
        }

        .admin-location {
            font-size: 9.5px;
            color: #9CA3AF;
            line-height: 1.3;
            margin-top: 2px;
        }

        .system-status-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .status-indicator {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 10px;
            font-weight: 500;
            color: var(--brand-green);
        }

        .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background-color: var(--brand-green);
            display: inline-block;
        }

        .btn-reset-data {
            background-color: transparent;
            border: 1px solid rgba(255, 255, 255, 0.25);
            color: #E5E7EB;
            font-size: 9.5px;
            font-weight: 500;
            padding: 3px 8px;
            border-radius: 4px;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .btn-reset-data:hover {
            background-color: rgba(255, 255, 255, 0.1);
            border-color: rgba(255, 255, 255, 0.45);
            color: #FFFFFF;
        }

        /* Main Content Area */
        .main-content-wrapper {
            flex: 1;
            display: flex;
            justify-content: center;
            align-items: flex-start;
            padding: 34px 36px;
        }

        .content-card {
            background-color: var(--card-bg);
            border-radius: 14px;
            width: 100%;
            max-width: 1010px;
            padding: 28px 32px 32px 32px;
            box-shadow: 0 12px 32px rgba(15, 23, 42, 0.12);
        }

        /* Card Header */
        .card-header-flex {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 22px;
        }

        .header-icon-box {
            width: 40px;
            height: 40px;
            min-width: 40px;
            border-radius: 10px;
            background-color: #10B954;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }

        .page-main-title {
            font-size: 18px;
            font-weight: 700;
            color: #101828;
            margin: 0;
            line-height: 1.25;
        }

        .page-main-subtitle {
            font-size: 12px;
            color: #667085;
            margin: 2px 0 0 0;
        }

        /* Form Filter Container */
        .schedule-form-box {
            background-color: var(--filter-box-bg);
            border: 1px solid var(--filter-box-border);
            border-radius: 10px;
            padding: 16px 18px 18px 18px;
            margin-bottom: 24px;
        }

        .form-field-label {
            display: block;
            font-size: 11.5px;
            font-weight: 600;
            color: #344054;
            margin-bottom: 6px;
        }

        .custom-control {
            height: 36px;
            font-size: 12px;
            color: #101828;
            background-color: #FFFFFF;
            border: 1px solid #D0D5DD;
            border-radius: 6px;
            padding: 6px 11px;
            box-shadow: none !important;
        }

        .custom-control:focus {
            border-color: var(--brand-green);
        }

        .btn-publish {
            height: 30px;
            width: auto;
            margin: 0 auto;
            padding: 0 16px;
            background-color: var(--brand-green);
            border: none;
            border-radius: 6px;
            color: #FFFFFF;
            font-size: 12px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: background-color 0.15s ease;
        }

        .btn-publish:hover {
            background-color: var(--brand-green-hover);
            color: #FFFFFF;
        }

        /* Schedule Table */
        .table-container {
            width: 100%;
            overflow-x: auto;
        }

        .schedule-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 0;
        }

        .schedule-table thead tr {
            background-color: var(--table-header-bg);
            color: #FFFFFF;
        }

        .schedule-table thead th {
            font-size: 11.5px;
            font-weight: 600;
            padding: 12px 16px;
            border: none;
            white-space: nowrap;
        }

        .schedule-table thead th:first-child {
            border-top-left-radius: 8px;
            border-bottom-left-radius: 8px;
        }

        .schedule-table thead th:last-child {
            border-top-right-radius: 8px;
            border-bottom-right-radius: 8px;
            text-align: center;
        }

        .schedule-table thead th.text-center-col {
            text-align: center;
        }

        .schedule-table tbody tr {
            border-bottom: 1px solid #F2F4F7;
            transition: background-color 0.12s ease;
        }

        .schedule-table tbody tr:last-child {
            border-bottom: none;
        }

        .schedule-table tbody tr:hover {
            background-color: #F9FAFB;
        }

        .schedule-table tbody td {
            padding: 14px 16px;
            font-size: 12px;
            color: #475467;
            vertical-align: middle;
            white-space: nowrap;
        }

        .td-date {
            font-weight: 700;
            color: #101828 !important;
        }

        /* Waste Type Indicators */
        .waste-cell {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-weight: 500;
            color: #344054;
        }

        .dot-biodegradable {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #12C35A;
            display: inline-block;
        }

        .icon-residual {
            color: #667085;
            font-size: 13px;
            line-height: 1;
        }

        .icon-recyclable {
            color: #3B82F6;
            font-size: 13px;
            line-height: 1;
        }

        /* Status Pills */
        .status-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 78px;
            height: 24px;
            padding: 0 12px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 600;
        }

        .status-completed {
            background-color: #E5E7EB;
            color: #4B5563;
        }

        .status-upcoming {
            background-color: #12C35A;
            color: #FFFFFF;
        }

        /* Admin Action Buttons */
        .actions-cell {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }

        .btn-toggle-status {
            background-color: #FFFFFF;
            border: 1px solid #D0D5DD;
            color: #344054;
            font-size: 11px;
            font-weight: 500;
            padding: 4px 11px;
            border-radius: 5px;
            line-height: 1.4;
            transition: all 0.15s ease;
        }

        .btn-toggle-status:hover {
            background-color: #F9FAFB;
            border-color: #98A2B3;
            color: #101828;
        }

        .btn-delete-row {
            background-color: #FFFFFF;
            border: 1px solid #FCA5A5;
            color: #EF4444;
            width: 26px;
            height: 25px;
            border-radius: 5px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            padding: 0;
            transition: all 0.15s ease;
        }

        .btn-delete-row:hover {
            background-color: #FEF2F2;
            border-color: #EF4444;
            color: #DC2626;
        }

        /* Bottom Global Footer Bar */
        .global-footer {
            height: 30px;
            background-color: var(--footer-bg);
            color: #9CA3AF;
            font-size: 10.5px;
            font-weight: 500;
            display: flex;
            align-items: center;
            padding: 0 18px;
            border-top: 1px solid rgba(255, 255, 255, 0.06);
        }

        .footer-green-bar {
            width: 2px;
            height: 12px;
            background-color: var(--brand-green);
            margin-right: 10px;
            display: inline-block;
        }

        /* Mobile Topbar Toggle (Visible only on smaller screens) */
        .mobile-topbar {
            display: none;
            background-color: var(--sidebar-bg);
            color: #FFFFFF;
            padding: 12px 16px;
            align-items: center;
            justify-content: space-between;
        }

        @media (max-width: 991.98px) {
            .mobile-topbar {
                display: flex;
            }
            .sidebar {
                position: fixed;
                top: 0;
                left: -260px;
                height: 100vh;
                transition: left 0.25s ease;
            }
            .sidebar.show {
                left: 0;
            }
            .main-content-wrapper {
                padding: 20px 16px;
            }
            .content-card {
                padding: 20px 18px;
            }
        }
    </style>
    <link rel="stylesheet" href="../asset/admin-portal-theme.css">
</head>
<body>

    <!-- Mobile Navigation Bar -->
    <header class="mobile-topbar">
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-success">BL</span>
            <span class="fw-bold" style="font-size: 13px;">Barangay Lobogon</span>
        </div>
        <button class="btn btn-sm btn-outline-light" type="button" id="sidebarToggleBtn">
            <i class="bi bi-list"></i>
        </button>
    </header>

    <div class="app-shell">
        <!-- Left Sidebar Navigation -->
        <aside class="sidebar" id="appSidebar">
            <div>
                <!-- Barangay Seal & Title -->
                <div class="brand-section">
                    <div class="barangay-seal">
                        <img src="../asset/Logo.png" alt="Barangay Lobogon Logo">
                    </div>
                    <div class="brand-title">Barangay Lobogon</div>
                    <div class="brand-subtitle">ADMINISTRATOR BACK-END</div>
                </div>

                <!-- Menu Items -->
                <nav class="sidebar-nav" aria-label="Sidebar Navigation">
                    <a href="Admin_Overview.php" class="nav-item-link">
                        <span class="nav-item-left">
                            <i class="bi bi-speedometer2"></i>
                            <span>Dashboard Overview</span>
                        </span>
                    </a>

                    <a href="Collection_Schedule.php" class="nav-item-link active" aria-current="page">
                        <span class="nav-item-left">
                            <i class="bi bi-calendar2-week"></i>
                            <span>Collection Schedules</span>
                        </span>
                    </a>

                    <a href="report.php" class="nav-item-link">
                        <span class="nav-item-left">
                            <i class="bi bi-clipboard-check"></i>
                            <span>Waste Weigh-In Logs</span>
                        </span>
                    </a>

                    <a href="Resident_Registry.php" class="nav-item-link">
                        <span class="nav-item-left">
                            <i class="bi bi-people"></i>
                            <span>Resident Households</span>
                        </span>
                        <span class="nav-badge-orange">1</span>
                    </a>

                    <a href="profile.php" class="nav-item-link">
                        <span class="nav-item-left">
                            <i class="bi bi-person"></i>
                            <span>Admin Profile</span>
                        </span>
                    </a>
                    <a href="Database_Backup.php" class="nav-item-link">
                        <span class="nav-item-left">
                            <i class="bi bi-database-lock"></i>
                            <span>Database Backup &amp; Restore</span>
                        </span>
                    </a>
                    <a href="login.php?logout=1" class="nav-item-link">
                        <span class="nav-item-left">
                            <i class="bi bi-box-arrow-right"></i>
                            <span>Log Out</span>
                        </span>
                    </a>
                </nav>
            </div>

            <!-- Sidebar Bottom Admin Info Card -->
            <div class="sidebar-bottom-card">
                <div class="admin-profile-row">
                    <div class="admin-avatar">AD</div>
                    <div>
                        <div class="admin-name">Brgy. Admin Desk</div>
                        <div class="admin-location">Del Carmen, Surigao del<br>Norte</div>
                    </div>
                </div>
                <div class="system-status-row">
                    <div class="status-indicator">
                        <span class="status-dot"></span>
                        <span>System Online</span>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Main Workspace Content -->
        <main class="main-content-wrapper">
            <section class="content-card">
                <!-- Card Header -->
                <div class="card-header-flex">
                    <div class="header-icon-box">
                        <i class="bi bi-calendar-event"></i>
                    </div>
                    <div>
                        <h1 class="page-main-title">Publish &amp; Manage Collection Schedules</h1>
                        <p class="page-main-subtitle">Create pickup schedules visible to residents and update completion statuses.</p>
                    </div>
                </div>

                <!-- Create Schedule Form Box -->
                <?php foreach ($errors as $error): ?>
                    <div class="alert alert-danger" role="alert"><?= h($error) ?></div>
                <?php endforeach; ?>
                <div class="schedule-form-box">
                    <form method="POST" action="" class="row g-3 align-items-end">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="publish">

                        <div class="col-12 col-sm-6 col-lg-3">
                            <label for="collectionDate" class="form-field-label">Collection Date</label>
                            <input type="date" id="collectionDate" name="collection_date" class="form-control custom-control" value="<?= h(date('Y-m-d')) ?>" required>
                        </div>

                        <div class="col-12 col-sm-6 col-lg-4">
                            <label for="timeWindow" class="form-field-label">Time Window</label>
                            <input type="text" id="timeWindow" name="time_window" class="form-control custom-control" value="7:00am - 12:00pm" placeholder="7:00am - 12:00pm" required>
                        </div>

                        <div class="col-6 col-sm-4 col-lg-2">
                            <label for="purokZone" class="form-field-label">Purok / Zone</label>
                            <select id="purokZone" name="purok_zone" class="form-select custom-control">
                                <option value="Purok - 1" selected>Purok - 1</option>
                                <option value="Purok - 2">Purok - 2</option>
                                <option value="Purok - 3">Purok - 3</option>
                                <option value="Purok - 4">Purok - 4</option>
                                <option value="Purok - 5">Purok - 5</option>
                            </select>
                        </div>

                        <div class="col-6 col-sm-4 col-lg-2" style="width: 15.5%;">
                            <label for="wasteCategory" class="form-field-label">Waste Category</label>
                            <select id="wasteCategory" name="waste_category" class="form-select custom-control">
                                <option value="Biodegradable" selected>Biodegradable</option>
                                <option value="Residual">Residual</option>
                                <option value="Recyclable">Recyclable</option>
                            </select>
                        </div>

                        <div class="col-12 col-sm-4 col-lg text-center" style="min-width: 112px;">
                            <button type="submit" class="btn-publish">
                                <i class="bi bi-plus-circle"></i>
                                <span>Publish</span>
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Schedules Data Table -->
                <div class="table-container">
                    <table class="schedule-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Day</th>
                                <th>Time</th>
                                <th>Purok / Zone</th>
                                <th>Waste Type</th>
                                <th class="text-center-col">Status</th>
                                <th>Admin Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($schedules)): ?>
                                <tr>
                                    <td colspan="7" class="text-center py-4 text-muted">
                                        No collection schedules found. Use the form above or click "Reset Data".
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($schedules as $row): ?>
                                    <tr>
                                        <td class="td-date"><?= htmlspecialchars($row['date']) ?></td>
                                        <td><?= htmlspecialchars($row['day']) ?></td>
                                        <td><?= htmlspecialchars($row['time']) ?></td>
                                        <td><?= htmlspecialchars($row['purok']) ?></td>
                                        <td>
                                            <span class="waste-cell">
                                                <?php if ($row['waste_type'] === 'Biodegradable'): ?>
                                                    <span class="dot-biodegradable"></span>
                                                <?php elseif ($row['waste_type'] === 'Residual'): ?>
                                                    <i class="bi bi-trash3-fill icon-residual"></i>
                                                <?php else: ?>
                                                    <i class="bi bi-arrow-repeat icon-recyclable"></i>
                                                <?php endif; ?>
                                                <span><?= htmlspecialchars($row['waste_type']) ?></span>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <?php if (strtolower($row['status']) === 'completed'): ?>
                                                <span class="status-pill status-completed">Completed</span>
                                            <?php else: ?>
                                                <span class="status-pill status-upcoming">Upcoming</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="actions-cell">
                                                <!-- Toggle Status Form -->
                                                <form method="POST" action="" class="m-0">
                                                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="toggle_status">
                                                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                                    <button type="submit" class="btn-toggle-status">Toggle Status</button>
                                                </form>

                                                <!-- Delete Schedule Form -->
                                                <form method="POST" action="" class="m-0">
                                                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                                    <button type="submit" class="btn-delete-row" title="Delete Schedule" aria-label="Delete Schedule">
                                                        <i class="bi bi-trash3"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <!-- Bottom Console Footer Bar -->
    <footer class="global-footer">
        <span class="footer-green-bar"></span>
        <span>Barangay Lobogon — Administrator Back-End Console</span>
    </footer>

    <!-- Bootstrap 5.3.3 JS Bundle CDN -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?= h((string) data_revision($db)) ?>" defer></script>
    <script>
        // Responsive sidebar toggle for mobile/tablet screens
        const toggleBtn = document.getElementById('sidebarToggleBtn');
        const sidebar = document.getElementById('appSidebar');
        if (toggleBtn && sidebar) {
            toggleBtn.addEventListener('click', () => {
                sidebar.classList.toggle('show');
            });
        }
    </script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
