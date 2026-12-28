<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['toggle_status_index'])) {
    verify_csrf();
    $residentId = filter_input(INPUT_POST, 'toggle_status_index', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$residentId) {
        http_response_code(400);
        exit('Invalid resident.');
    }

    $account = current_account();
    $accountId = (int) $account['id'];
    $db->begin_transaction();
    try {
        $toggle = $db->prepare(
            "UPDATE residents
             SET account_status = CASE WHEN account_status = 'active' THEN 'pending' ELSE 'active' END
             WHERE id = ? AND account_status IN ('active', 'pending')"
        );
        $toggle->bind_param('i', $residentId);
        $toggle->execute();
        $changed = $toggle->affected_rows > 0;
        $toggle->close();
        if ($changed) {
            log_activity($db, $accountId, 'admin', 'updated', 'resident', $residentId, 'Changed resident verification status');
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

$households = [];
$result = $db->query(
    "SELECT id, full_name, address, contact_number, purok, household_number, account_status
     FROM residents
     WHERE account_status IN ('active', 'pending')
     ORDER BY id DESC"
);
while ($row = $result->fetch_assoc()) {
    $households[] = [
        'id' => (int) $row['id'],
        'household_no' => $row['household_number'] ?: '—',
        'name' => $row['full_name'],
        'purok_addr' => trim(($row['purok'] ? $row['purok'] . ' • ' : '') . $row['address']),
        'contact' => $row['contact_number'],
        'status' => $row['account_status'] === 'active' ? 'Verified' : 'Pending',
    ];
}

$pendingCountResult = $db->query("SELECT COUNT(*) AS total FROM residents WHERE account_status = 'pending'");
$pending_count = (int) $pendingCountResult->fetch_assoc()['total'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Barangay Lobogon — Resident Households & Verification</title>

    <!-- Google Fonts: Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Bootstrap 5.3.3 CSS CDN -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">

    <!-- Bootstrap Icons CDN -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>
        :root {
            --sidebar-bg: #0c141d;
            --sidebar-border: #1b2836;
            --sidebar-text: #cbd5e1;
            --sidebar-muted: #94a3b8;
            --accent-green: #00c853;
            --accent-green-dark: #008f45;
            --main-bg-top: #b5c7d3;
            --main-bg-mid: #a9bcc9;
            --main-bg-bottom: #9db0be;
            --card-bg: #ffffff;
            --table-header-bg: #0f172a;
            --text-dark: #0f172a;
            --text-body: #334155;
            --text-muted: #64748b;
            --footer-bg: #0c141d;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: linear-gradient(125deg, var(--main-bg-top) 0%, var(--main-bg-mid) 48%, var(--main-bg-bottom) 100%);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            color: var(--text-dark);
            overflow-x: hidden;
        }

        /* Layout Wrapper */
        .app-wrapper {
            display: flex;
            flex: 1;
            min-height: calc(100vh - 28px);
        }

        /* Sidebar Styling */
        .sidebar {
            width: 245px;
            min-width: 245px;
            background-color: var(--sidebar-bg);
            color: #ffffff;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 24px 14px 16px 14px;
            transition: transform 0.25s ease-in-out;
            z-index: 1040;
        }

        /* Barangay Seal Header */
        .brand-section {
            text-align: center;
            margin-bottom: 28px;
        }

        .seal-wrapper {
            width: 58px;
            height: 58px;
            margin: 0 auto 12px auto;
            border-radius: 50%;
            background-color: #ffffff;
            padding: 2px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.35);
        }

        .seal-wrapper img {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            object-fit: cover;
        }

        .brand-title {
            font-size: 13.5px;
            font-weight: 700;
            color: #ffffff;
            margin: 0 0 3px 0;
            letter-spacing: 0.1px;
        }

        .brand-subtitle {
            font-size: 9.5px;
            font-weight: 700;
            color: var(--accent-green);
            letter-spacing: 0.6px;
            text-transform: uppercase;
            margin: 0;
        }

        /* Navigation Menu */
        .nav-menu {
            list-style: none;
            padding: 0;
            margin: 0;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .nav-link-custom {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 14px;
            border-radius: 7px;
            color: #cbd5e1;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 500;
            transition: all 0.15s ease;
        }

        .nav-link-custom:hover {
            background-color: rgba(255, 255, 255, 0.06);
            color: #ffffff;
        }

        .nav-link-custom.active {
            background-color: var(--accent-green);
            color: #ffffff;
            font-weight: 600;
            box-shadow: 0 4px 14px rgba(16, 185, 129, 0.32);
        }

        .nav-link-left {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .nav-link-left i {
            font-size: 15px;
            line-height: 1;
        }

        /* White circular badge when Resident Households is active */
        .badge-count-active {
            background-color: #ffffff;
            color: #10b981;
            font-size: 10.5px;
            font-weight: 700;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        /* Bottom Admin Profile Card */
        .admin-card {
            background-color: #151f2c;
            border: 1px solid #243042;
            border-radius: 10px;
            padding: 12px;
            margin-top: 20px;
        }

        .admin-info {
            display: flex;
            align-items: center;
            gap: 10px;
            padding-bottom: 10px;
            border-bottom: 1px solid #243042;
            margin-bottom: 9px;
        }

        .admin-avatar {
            width: 34px;
            height: 34px;
            min-width: 34px;
            border-radius: 50%;
            background-color: var(--accent-green);
            color: #ffffff;
            font-size: 12px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .admin-details h6 {
            font-size: 11.5px;
            font-weight: 600;
            color: #ffffff;
            margin: 0 0 2px 0;
        }

        .admin-details p {
            font-size: 9.5px;
            color: var(--sidebar-muted);
            margin: 0;
            line-height: 1.25;
        }

        .admin-status-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .status-indicator {
            display: flex;
            align-items: center;
            gap: 5px;
            font-size: 10px;
            font-weight: 500;
            color: var(--accent-green);
        }

        .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background-color: var(--accent-green);
        }

        .btn-reset-data {
            background-color: #1e293b;
            border: 1px solid #475569;
            color: #e2e8f0;
            font-size: 9.5px;
            font-weight: 500;
            padding: 2px 7px;
            border-radius: 4px;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }

        .btn-reset-data:hover {
            background-color: #334155;
            color: #ffffff;
        }

        /* Main Content Area */
        .main-content {
            flex: 1;
            padding: 36px 40px;
            display: flex;
            justify-content: center;
            align-items: flex-start;
        }

        /* White Content Card */
        .content-card {
            background-color: var(--card-bg);
            border-radius: 12px;
            box-shadow: 0 10px 28px rgba(15, 23, 42, 0.12);
            padding: 26px 28px 30px 28px;
            width: 100%;
            max-width: 1040px;
        }

        /* Card Header Row */
        .card-header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 14px;
            margin-bottom: 22px;
        }

        .card-header-left {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .header-icon-box {
            width: 40px;
            height: 40px;
            min-width: 40px;
            background-color: var(--accent-green);
            border-radius: 9px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-size: 19px;
        }

        .header-text h1 {
            font-size: 16.5px;
            font-weight: 700;
            color: #0f172a;
            margin: 0 0 2px 0;
        }

        .header-text p {
            font-size: 11.5px;
            color: #64748b;
            margin: 0;
        }

        .btn-register-household {
            background-color: #1c2430;
            color: #ffffff;
            border: none;
            border-radius: 7px;
            padding: 9px 15px;
            font-size: 11.5px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }

        .btn-register-household:hover {
            background-color: #0f172a;
            color: #ffffff;
        }

        /* Data Table Wrapper */
        .table-wrapper {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            overflow-x: auto;
        }

        .table-custom {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 0;
            min-width: 740px;
        }

        .table-custom thead {
            background-color: var(--table-header-bg);
        }

        .table-custom thead th {
            color: #ffffff;
            font-size: 11px;
            font-weight: 600;
            padding: 12px 18px;
            border: none;
            white-space: nowrap;
        }

        .table-custom tbody tr {
            background-color: #ffffff;
            border-bottom: 1px solid #f1f5f9;
        }

        .table-custom tbody tr:last-child {
            border-bottom: none;
        }

        .table-custom tbody td {
            padding: 14px 18px;
            font-size: 11.5px;
            color: #334155;
            vertical-align: middle;
        }

        .household-num-text {
            color: #0f172a;
            font-weight: 700;
        }

        .resident-name-text {
            color: #1e293b;
            font-weight: 500;
        }

        .purok-address-text {
            color: #475569;
            font-weight: 400;
        }

        .contact-num-text {
            color: #334155;
            font-weight: 400;
        }

        /* Verification Status Pills */
        .status-pill-verified {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background-color: #10b981;
            color: #ffffff;
            font-size: 10.5px;
            font-weight: 600;
            padding: 4px 16px;
            border-radius: 999px;
            min-width: 76px;
        }

        .status-pill-pending {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background-color: #fef3c7;
            color: #b45309;
            font-size: 10.5px;
            font-weight: 600;
            padding: 4px 16px;
            border-radius: 999px;
            min-width: 76px;
        }

        /* Admin Action Buttons */
        .btn-action-revoke {
            background-color: #ffffff;
            border: 1px solid #94a3b8;
            color: #475569;
            font-size: 10.5px;
            font-weight: 500;
            padding: 3px 11px;
            border-radius: 4px;
            min-width: 60px;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .btn-action-revoke:hover {
            background-color: #f8fafc;
            border-color: #64748b;
            color: #0f172a;
        }

        .btn-action-approve {
            background-color: #16a34a;
            border: 1px solid #16a34a;
            color: #ffffff;
            font-size: 10.5px;
            font-weight: 600;
            padding: 3px 11px;
            border-radius: 4px;
            min-width: 60px;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .btn-action-approve:hover {
            background-color: #15803d;
            border-color: #15803d;
        }

        /* Bottom Status Footer Bar */
        .bottom-status-bar {
            height: 28px;
            background-color: var(--footer-bg);
            color: #cbd5e1;
            font-size: 10.5px;
            font-weight: 500;
            display: flex;
            align-items: center;
            padding: 0 14px;
            gap: 8px;
            z-index: 1050;
        }

        .footer-green-bar {
            width: 3px;
            height: 12px;
            background-color: var(--accent-green);
            border-radius: 1px;
        }

        /* Mobile Topbar Toggle (Responsive support for mobile/tablet) */
        .mobile-topbar {
            display: none;
            background-color: var(--sidebar-bg);
            color: #ffffff;
            padding: 10px 16px;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--sidebar-border);
        }

        @media (max-width: 991.98px) {
            .mobile-topbar {
                display: flex;
            }

            .sidebar {
                position: fixed;
                top: 0;
                left: 0;
                bottom: 28px;
                transform: translateX(-100%);
            }

            .sidebar.show {
                transform: translateX(0);
            }

            .main-content {
                padding: 20px 16px;
            }
        }
    </style>
    <link rel="stylesheet" href="../asset/admin-portal-theme.css">
</head>
<body>

    <!-- Mobile Navigation Header -->
    <header class="mobile-topbar">
        <div class="d-flex align-items-center gap-2">
            <span class="fw-bold" style="font-size: 13px;">Barangay Lobogon</span>
            <span class="badge bg-success" style="font-size: 9px;">ADMIN</span>
        </div>
        <button class="btn btn-sm btn-outline-light" type="button" id="sidebarToggle" aria-label="Toggle Menu">
            <i class="bi bi-list"></i>
        </button>
    </header>

    <div class="app-wrapper">
        <!-- Left Navigation Sidebar -->
        <aside class="sidebar" id="sidebar">
            <div>
                <!-- Barangay Seal & Title -->
                <div class="brand-section">
                    <div class="seal-wrapper">
                        <img src="../asset/Logo.png" alt="Barangay Lobogon Logo">
                    </div>
                    <h2 class="brand-title">Barangay Lobogon</h2>
                    <p class="brand-subtitle">ADMINISTRATOR BACK-END</p>
                </div>

                <!-- Sidebar Navigation Links -->
                <nav aria-label="Sidebar Navigation">
                    <ul class="nav-menu">
                        <li>
                            <a href="Admin_Overview.php" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-speedometer2"></i>
                                    <span>Dashboard Overview</span>
                                </span>
                            </a>
                        </li>
                        <li>
                            <a href="Collection_Schedule.php" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-calendar2-week"></i>
                                    <span>Collection Schedules</span>
                                </span>
                            </a>
                        </li>
                        <li>
                            <a href="report.php" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-clipboard2-data"></i>
                                    <span>Waste Weigh-In Logs</span>
                                </span>
                            </a>
                        </li>
                        <li>
                            <a href="Resident_Registry.php" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-people"></i>
                                    <span>Resident Registry</span>
                                </span>
                                <?php if ($pending_count > 0): ?>
                                    <span class="badge-count-active"><?php echo $pending_count; ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                        <li>
                            <a href="profile.php" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-person"></i>
                                    <span>Admin Profile</span>
                                </span>
                            </a>
                        </li>
                        <li>
                            <a href="Database_Backup.php" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-database-lock"></i>
                                    <span>Database Backup &amp; Restore</span>
                                </span>
                            </a>
                        </li>
                        <li>
                            <a href="login.php?logout=1" class="nav-link-custom">
                                <span class="nav-link-left">
                                    <i class="bi bi-box-arrow-right"></i>
                                    <span>Log Out</span>
                                </span>
                            </a>
                        </li>
                    </ul>
                </nav>
            </div>

            <!-- Bottom Admin Desk Card -->
            <div class="admin-card">
                <div class="admin-info">
                    <div class="admin-avatar">AD</div>
                    <div class="admin-details">
                        <h6>Brgy. Admin Desk</h6>
                        <p>Del Carmen, Surigao del<br>Norte</p>
                    </div>
                </div>
                <div class="admin-status-row">
                    <div class="status-indicator">
                        <span class="status-dot"></span>
                        <span>System Online</span>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Main Content Area -->
        <main class="main-content">
            <section class="content-card">
                <!-- Card Header Row -->
                <div class="card-header-row">
                    <div class="card-header-left">
                        <div class="header-icon-box">
                            <i class="bi bi-people-fill"></i>
                        </div>
                        <div class="header-text">
                            <h1>Resident Households &amp; Verification</h1>
                            <p>Approve resident accounts and verify Barangay Lobogon household numbers.</p>
                        </div>
                    </div>

                    <a class="btn-register-household" href="add-resident.php">
                        <i class="bi bi-person-plus-fill"></i>
                        <span>Add Resident</span>
                    </a>
                </div>

                <!-- Households Table -->
                <div class="table-wrapper">
                    <table class="table-custom">
                        <thead>
                            <tr>
                                <th style="width: 14%;">Household #</th>
                                <th style="width: 19%;">Resident Name</th>
                                <th style="width: 24%;">Purok &amp; Address</th>
                                <th style="width: 17%;">Contact Number</th>
                                <th style="width: 14%; text-align: center;">Verification Status</th>
                                <th style="width: 12%; text-align: center;">Admin Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($households as $index => $row): ?>
                                <tr>
                                    <td class="household-num-text"><?php echo h($row['household_no']); ?></td>
                                    <td class="resident-name-text"><?php echo h($row['name']); ?></td>
                                    <td class="purok-address-text"><?php echo h($row['purok_addr']); ?></td>
                                    <td class="contact-num-text"><?php echo h($row['contact']); ?></td>
                                    <td style="text-align: center;">
                                        <?php if ($row['status'] === 'Verified'): ?>
                                            <span class="status-pill-verified">Verified</span>
                                        <?php else: ?>
                                            <span class="status-pill-pending">Pending</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <form method="POST" action="" class="m-0 d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                            <input type="hidden" name="toggle_status_index" value="<?php echo (int) $row['id']; ?>">
                                            <?php if ($row['status'] === 'Verified'): ?>
                                                <button type="submit" class="btn-action-revoke">Revoke</button>
                                            <?php else: ?>
                                                <button type="submit" class="btn-action-approve">Approve</button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <!-- Bottom Console Status Bar -->
    <footer class="bottom-status-bar">
        <span class="footer-green-bar"></span>
        <span>Barangay Lobogon — Administrator Back-End Console</span>
    </footer>

    <!-- Bootstrap 5.3.3 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>

    <!-- Mobile Sidebar Toggle Script -->
    <script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const toggleBtn = document.getElementById('sidebarToggle');
            const sidebar = document.getElementById('sidebar');

            if (toggleBtn && sidebar) {
                toggleBtn.addEventListener('click', function () {
                    sidebar.classList.toggle('show');
                });
            }
        });
    </script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
