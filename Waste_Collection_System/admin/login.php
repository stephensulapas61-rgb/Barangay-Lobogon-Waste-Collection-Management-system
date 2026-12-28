<?php
// Barangay Lobogon Waste Collection Management System - Admin Log In
require_once __DIR__ . '/../includes/bootstrap.php';
if (isset($_GET['logout'])) {
    $account = current_account();
    if ($account) {
        $accountRole = (string) ($account['role'] ?? 'admin');
        log_activity($db, (int) $account['id'], $accountRole, 'signed_out', 'account', (int) $account['id'], ucfirst($accountRole) . ' signed out');
    }
    clear_remember_token($db);
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}
$account = current_account();
if ($account !== null) {
    if (($account['role'] ?? '') === 'admin') {
        header('Location: Admin_Overview.php');
        exit;
    }
}
$pageTitle = "Admin Log In - Brgy. Lobogon Waste Collection Management System";

$defaultEmail = "";
$defaultPassword = "";
$loginError = "";
$adminCount = (int) $db->query("SELECT COUNT(*) AS total FROM user_accounts WHERE role = 'admin'")->fetch_assoc()['total'];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verify_csrf();
    $submittedEmail = trim($_POST["email"] ?? "");
    $submittedPassword = $_POST["password"] ?? "";

    $account = false;
    if ($submittedEmail !== "" && $submittedPassword !== "") {
        $statement = $db->prepare(
            "SELECT id, full_name, email, password_hash, role, status
             FROM user_accounts
             WHERE email = ? AND role = 'admin'
             LIMIT 1"
        );
        $statement->bind_param('s', $submittedEmail);
        $statement->execute();
        $account = $statement->get_result()->fetch_assoc();
        $statement->close();
    }

    if ($account && $account['status'] === 'active' && password_verify($submittedPassword, $account['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['account'] = [
            'id' => (int) $account['id'],
            'full_name' => $account['full_name'],
            'email' => $account['email'],
            'role' => 'admin',
        ];

        $updateLogin = $db->prepare('UPDATE user_accounts SET last_login_at = NOW() WHERE id = ?');
        $accountId = (int) $account['id'];
        $updateLogin->bind_param('i', $accountId);
        $updateLogin->execute();
        $updateLogin->close();

        clear_remember_token($db);
        issue_remember_token($db, $accountId);

        log_activity($db, $accountId, 'admin', 'signed_in', 'account', $accountId, 'Administrator signed in');
        header("Location: Admin_Overview.php");
        exit;
    } else {
        if ($submittedEmail !== '' || $submittedPassword !== '') {
            log_activity($db, null, 'admin', 'sign_in_failed', 'account', null, 'Administrator sign-in failed');
        }
        $loginError = "Email or password is incorrect, or this account is inactive.";
        $defaultEmail = $submittedEmail;
    }
}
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
            --sky-light: #e5f5fa;
            --sky-wave: #bfe6f7;
            --road-gray: #99a8ad;
            --card-surface: #f7f9fa;
            --input-bg: #d9dee2;
            --brand-green: #09a637;
            --brand-green-hover: #078c2e;
            --badge-bg: #bbf7d0;
            --badge-text: #15803d;
            --text-dark: #111827;
            --text-muted: #6b7280;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background-color: var(--sky-light);
            color: var(--text-dark);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            overflow-x: hidden;
        }

        /* Main Illustrated Stage */
        .login-stage {
            position: relative;
            flex: 1;
            width: 100%;
            background-color: var(--sky-light);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            padding: 28px 40px 0;
        }

        /* Top Sky Waves */
        .sky-wave-left {
            position: absolute;
            top: -110px;
            left: 16%;
            width: 48%;
            height: 205px;
            background-color: var(--sky-wave);
            border-bottom-left-radius: 50% 100%;
            border-bottom-right-radius: 50% 100%;
            z-index: 0;
            pointer-events: none;
        }

        .sky-wave-right {
            position: absolute;
            top: -85px;
            right: -6%;
            width: 28%;
            height: 205px;
            background-color: var(--sky-wave);
            border-bottom-left-radius: 50% 100%;
            border-bottom-right-radius: 50% 100%;
            z-index: 0;
            pointer-events: none;
        }

        /* Ground / Road Strip */
        .ground-strip {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
            height: 152px;
            background-color: var(--road-gray);
            z-index: 1;
            pointer-events: none;
        }

        /* Illustrated Buildings & Scenery */
        .building-cream {
            position: absolute;
            left: 13.5%;
            bottom: 152px;
            width: 122px;
            height: 365px;
            background-color: #f4e8ca;
            border-radius: 3px 3px 0 0;
            padding: 22px 15px;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            grid-auto-rows: 20px;
            gap: 16px 11px;
            z-index: 1;
            pointer-events: none;
        }

        .building-cream span {
            background-color: #bce0ef;
            border-radius: 2px;
        }

        .building-blue-mid {
            position: absolute;
            left: 24.8%;
            bottom: 152px;
            width: 124px;
            height: 320px;
            background-color: #cde8f4;
            border-radius: 14px 14px 0 0;
            z-index: 1;
            pointer-events: none;
        }

        .building-peach {
            position: absolute;
            left: 33.8%;
            bottom: 152px;
            width: 126px;
            height: 495px;
            background-color: #f9d5c5;
            padding: 18px 16px;
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            grid-auto-rows: 22px;
            gap: 16px 12px;
            z-index: 1;
            pointer-events: none;
        }

        .building-peach span {
            background-color: #bce0ef;
            border-radius: 2px;
        }

        /* Green Slanted Garbage Truck / Facility */
        .green-truck-body {
            position: absolute;
            left: 32.3%;
            bottom: 145px;
            width: 166px;
            height: 268px;
            background-color: #089c34;
            clip-path: polygon(22% 0%, 100% 0%, 100% 100%, 0% 100%, 0% 42%);
            padding: 20px 16px 18px 26px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            z-index: 2;
            pointer-events: none;
        }

        .green-truck-panel {
            background-color: #0b6e28;
            height: 64px;
            border-radius: 2px;
        }

        /* Left Tree & Waste Bins & Worker */
        .tree-left {
            position: absolute;
            left: 4%;
            bottom: 152px;
            width: 112px;
            height: 235px;
            z-index: 1;
            pointer-events: none;
        }

        .tree-left .trunk {
            position: absolute;
            bottom: 0;
            left: 50px;
            width: 12px;
            height: 92px;
            background-color: #855233;
        }

        .tree-left .canopy-top {
            position: absolute;
            top: 0;
            left: 16px;
            width: 82px;
            height: 82px;
            border-radius: 50%;
            background-color: #38c172;
        }

        .tree-left .canopy-left {
            position: absolute;
            top: 52px;
            left: 0;
            width: 68px;
            height: 68px;
            border-radius: 50%;
            background-color: #16b95b;
        }

        .tree-left .canopy-right {
            position: absolute;
            top: 48px;
            right: 0;
            width: 72px;
            height: 72px;
            border-radius: 50%;
            background-color: #16b95b;
        }

        .waste-bin-unit {
            position: absolute;
            bottom: 132px;
            width: 84px;
            height: 116px;
            z-index: 3;
            pointer-events: none;
        }

        .waste-bin-unit.bin-one {
            left: 3.3%;
        }

        .waste-bin-unit.bin-two {
            left: 20.6%;
        }

        .bin-lid {
            height: 12px;
            background-color: #0b8a36;
            border-radius: 4px;
            margin: 0 -4px;
        }

        .bin-box {
            height: 88px;
            background-color: #089c34;
            border-radius: 0 0 6px 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #9ae6b4;
            font-size: 24px;
        }

        .bin-wheel-left,
        .bin-wheel-right {
            position: absolute;
            bottom: 0;
            width: 22px;
            height: 22px;
            border-radius: 50%;
            background-color: #273036;
        }

        .bin-wheel-left {
            left: 10px;
        }

        .bin-wheel-right {
            right: 10px;
        }

        /* Simplified Sanitation Worker Illustration */
        .worker-figure {
            position: absolute;
            left: 14.3%;
            bottom: 132px;
            width: 68px;
            height: 158px;
            z-index: 3;
            pointer-events: none;
        }

        .worker-cap {
            position: absolute;
            top: 4px;
            left: 18px;
            width: 34px;
            height: 10px;
            background-color: #0b8a36;
            border-radius: 8px 8px 0 0;
        }

        .worker-cap::after {
            content: "";
            position: absolute;
            right: -8px;
            bottom: 0;
            width: 14px;
            height: 4px;
            background-color: #0b8a36;
            border-radius: 2px;
        }

        .worker-head {
            position: absolute;
            top: 12px;
            left: 20px;
            width: 24px;
            height: 26px;
            border-radius: 50%;
            background-color: #f3c19d;
        }

        .worker-torso {
            position: absolute;
            top: 42px;
            left: 17px;
            width: 30px;
            height: 52px;
            background-color: #089c34;
            border-radius: 8px 8px 2px 2px;
            border-left: 4px solid #facc15;
            border-right: 4px solid #facc15;
        }

        .worker-legs {
            position: absolute;
            top: 94px;
            left: 20px;
            width: 24px;
            height: 42px;
            display: flex;
            justify-content: space-between;
        }

        .worker-legs span {
            width: 9px;
            height: 42px;
            background-color: #089c34;
            border-radius: 0 0 4px 4px;
        }

        .worker-bag-left,
        .worker-bag-right {
            position: absolute;
            bottom: 0;
            width: 34px;
            height: 46px;
            border-radius: 50% 50% 45% 45%;
            background-color: #364147;
        }

        .worker-bag-left {
            left: 0;
        }

        .worker-bag-right {
            right: 0;
        }

        /* Right Tree behind Login Card */
        .tree-right {
            position: absolute;
            right: 0;
            bottom: 152px;
            width: 95px;
            height: 265px;
            z-index: 1;
            pointer-events: none;
        }

        .tree-right .trunk {
            position: absolute;
            bottom: 0;
            left: 46px;
            width: 12px;
            height: 112px;
            background-color: #855233;
        }

        .tree-right .canopy-main {
            position: absolute;
            top: 0;
            right: -36px;
            width: 124px;
            height: 124px;
            border-radius: 50%;
            background-color: #38c172;
        }

        .tree-right .canopy-sub {
            position: absolute;
            top: 72px;
            right: -20px;
            width: 96px;
            height: 96px;
            border-radius: 50%;
            background-color: #16b95b;
        }

        /* Top-Left System Brand Card */
        .brand-floating-card {
            position: relative;
            z-index: 10;
            background-color: rgba(247, 250, 251, 0.94);
            border: 1px solid rgba(255, 255, 255, 0.85);
            border-radius: 12px;
            padding: 16px 20px;
            max-width: 335px;
            box-shadow: 0 8px 22px rgba(15, 23, 42, 0.06);
            display: flex;
            align-items: flex-start;
            gap: 14px;
        }

        .seal-badge-box {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 2px;
            overflow: hidden;
        }

        .seal-badge-box img {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            object-fit: cover;
        }

        .brand-card-title {
            font-size: 13px;
            font-weight: 700;
            color: #111827;
            line-height: 1.35;
            margin: 0 0 5px;
        }

        .brand-card-sub {
            font-size: 11px;
            color: #6b7280;
            line-height: 1.4;
            margin: 0;
        }

        /* Center/Right Admin Log In Card */
        .login-card-area {
            position: relative;
            z-index: 10;
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            padding-right: 4.5%;
            padding-bottom: 42px;
        }

        .admin-login-card {
            width: 100%;
            max-width: 425px;
            background-color: var(--card-surface);
            border-radius: 18px;
            padding: 36px 36px 40px;
            box-shadow: 0 18px 40px rgba(15, 23, 42, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.9);
        }

        .login-seal-circle {
            width: 56px;
            height: 56px;
            border-radius: 50%;
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            overflow: hidden;
        }

        .login-seal-circle img {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            object-fit: cover;
        }

        .portal-pill {
            display: inline-block;
            background-color: var(--badge-bg);
            color: var(--badge-text);
            font-size: 9.5px;
            font-weight: 700;
            letter-spacing: 0.04em;
            padding: 3px 9px;
            border-radius: 999px;
            margin-bottom: 4px;
        }

        .login-heading {
            font-size: 25px;
            font-weight: 800;
            color: #111827;
            letter-spacing: -0.02em;
            margin: 0 0 4px;
            line-height: 1.15;
        }

        .login-subtext {
            font-size: 11.5px;
            color: #6b7280;
            line-height: 1.4;
            margin: 0;
        }

        .input-group-custom {
            position: relative;
            margin-bottom: 14px;
        }

        .input-icon-left {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #111827;
            font-size: 14px;
            pointer-events: none;
        }

        .login-input {
            width: 100%;
            height: 44px;
            background-color: var(--input-bg);
            border: none;
            border-radius: 8px;
            padding: 0 40px 0 38px;
            font-size: 12.5px;
            font-weight: 500;
            color: #1f2937;
        }

        .login-input:focus {
            outline: 2px solid #16a34a;
            background-color: #e2e6ea;
        }

        .password-toggle-btn {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            background: transparent;
            border: none;
            color: #4b5563;
            font-size: 14px;
            padding: 2px 4px;
            cursor: pointer;
        }

        .remember-check {
            width: 14px;
            height: 14px;
            accent-color: #0b6e28;
            cursor: pointer;
        }

        .remember-label {
            font-size: 11px;
            font-weight: 600;
            color: #111827;
            cursor: pointer;
            user-select: none;
        }

        .role-label {
            font-size: 10.5px;
            font-weight: 600;
            color: #15803d;
        }

        .admin-signup-note {
            font-size: 10.5px;
            color: #6b7280;
        }

        .forgot-password-link {
            font-size: 10.5px;
        }

        .btn-signin-admin {
            width: 100%;
            height: 46px;
            background-color: var(--brand-green);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-size: 13.5px;
            font-weight: 700;
            margin-top: 18px;
            transition: background-color 0.15s ease;
        }

        .btn-signin-admin:hover {
            background-color: var(--brand-green-hover);
            color: #ffffff;
        }

        /* Bottom Full-Width Green Footer Bar */
        .bottom-status-bar {
            position: relative;
            z-index: 15;
            background-color: var(--brand-green);
            color: #ffffff;
            font-size: 11.5px;
            font-weight: 700;
            padding: 12px 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 28px;
            flex-wrap: wrap;
        }

        .bottom-divider {
            opacity: 0.7;
            font-weight: 400;
        }

        /* Responsive Adjustments */
        @media (max-width: 991.98px) {
            .login-stage {
                padding: 20px 18px 0;
            }
            .login-card-area {
                justify-content: center;
                padding-right: 0;
                padding-top: 24px;
                padding-bottom: 36px;
            }
            .brand-floating-card {
                margin: 0 auto;
                max-width: 425px;
                width: 100%;
            }
        }

        @media (max-width: 575.98px) {
            .admin-login-card {
                padding: 28px 22px 32px;
            }
            .building-peach,
            .green-truck-body,
            .building-blue-mid {
                opacity: 0.45;
            }
        }
    </style>
<link rel="stylesheet" href="../asset/site-background.css">
<link rel="stylesheet" href="../asset/admin-portal-theme.css">
<style>
    .login-stage {
        background: url("../asset/Background.png") center center / cover no-repeat !important;
    }
</style>
</head>
<body>

<main class="login-stage">
    <!-- Sky Wave Decorations -->
    <div class="sky-wave-left"></div>
    <div class="sky-wave-right"></div>

    <!-- Illustrated City / Waste Management Scene -->
    <div class="building-cream">
        <span></span><span></span><span></span>
        <span></span><span></span><span></span>
        <span></span><span></span><span></span>
        <span></span><span></span><span></span>
    </div>
    <div class="building-blue-mid"></div>
    <div class="building-peach">
        <span></span><span></span><span></span>
        <span></span><span></span><span></span>
        <span></span><span></span><span></span>
    </div>

    <div class="green-truck-body">
        <div class="green-truck-panel"></div>
        <div class="green-truck-panel"></div>
        <div class="green-truck-panel"></div>
    </div>

    <div class="tree-left">
        <div class="canopy-top"></div>
        <div class="canopy-left"></div>
        <div class="canopy-right"></div>
        <div class="trunk"></div>
    </div>

    <div class="waste-bin-unit bin-one">
        <div class="bin-lid"></div>
        <div class="bin-box"><i class="bi bi-recycle"></i></div>
        <div class="bin-wheel-left"></div>
        <div class="bin-wheel-right"></div>
    </div>

    <div class="worker-figure">
        <div class="worker-cap"></div>
        <div class="worker-head"></div>
        <div class="worker-torso"></div>
        <div class="worker-legs"><span></span><span></span></div>
        <div class="worker-bag-left"></div>
        <div class="worker-bag-right"></div>
    </div>

    <div class="waste-bin-unit bin-two">
        <div class="bin-lid"></div>
        <div class="bin-box"><i class="bi bi-recycle"></i></div>
        <div class="bin-wheel-left"></div>
        <div class="bin-wheel-right"></div>
    </div>

    <div class="tree-right">
        <div class="canopy-main"></div>
        <div class="canopy-sub"></div>
        <div class="trunk"></div>
    </div>

    <div class="ground-strip"></div>

    <!-- Top-Left System Identification Card -->
    <div class="brand-floating-card">
        <div class="seal-badge-box">
            <img src="../asset/Logo.png" alt="Barangay Lobogon Seal">
        </div>
        <div>
            <h1 class="brand-card-title">Brgy. Lobogon Waste Collection Management System</h1>
            <p class="brand-card-sub">A Cleaner Barangay, a healthier community for sustainable tomorrow.</p>
        </div>
    </div>

    <!-- Right-Aligned Admin Log In Card -->
    <div class="login-card-area">
        <section class="admin-login-card" aria-labelledby="adminLoginHeading">
            <div class="d-flex align-items-start gap-3 mb-4">
                <div class="login-seal-circle mt-1">
                    <img src="../asset/Logo.png" alt="Barangay Lobogon Seal">
                </div>
                <div>
                    <span class="portal-pill">ADMIN PORTAL</span>
                    <h2 id="adminLoginHeading" class="login-heading">Log In</h2>
                    <p class="login-subtext">Access your Administrator Account to manage waste collections, schedules, residents, and reports.</p>
                </div>
            </div>

            <?php if ($loginError !== ""): ?>
                <div class="alert alert-danger py-2 px-3 small mb-3" role="alert">
                    <?php echo htmlspecialchars($loginError); ?>
                </div>
            <?php endif; ?>
            <form method="post" action="" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                <div class="input-group-custom">
                    <i class="bi bi-person-fill input-icon-left"></i>
                    <input
                        type="email"
                        name="email"
                        class="login-input"
                        value="<?php echo htmlspecialchars($defaultEmail); ?>"
                        placeholder="Administrator Email"
                        aria-label="Administrator Email"
                        autocomplete="username"
                        required
                    >
                </div>

                <div class="input-group-custom mb-3">
                    <i class="bi bi-lock input-icon-left"></i>
                    <input
                        type="password"
                        id="adminPasswordInput"
                        name="password"
                        class="login-input"
                        value="<?php echo htmlspecialchars($defaultPassword); ?>"
                        placeholder="Password"
                        aria-label="Password"
                        autocomplete="current-password"
                        required
                    >
                    <button
                        type="button"
                        id="togglePasswordBtn"
                        class="password-toggle-btn"
                        aria-label="Toggle password visibility"
                    >
                        <i class="bi bi-eye-slash"></i>
                    </button>
                </div>

                <p class="forgot-password-link text-end mt-n2 mb-3">
                    <a href="../Pages/forgot-password.php?role=admin">Forgot password?</a>
                </p>

                <div class="d-flex align-items-center justify-content-between gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <span class="remember-label">This device will stay signed in for 30 days.</span>
                    </div>

                    <span class="role-label">Role: Barangay Administrator</span>
                </div>

                <button type="submit" class="btn btn-signin-admin">
                    Log in as admin
                </button>
            </form>
            <?php if ($adminCount === 0): ?>
                <p class="text-center mt-3">First-time setup? <a href="setup.php">Create the initial admin account</a></p>
            <?php else: ?>
                <p class="text-center mt-3 admin-signup-note">Need a new admin account? Ask an existing administrator to create one.</p>
            <?php endif; ?>
        </section>
    </div>
</main>

<!-- Bottom Full-Width Green Footer Strip -->
<footer class="bottom-status-bar">
    <span>+63 932 381 2945</span>
    <span class="bottom-divider">|</span>
    <span>BRGY. LOBOGON</span>
    <span class="bottom-divider">|</span>
    <span>Waste Collection Management</span>
</footer>

<!-- Bootstrap 5 JS Bundle + Password Visibility Toggle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const toggleBtn = document.getElementById('togglePasswordBtn');
    const pwdInput = document.getElementById('adminPasswordInput');
    if (toggleBtn && pwdInput) {
        toggleBtn.addEventListener('click', function () {
            const isPassword = pwdInput.type === 'password';
            pwdInput.type = isPassword ? 'text' : 'password';
            this.innerHTML = isPassword
                ? '<i class="bi bi-eye"></i>'
                : '<i class="bi bi-eye-slash"></i>';
        });
    }
</script>
</body>
</html>
