<?php
// Barangay Lobogon Waste Collection Management - My Profile (Admin Profile)
$pageTitle = "My Profile - Barangay Lobogon";
$activePage = "profile";
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');
log_page_view($db, 'admin', 'profile');

$profileErrors = [];
$currentAdminId = (int) current_account()['id'];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $fullName = trim($_POST['full_name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $phone = trim($_POST['phone'] ?? '');
        $officeCode = trim($_POST['office_code'] ?? '');
        $address = trim($_POST['address'] ?? '');

        if ($fullName === '' || strlen($fullName) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $profileErrors[] = 'Enter a valid name and email address.';
        }
        if (strlen($phone) > 40 || strlen($officeCode) > 40 || strlen($address) > 255) {
            $profileErrors[] = 'Phone, office code, or address is too long.';
        }
        $emailCheck = $db->prepare('SELECT id FROM user_accounts WHERE email = ? AND id <> ? LIMIT 1');
        $emailCheck->bind_param('si', $email, $currentAdminId);
        $emailCheck->execute();
        $emailTaken = $emailCheck->get_result()->fetch_assoc();
        $emailCheck->close();
        if ($emailTaken) {
            $profileErrors[] = 'That email address is already in use.';
        }

        if (!$profileErrors) {
            $update = $db->prepare('UPDATE user_accounts SET full_name = ?, email = ?, phone = ?, office_code = ?, address = ? WHERE id = ?');
            $update->bind_param('sssssi', $fullName, $email, $phone, $officeCode, $address, $currentAdminId);
            $update->execute();
            $update->close();
            $_SESSION['account']['full_name'] = $fullName;
            $_SESSION['account']['email'] = $email;
            log_activity($db, $currentAdminId, 'admin', 'updated', 'admin_profile', $currentAdminId, 'Administrator profile updated');
            header('Location: profile.php?saved=profile');
            exit;
        }
    } elseif ($action === 'update_password') {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $passwordQuery = $db->prepare('SELECT password_hash FROM user_accounts WHERE id = ?');
        $passwordQuery->bind_param('i', $currentAdminId);
        $passwordQuery->execute();
        $passwordHash = $passwordQuery->get_result()->fetch_assoc()['password_hash'];
        $passwordQuery->close();

        if (!password_verify($currentPassword, $passwordHash)) {
            $profileErrors[] = 'The current password is incorrect.';
        } elseif (strlen($newPassword) < 10) {
            $profileErrors[] = 'New password must contain at least 10 characters.';
        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $profileErrors[] = 'The new password confirmation does not match.';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $update = $db->prepare('UPDATE user_accounts SET password_hash = ? WHERE id = ?');
            $update->bind_param('si', $newHash, $currentAdminId);
            $update->execute();
            $update->close();
            log_activity($db, $currentAdminId, 'admin', 'changed_password', 'admin_account', $currentAdminId, 'Administrator password changed');
            header('Location: profile.php?saved=password');
            exit;
        }
    }
}

$profileQuery = $db->prepare('SELECT full_name, email, phone, office_code, address, status, created_at FROM user_accounts WHERE id = ? AND role = \'admin\'');
$profileQuery->bind_param('i', $currentAdminId);
$profileQuery->execute();
$adminProfile = $profileQuery->get_result()->fetch_assoc();
$profileQuery->close();

$admin = [
    "initials" => strtoupper(substr($adminProfile['full_name'], 0, 1)),
    "full_name" => $adminProfile['full_name'],
    "email" => $adminProfile['email'],
    "phone" => $adminProfile['phone'] ?? '',
    "office_code" => $adminProfile['office_code'] ?? '',
    "address" => $adminProfile['address'] ?? '',
    "account_type" => "Barangay Administrator",
    "account_created" => date('F j, Y', strtotime($adminProfile['created_at'])),
    "status" => ucfirst($adminProfile['status']),
    "profile_role" => "Barangay administrator",
    "profile_note" => "Monitor collections, residents, and reports from one place."
];

$quickActions = [
    ["label" => "Edit Profile", "icon" => "bi-person-fill", "href" => "#personalInfoForm"],
    ["label" => "Change Password", "icon" => "bi-lock-fill", "href" => "#changePasswordForm"],
    ["label" => "Collection Schedule", "icon" => "bi-calendar3", "href" => "Collection_Schedule.php"]
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($pageTitle); ?></title>

    <!-- Bootstrap 5.3 CSS & Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <!-- Google Font: Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --bg-white: #ffffff;
            --bg-panel: #ffffff;
            --text-primary: #111827;
            --text-secondary: #6b7280;
            --nav-active-bg: #00c853;
            --header-green: #087c3d;
            --green-card-bg: #a7f3d0;
            --dark-header-green: #066331;
            --btn-green: #087c3d;
            --input-gray-bg: #d9dee2;
            --footer-bar-green: #00a651;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: linear-gradient(125deg, #b5c7d3 0%, #a9bcc9 48%, #9db0be 100%);
            background-image: none;
            color: var(--text-primary);
            min-height: 100vh;
            overflow-x: hidden;
        }

        .app-shell {
            display: flex;
            min-height: 100vh;
            position: relative;
        }

        /* Left Sidebar */
        .sidebar {
            width: 245px;
            min-width: 245px;
            background-color: #0c141d;
            border-right: 1px solid #1b2836;
            padding: 20px 16px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            z-index: 20;
        }

        .brand-logo {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #16a34a;
            background: #ecfdf5;
        }

        .brand-title {
            font-size: 15px;
            font-weight: 700;
            color: #ffffff;
            margin: 12px 0 2px;
            line-height: 1.25;
        }

        .brand-subtitle {
            font-size: 11px;
            color: #94a3b8;
            margin: 0 0 20px;
            line-height: 1.35;
        }


        .nav-item-link {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 10px 14px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 500;
            color: #cbd5e1;
            text-decoration: none;
            margin-bottom: 4px;
            transition: background-color 0.15s ease, color 0.15s ease;
        }

        .nav-item-link i {
            font-size: 15px;
            width: 18px;
            text-align: center;
        }

        .nav-item-link:hover {
            background-color: rgba(255, 255, 255, 0.07);
            color: #ffffff;
        }

        .nav-item-link.active {
            background-color: var(--nav-active-bg);
            color: #ffffff;
            font-weight: 600;
        }

        .profile-card {
            border: 1px solid #263442;
            border-radius: 12px;
            padding: 12px;
            background-color: #17212c;
            margin-top: 24px;
        }

        .avatar-circle {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background-color: #dbeafe;
            color: #1d4ed8;
            font-size: 12px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .profile-name {
            font-size: 12px;
            font-weight: 700;
            color: #ffffff;
            line-height: 1.25;
        }

        .profile-role {
            font-size: 10.5px;
            color: #94a3b8;
            line-height: 1.25;
        }

        .profile-note {
            font-size: 10px;
            color: #94a3b8;
            line-height: 1.35;
            margin-top: 8px;
            margin-bottom: 0;
        }

        /* Main Wrapper + Stage */
        .main-wrapper {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
        }

        .main-stage {
            flex: 1;
            position: relative;
            padding: 22px 26px 26px;
            overflow: hidden;
            background: linear-gradient(125deg, #b5c7d3 0%, #a9bcc9 48%, #9db0be 100%);
        }

        .bg-decor-building {
            position: absolute;
            left: 16px;
            top: 295px;
            width: 118px;
            height: 360px;
            background-color: #f3e8c8;
            border-radius: 4px;
            z-index: 0;
            pointer-events: none;
            padding: 18px 14px;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            grid-auto-rows: 16px;
            gap: 14px 10px;
        }

        .bg-decor-building span {
            background-color: #bde0ef;
            border-radius: 2px;
        }

        .bg-decor-bin {
            position: absolute;
            left: 2px;
            bottom: 62px;
            width: 68px;
            height: 82px;
            background-color: #0b8a36;
            border-radius: 4px;
            z-index: 1;
            pointer-events: none;
        }

        .bg-decor-bin::before {
            content: "";
            position: absolute;
            top: -10px;
            left: -5px;
            right: -5px;
            height: 10px;
            background-color: #09752d;
            border-radius: 3px;
        }

        .bg-decor-circle-right {
            position: absolute;
            right: -46px;
            top: 410px;
            width: 96px;
            height: 96px;
            border-radius: 50%;
            background-color: #10b981;
            z-index: 0;
            pointer-events: none;
        }

        .bg-decor-building,
        .bg-decor-bin,
        .bg-decor-circle-right {
            display: none;
        }

        .content-container {
            position: relative;
            z-index: 2;
            max-width: 1160px;
            margin: 0 auto;
            background-color: var(--bg-panel);
            border-radius: 18px;
            padding: 24px 26px;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.06);
        }

        /* Header */
        .header-icon-circle {
            width: 42px;
            height: 42px;
            border-radius: 50%;
            background-color: #09a637;
            color: #ffffff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .header-title {
            font-size: 22px;
            font-weight: 800;
            color: #147a32;
            letter-spacing: -0.02em;
            margin: 0;
            line-height: 1.15;
        }

        .header-sub {
            font-size: 11.5px;
            color: #6b7280;
            margin: 2px 0 0;
        }

        /* Personal Information Card */
        .personal-info-card {
            background-color: var(--green-card-bg);
            border-radius: 14px;
            padding: 18px 20px 22px;
        }

        .section-pill-heading {
            display: inline-block;
            background-color: var(--dark-header-green);
            color: #ffffff;
            font-size: 12.5px;
            font-weight: 700;
            padding: 7px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        .admin-seal-avatar {
            width: 118px;
            height: 118px;
            border-radius: 50%;
            background-color: #10b946;
            border: 4px solid #ffffff;
            color: #ffffff;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
            margin: 0 auto 12px;
        }

        .admin-seal-initials {
            font-size: 26px;
            font-weight: 800;
            line-height: 1;
            letter-spacing: 0.02em;
        }

        .admin-seal-tag {
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 0.08em;
            margin-top: 3px;
            opacity: 0.95;
        }

        .btn-edit-profile {
            background-color: #14532d;
            color: #ffffff;
            border: none;
            font-size: 10.5px;
            font-weight: 600;
            padding: 5px 12px;
            border-radius: 6px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .btn-edit-profile:hover {
            background-color: #0b3b1e;
            color: #ffffff;
        }

        .field-label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            color: #111827;
            margin-bottom: 4px;
        }

        .profile-input {
            background-color: var(--input-gray-bg);
            border: none;
            border-radius: 7px;
            height: 33px;
            font-size: 11.5px;
            font-weight: 500;
            color: #1f2937;
            padding: 0 12px;
            width: 100%;
        }

        .profile-input:focus {
            outline: none;
            background-color: #cdd3d8;
        }

        /* Quick Actions Card */
        .quick-actions-card {
            background-color: var(--green-card-bg);
            border-radius: 14px;
            padding: 16px 20px 18px;
            margin-top: 14px;
        }

        .quick-actions-title {
            font-size: 12.5px;
            font-weight: 700;
            color: #111827;
            margin: 0 0 12px;
        }

        .quick-action-btn {
            background-color: #ffffff;
            color: #111827;
            border: none;
            border-radius: 8px;
            padding: 10px 10px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 4px;
            text-decoration: none;
            font-size: 11px;
            font-weight: 600;
            height: 100%;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
            transition: background-color 0.15s ease;
        }

        .quick-action-btn:hover {
            background-color: #f3f4f6;
            color: #111827;
        }

        .quick-action-btn i {
            font-size: 15px;
            color: #111827;
        }

        /* Right Column Cards: Account Information & Change Passwords */
        .green-section-box {
            background-color: var(--green-card-bg);
            border-radius: 14px;
            overflow: hidden;
        }

        .green-box-header {
            background-color: var(--dark-header-green);
            color: #ffffff;
            font-size: 12.5px;
            font-weight: 700;
            padding: 10px 18px;
        }

        .green-box-body {
            padding: 16px 18px 18px;
        }

        .account-info-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 12px;
            font-size: 11.5px;
        }

        .account-info-row:last-child {
            margin-bottom: 0;
        }

        .account-info-key {
            font-weight: 700;
            color: #111827;
            display: inline-flex;
            align-items: center;
            gap: 7px;
        }

        .account-type-pill {
            background-color: #0b8a36;
            color: #ffffff;
            font-size: 10.5px;
            font-weight: 700;
            padding: 3px 12px;
            border-radius: 999px;
        }

        .account-created-date {
            font-size: 11.5px;
            font-weight: 700;
            color: #111827;
        }

        .account-status-pill {
            background-color: #0b8a36;
            color: #ffffff;
            font-size: 10.5px;
            font-weight: 700;
            padding: 3px 14px;
            border-radius: 999px;
        }

        /* Password Inputs */
        .password-input-wrap {
            position: relative;
            margin-bottom: 12px;
        }

        .password-input-icon {
            position: absolute;
            left: 11px;
            top: 50%;
            transform: translateY(-50%);
            color: #111827;
            font-size: 12px;
            pointer-events: none;
        }

        .password-input {
            background-color: var(--input-gray-bg);
            border: none;
            border-radius: 7px;
            height: 35px;
            font-size: 11.5px;
            font-weight: 500;
            color: #1f2937;
            padding: 0 12px 0 32px;
            width: 100%;
        }

        .password-input::placeholder {
            color: #4b5563;
        }

        .password-input:focus {
            outline: none;
            background-color: #cdd3d8;
        }

        .btn-update-password {
            background-color: var(--btn-green);
            color: #ffffff;
            border: none;
            font-size: 11.5px;
            font-weight: 700;
            padding: 7px 22px;
            border-radius: 7px;
        }

        .btn-update-password:hover {
            background-color: #096f2b;
            color: #ffffff;
        }

        /* Bottom Green Footer Strip */
        .bottom-status-bar {
            background-color: var(--footer-bar-green);
            color: #ffffff;
            font-size: 11.5px;
            font-weight: 700;
            padding: 11px 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 28px;
            flex-wrap: wrap;
            z-index: 15;
        }

        .bottom-divider {
            opacity: 0.7;
            font-weight: 400;
        }

        /* Responsive Adjustments */
        @media (max-width: 991.98px) {
            .app-shell {
                flex-direction: column;
            }
            .sidebar {
                width: 100%;
                min-width: 100%;
                border-right: none;
                border-bottom: 1px solid #e2e8f0;
                padding: 14px 16px;
            }
            .main-stage {
                padding: 14px;
            }
            .content-container {
                padding: 18px 16px;
            }
        }
    </style>
    <link rel="stylesheet" href="../asset/admin-portal-theme.css">
</head>
<body>

<div class="app-shell">
    <!-- Left Sidebar -->
    <aside class="sidebar">
        <div>
            <img
                src="../asset/Logo.png"
                alt="Barangay Lobogon Seal"
                class="brand-logo"
            >
            <h1 class="brand-title">Barangay Lobogon</h1>
            <p class="brand-subtitle">Waste collection management</p>

            <nav id="adminSidebarNav" aria-label="Main Navigation">
                <a href="Admin_Overview.php" class="nav-item-link"><i class="bi bi-speedometer2"></i><span>Dashboard Overview</span></a>
                <a href="Collection_Schedule.php" class="nav-item-link">
                    <i class="bi bi-calendar3"></i>
                    <span>Collection Schedules</span>
                </a>
                <a href="report.php" class="nav-item-link">
                    <i class="bi bi-clipboard-data"></i>
                    <span>Waste Weigh-In Logs</span>
                </a>
                <a href="Resident_Registry.php" class="nav-item-link">
                    <i class="bi bi-people"></i>
                    <span>Resident Households</span>
                </a>
                <a href="profile.php" class="nav-item-link active">
                    <i class="bi bi-person"></i>
                    <span>Admin Profile</span>
                </a>
                <a href="Database_Backup.php" class="nav-item-link">
                    <i class="bi bi-database-lock"></i>
                    <span>Database Backup &amp; Restore</span>
                </a>
                <a href="login.php?logout=1" class="nav-item-link">
                    <i class="bi bi-box-arrow-right"></i>
                    <span>Log Out</span>
                </a>
            </nav>
        </div>

        <div class="profile-card">
            <div class="d-flex align-items-center gap-2">
                <span class="avatar-circle"><?php echo htmlspecialchars($admin["initials"]); ?></span>
                <div>
                    <div class="profile-name"><?php echo htmlspecialchars($admin["full_name"]); ?></div>
                    <div class="profile-role"><?php echo htmlspecialchars($admin["profile_role"]); ?></div>
                </div>
            </div>
            <p class="profile-note"><?php echo htmlspecialchars($admin["profile_note"]); ?></p>
        </div>
    </aside>

    <!-- Main Right Section -->
    <div class="main-wrapper">
        <main class="main-stage">
            <!-- Decorative Background Shapes -->
            <div class="bg-decor-building">
                <span></span><span></span><span></span>
                <span></span><span></span><span></span>
                <span></span><span></span><span></span>
            </div>
            <div class="bg-decor-bin"></div>
            <div class="bg-decor-circle-right"></div>

            <div class="content-container">
                <!-- Header -->
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="header-icon-circle">
                        <i class="bi bi-person"></i>
                    </span>
                    <div>
                        <h2 class="header-title">My Profile</h2>
                        <p class="header-sub">View and manage your administrator personal information and account settings.</p>
                    </div>
                </div>

                <div class="row g-3 align-items-start">
                    <!-- Left Column: Personal Information + Quick Actions -->
                    <div class="col-12 col-lg-7">
                        <div class="personal-info-card">
                            <div class="section-pill-heading">Personal Information</div>

                            <form id="personalInfoForm" method="post" action="">
                                <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                <input type="hidden" name="action" value="update_profile">
                                <?php foreach ($profileErrors as $error): ?><div class="alert alert-danger py-2"><?php echo h($error); ?></div><?php endforeach; ?>
                                <?php if (($_GET['saved'] ?? '') === 'profile'): ?><div class="alert alert-success py-2">Profile updated.</div><?php elseif (($_GET['saved'] ?? '') === 'password'): ?><div class="alert alert-success py-2">Password updated.</div><?php endif; ?>
                                <div class="row g-3 align-items-start">
                                    <div class="col-12 col-sm-4 text-center pt-1">
                                        <div class="admin-seal-avatar">
                                            <span class="admin-seal-initials"><?php echo htmlspecialchars($admin["initials"]); ?></span>
                                            <span class="admin-seal-tag">ADMIN</span>
                                        </div>
                                        <button type="button" class="btn btn-edit-profile">
                                            <i class="bi bi-camera"></i> Edit Profile
                                        </button>
                                    </div>

                                    <div class="col-12 col-sm-8">
                                        <div class="mb-2">
                                            <label for="fullName" class="field-label">Full name</label>
                                            <input
                                                type="text"
                                                id="fullName"
                                                name="full_name"
                                                class="profile-input"
                                                value="<?php echo htmlspecialchars($admin["full_name"]); ?>"
                                            >
                                        </div>

                                        <div class="mb-2">
                                            <label for="emailAddress" class="field-label">
                                                <i class="bi bi-envelope-fill me-1"></i>Email Address
                                            </label>
                                            <input
                                                type="email"
                                                id="emailAddress"
                                                name="email"
                                                class="profile-input"
                                                value="<?php echo htmlspecialchars($admin["email"]); ?>"
                                            >
                                        </div>

                                        <div class="mb-2">
                                            <label for="phoneNumber" class="field-label">Phone Number</label>
                                            <input
                                                type="text"
                                                id="phoneNumber"
                                                name="phone"
                                                class="profile-input"
                                                value="<?php echo htmlspecialchars($admin["phone"]); ?>"
                                            >
                                        </div>

                                        <div class="mb-2">
                                            <label for="officeCode" class="field-label">Office / Barangay Code</label>
                                            <input
                                                type="text"
                                                id="officeCode"
                                                name="office_code"
                                                class="profile-input"
                                                value="<?php echo htmlspecialchars($admin["office_code"]); ?>"
                                            >
                                        </div>

                                        <div>
                                            <label for="address" class="field-label">Address</label>
                                            <input
                                                type="text"
                                                id="address"
                                                name="address"
                                                class="profile-input"
                                                value="<?php echo htmlspecialchars($admin["address"]); ?>"
                                            >
                                        </div>
                                        <div class="mt-3">
                                            <button type="submit" class="btn btn-success">Save Profile</button>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- Quick Actions -->
                        <div class="quick-actions-card">
                            <h3 class="quick-actions-title">Quick Actions</h3>
                            <div class="row g-2">
                                <?php foreach ($quickActions as $action): ?>
                                    <div class="col-6 col-sm-3">
                                        <a href="<?php echo htmlspecialchars($action["href"]); ?>" class="quick-action-btn">
                                            <i class="bi <?php echo htmlspecialchars($action["icon"]); ?>"></i>
                                            <span><?php echo htmlspecialchars($action["label"]); ?></span>
                                        </a>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Right Column: Account Information + Change Passwords -->
                    <div class="col-12 col-lg-5">
                        <!-- Account Information -->
                        <div class="green-section-box mb-3">
                            <div class="green-box-header">Account Information</div>
                            <div class="green-box-body">
                                <div class="account-info-row">
                                    <span class="account-info-key">
                                        <i class="bi bi-person-fill"></i> Account Type
                                    </span>
                                    <span class="account-type-pill"><?php echo htmlspecialchars($admin["account_type"]); ?></span>
                                </div>

                                <div class="account-info-row">
                                    <span class="account-info-key">
                                        <i class="bi bi-calendar3"></i> Account Created
                                    </span>
                                    <span class="account-created-date"><?php echo htmlspecialchars($admin["account_created"]); ?></span>
                                </div>

                                <div class="account-info-row">
                                    <span class="account-info-key ps-4">Status</span>
                                    <span class="account-status-pill"><?php echo htmlspecialchars($admin["status"]); ?></span>
                                </div>
                            </div>
                        </div>

                        <!-- Change Passwords -->
                        <div class="green-section-box">
                            <div class="green-box-header">Change Passwords</div>
                            <div class="green-box-body">
                                <form id="changePasswordForm" method="post" action="">
                                    <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                    <input type="hidden" name="action" value="update_password">
                                    <div class="password-input-wrap">
                                        <input
                                            type="password"
                                            name="current_password"
                                            class="password-input ps-3"
                                            placeholder="Current Password"
                                            aria-label="Current Password"
                                        >
                                    </div>

                                    <div class="password-input-wrap">
                                        <i class="bi bi-lock-fill password-input-icon"></i>
                                        <input
                                            type="password"
                                            name="new_password"
                                            class="password-input"
                                            placeholder="New Password"
                                            aria-label="New Password"
                                        >
                                    </div>

                                    <div class="password-input-wrap mb-3">
                                        <i class="bi bi-lock-fill password-input-icon"></i>
                                        <input
                                            type="password"
                                            name="confirm_password"
                                            class="password-input"
                                            placeholder="Confirm New Password"
                                            aria-label="Confirm New Password"
                                        >
                                    </div>

                                    <div class="text-end">
                                        <button type="submit" class="btn btn-update-password">Update</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>

        <!-- Bottom Green Footer Strip -->
        <footer class="bottom-status-bar">
            <span>+63 932 381 2945</span>
            <span class="bottom-divider">|</span>
            <span>BRGY. LOBOGON</span>
            <span class="bottom-divider">|</span>
            <span>Waste Collection Management</span>
        </footer>
    </div>
</div>

<!-- Bootstrap 5 JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
<script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
</body>
</html>
