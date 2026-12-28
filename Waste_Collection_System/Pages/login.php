<?php
// login.php — Barangay Lobogon Waste Collection Management System (Log In)
require_once __DIR__ . '/../includes/bootstrap.php';
if (isset($_GET['logout'])) {
    $account = current_account();
    if ($account) {
        $accountRole = (string) ($account['role'] ?? 'resident');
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
    if (($account['role'] ?? '') === 'resident') {
        header('Location: Dashboard.php');
        exit;
    }
}
$pageTitle = 'Log In — Brgy. Lobogon Waste Collection Management System';

$brandBanner = [
    'title'    => 'Brgy. Lobogon Waste Collection Management System',
    'subtitle' => 'A Cleaner Barangay, a healthier community for sustainable tomorrow.',
];

$loginCard = [
    'heading'  => 'Log In',
    'subtitle' => 'Access your Account to Manage your waste collection and community information',
];

$footerContact = [
    'phone'   => '+63 932 381 2945',
    'brgy'    => 'BRGY. LOBOGON',
    'tagline' => 'Waste Collection Management',
];

$loginError = '';
$submittedIdentifier = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $submittedIdentifier = trim($_POST['identifier'] ?? '');
    $password            = $_POST['password'] ?? '';

    $account = false;
    if ($submittedIdentifier !== '' && $password !== '') {
        $statement = $db->prepare(
            "SELECT id, full_name, email, password_hash, role, status
             FROM user_accounts
             WHERE (email = ? OR username = ?) AND role = 'resident'
             LIMIT 1"
        );
        $statement->bind_param('ss', $submittedIdentifier, $submittedIdentifier);
        $statement->execute();
        $account = $statement->get_result()->fetch_assoc();
        $statement->close();
    }

    if ($account && $account['status'] === 'active' && password_verify($password, $account['password_hash'])) {
        session_regenerate_id(true);
        $accountId = (int) $account['id'];
        $_SESSION['account'] = [
            'id' => $accountId,
            'full_name' => $account['full_name'],
            'email' => $account['email'],
            'role' => 'resident',
        ];

        $updateLogin = $db->prepare('UPDATE user_accounts SET last_login_at = NOW() WHERE id = ?');
        $updateLogin->bind_param('i', $accountId);
        $updateLogin->execute();
        $updateLogin->close();

        clear_remember_token($db);
        issue_remember_token($db, $accountId);

        log_activity($db, $accountId, 'resident', 'signed_in', 'account', $accountId, 'Resident signed in');
        header('Location: Dashboard.php');
        exit;
    } else {
        if ($submittedIdentifier !== '' || $password !== '') {
            log_activity($db, null, 'resident', 'sign_in_failed', 'account', null, 'Resident sign-in failed');
        }
        $loginError = 'Email/username or password is incorrect, or this account is inactive.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?php echo htmlspecialchars($pageTitle); ?></title>

  <!-- Bootstrap 5.3 CSS & Bootstrap Icons CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-sky-top: #d3eef8;
      --bg-sky-mid: #e6f5fb;
      --bg-banner-card: #e5f2ee;
      --bg-login-panel: #f4f4f3;
      --bg-input-field: #d9d9d9;
      --bg-btn-sign-in: #0a9c28;
      --bg-btn-sign-in-hover: #088421;
      --bg-checkbox-checked: #0a7a1e;
      --bg-footer-green: #09a628;

      --text-primary: #111111;
      --text-banner-title: #1e2923;
      --text-banner-sub: #747d78;
      --text-login-sub: #222222;
      --text-input: #141414;
      --text-white: #ffffff;

      --border-divider: rgba(255, 255, 255, 0.55);
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      min-height: 100vh !important;
      font-family: Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      color: var(--text-primary);
      background-color: var(--bg-sky-top);
      background-image:
        linear-gradient(
          180deg,
          rgba(208, 237, 248, 0.84) 0%,
          rgba(232, 246, 250, 0.72) 48%,
          rgba(222, 234, 224, 0.65) 100%
        ),
        url("https://picsum.photos/seed/lobogon-login-scene/1440/900");
      background-size: cover;
      background-position: center bottom;
      background-repeat: no-repeat;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
    }

    /* Main Scene Wrapper */
    .login-scene {
      position: relative;
      flex: 1 0 auto;
      width: 100%;
      padding: 28px 40px 0 36px;
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      overflow: hidden;
    }

    /* Top-Left System Title Card */
    .system-banner-card {
      position: relative;
      z-index: 15;
      width: 335px;
      max-width: calc(100% - 56px);
      background-color: rgba(247, 250, 251, 0.94);
      border: 1px solid rgba(255, 255, 255, 0.85);
      border-radius: 12px;
      padding: 16px 20px;
      display: flex;
      align-items: flex-start;
      gap: 14px;
      box-shadow: 0 8px 22px rgba(15, 23, 42, 0.06);
    }

    .banner-logo-box {
      width: 44px;
      height: 44px;
      border-radius: 10px;
      background-color: #ffffff;
      border: 1px solid #e5e7eb;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      overflow: hidden;
      margin-top: 2px;
    }

    .banner-logo-box img {
      width: 34px;
      height: 34px;
      object-fit: cover;
      border-radius: 50%;
    }

    .banner-title {
      font-size: 13px;
      font-weight: 700;
      line-height: 1.35;
      color: #111827;
      margin: 0 0 5px;
    }

    .banner-subtitle {
      font-size: 11px;
      color: #6b7280;
      line-height: 1.4;
      margin: 0;
    }

    /* Right Log In Card */
    .login-card-panel {
      width: 100%;
      max-width: 425px;
      min-height: 0;
      margin-right: 4.5%;
      align-self: center;
      background-color: rgba(247, 249, 250, 0.97);
      border: 1px solid rgba(255, 255, 255, 0.9);
      border-radius: 18px;
      padding: 36px 36px 40px;
      position: relative;
      z-index: 10;
      box-shadow: 0 18px 40px rgba(15, 23, 42, 0.08);
    }

    .login-card-panel > p {
      font-size: 10.5px;
      color: #6b7280;
    }

    .login-card-panel > p a {
      color: #0b6e28;
    }

    .login-card-top {
      display: flex;
      align-items: flex-start;
      gap: 16px;
      margin-bottom: 26px;
    }

    .login-seal-wrap {
      width: 56px;
      height: 56px;
      border-radius: 50%;
      overflow: hidden;
      background-color: #ffffff;
      border: 1px solid #e5e7eb;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      margin-top: 4px;
    }

    .login-seal-wrap img {
      width: 44px;
      height: 44px;
      object-fit: cover;
      border-radius: 50%;
    }

    .login-heading-block {
      flex: 1 1 auto;
      text-align: left;
      padding: 0;
    }

    .portal-pill {
      display: inline-block;
      background-color: #bbf7d0;
      color: #15803d;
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

    .login-subtitle {
      font-size: 11.5px;
      color: #6b7280;
      line-height: 1.4;
      margin: 0;
      max-width: 300px;
    }

    .login-form {
      max-width: 100%;
      margin: 0 auto;
    }

    .input-pill-group {
      position: relative;
      display: block;
      height: auto;
      background: transparent;
      border-radius: 0;
      padding: 0;
      margin-bottom: 14px;
    }

    .input-leading-icon {
      position: absolute;
      left: 14px;
      top: 50%;
      transform: translateY(-50%);
      font-size: 14px;
      line-height: 1;
      color: #111827;
      margin: 0;
      pointer-events: none;
      z-index: 1;
    }

    .login-field-input {
      width: 100%;
      height: 44px;
      border: none;
      border-radius: 8px;
      background: #d9dee2;
      font-size: 12.5px;
      font-weight: 500;
      color: #1f2937;
      padding: 0 40px 0 38px;
    }

    .login-field-input::placeholder {
      color: #4b5563;
      opacity: 1;
    }

    .login-field-input:focus {
      outline: 2px solid #16a34a;
      background: #e2e6ea;
    }

    .input-pill-group:focus-within {
      outline: none;
    }

    .toggle-password-btn {
      position: absolute;
      right: 12px;
      top: 50%;
      transform: translateY(-50%);
      background: transparent;
      border: none;
      padding: 2px 4px;
      color: #4b5563;
      font-size: 14px;
      line-height: 1;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }

    .remember-row {
      display: flex;
      align-items: center;
      gap: 14px;
      margin: 15px 0 0;
      padding: 0;
    }

    .remember-label {
      font-size: 11px;
      font-weight: 600;
      color: #111827;
      cursor: default;
      user-select: none;
      line-height: 1.4;
    }

    .forgot-password-link {
      font-size: 10.5px;
      margin-top: -2px;
      margin-bottom: 12px !important;
    }

    .btn-sign-in {
      width: 100%;
      height: 46px;
      background-color: #09a637;
      color: #ffffff;
      border: none;
      border-radius: 8px;
      font-size: 13.5px;
      font-weight: 700;
      line-height: 1.2;
      cursor: pointer;
      margin-top: 18px;
      transition: background-color 0.15s ease;
    }

    .btn-sign-in:hover {
      background-color: #078c2e;
      color: #ffffff;
    }

    .bottom-bar {
      width: 100%;
      flex-shrink: 0;
      margin-top: auto;
      background-color: #09a637;
      color: #ffffff;
      font-size: 11.5px;
      font-weight: 700;
      letter-spacing: 0.02em;
      padding: 12px 20px;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-wrap: wrap;
      z-index: 25;
    }

    .bottom-bar-item {
      padding: 0 16px;
      line-height: 1.3;
    }

    .bottom-bar-item:not(:last-child) {
      border-right: 1.5px solid rgba(255, 255, 255, 0.55);
    }

    /* Tablet & Smaller Desktop Breakpoints */
    @media (max-width: 1200px) {
      .login-scene {
        padding: 24px 28px;
        align-items: center;
        gap: 24px;
      }

      .login-card-panel {
        margin-right: 0;
      }
    }

    /* Mobile Breakpoint */
    @media (max-width: 767.98px) {
      .login-scene {
        flex-direction: column;
        align-items: center;
        justify-content: flex-start;
        padding: 16px 14px 24px;
        gap: 16px;
      }

      .system-banner-card {
        width: 100%;
        max-width: 100%;
        padding: 10px 12px;
        gap: 12px;
      }

      .banner-logo-box {
        width: 44px;
        height: 44px;
      }

      .banner-logo-box img {
        width: 34px;
        height: 34px;
      }

      .banner-title {
        font-size: 13px;
      }

      .banner-subtitle {
        font-size: 11px;
      }

      .login-card-panel {
        width: 100%;
        padding: 24px 20px 28px;
        border-radius: 18px;
      }

      .login-card-top {
        gap: 12px;
        margin-bottom: 24px;
      }

      .login-seal-wrap {
        width: 48px;
        height: 48px;
      }

      .login-seal-wrap img {
        width: 38px;
        height: 38px;
      }

      .login-heading {
        font-size: 23px;
      }

      .login-subtitle {
        font-size: 11px;
      }

      .input-pill-group {
        margin-bottom: 14px;
      }

      .login-field-input {
        height: 44px;
        font-size: 13px;
      }

      .remember-row {
        margin-top: 12px;
      }

      .remember-label {
        font-size: 11px;
      }

      .btn-sign-in {
        height: 46px;
        font-size: 13.5px;
      }

      .bottom-bar {
        justify-content: flex-start;
        gap: 6px;
      }

      .bottom-bar-item {
        padding: 0 10px 0 0;
        border-right: none !important;
      }
    }
  </style>
<link rel="stylesheet" href="../asset/site-background.css">
</head>
<body>
  <main class="login-scene">
    <!-- Top-Left Barangay System Banner -->
    <section class="system-banner-card" aria-label="System Title">
      <div class="banner-logo-box">
        <img src="../asset/Logo.png" alt="Barangay Lobogon Seal" />
      </div>
      <div>
        <h1 class="banner-title"><?php echo htmlspecialchars($brandBanner['title']); ?></h1>
        <p class="banner-subtitle"><?php echo htmlspecialchars($brandBanner['subtitle']); ?></p>
      </div>
    </section>

    <!-- Right Log In Form Panel -->
    <section class="login-card-panel" aria-labelledby="login-heading">
      <header class="login-card-top">
        <div class="login-seal-wrap">
          <img src="../asset/Logo.png" alt="Barangay Lobogon Official Seal" />
        </div>
        <div class="login-heading-block">
          <span class="portal-pill">RESIDENT PORTAL</span>
          <h2 id="login-heading" class="login-heading"><?php echo htmlspecialchars($loginCard['heading']); ?></h2>
          <p class="login-subtitle"><?php echo htmlspecialchars($loginCard['subtitle']); ?></p>
        </div>
      </header>

      <form class="login-form" method="post" action="login.php" autocomplete="on" novalidate>
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>" />
        <?php if ($loginError !== ''): ?>
          <div class="alert alert-danger py-2 px-3 mb-3" role="alert">
            <?php echo htmlspecialchars($loginError); ?>
          </div>
        <?php endif; ?>

        <div class="input-pill-group">
          <i class="bi bi-person-fill input-leading-icon" aria-hidden="true"></i>
          <input
            type="text"
            id="identifier"
            name="identifier"
            class="login-field-input"
            placeholder="Email Address or User name"
            aria-label="Email Address or User name"
            value="<?php echo htmlspecialchars($submittedIdentifier); ?>"
            autocomplete="username"
            required
          />
        </div>

        <div class="input-pill-group">
          <i class="bi bi-lock-fill input-leading-icon" aria-hidden="true"></i>
          <input
            type="password"
            id="password"
            name="password"
            class="login-field-input"
            placeholder="Password"
            aria-label="Password"
            autocomplete="current-password"
            required
          />
          <button
            type="button"
            class="toggle-password-btn"
            id="togglePasswordBtn"
            aria-label="Toggle password visibility"
            aria-pressed="false"
          >
            <i class="bi bi-eye-slash" id="togglePasswordIcon" aria-hidden="true"></i>
          </button>
        </div>

        <p class="forgot-password-link text-end mt-n3 mb-3">
          <a href="forgot-password.php?role=resident">Forgot password?</a>
        </p>

        <div class="remember-row">
          <span class="remember-label">This device will stay signed in for 30 days.</span>
        </div>

        <button type="submit" class="btn-sign-in">Log in</button>
      </form>
      <p class="text-center mt-3">Don't have an account? <a href="register.php">Sign up</a></p>
    </section>
  </main>

  <!-- Bottom Contact & System Bar -->
  <footer class="bottom-bar" aria-label="System Footer">
    <span class="bottom-bar-item"><?php echo htmlspecialchars($footerContact['phone']); ?></span>
    <span class="bottom-bar-item"><?php echo htmlspecialchars($footerContact['brgy']); ?></span>
    <span class="bottom-bar-item"><?php echo htmlspecialchars($footerContact['tagline']); ?></span>
  </footer>

  <!-- Bootstrap 5.3 JS Bundle CDN -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    (function () {
      const toggleBtn = document.getElementById('togglePasswordBtn');
      const passwordInput = document.getElementById('password');
      const toggleIcon = document.getElementById('togglePasswordIcon');

      if (toggleBtn && passwordInput && toggleIcon) {
        toggleBtn.addEventListener('click', function () {
          const isPassword = passwordInput.getAttribute('type') === 'password';
          passwordInput.setAttribute('type', isPassword ? 'text' : 'password');
          toggleBtn.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
          toggleIcon.className = isPassword ? 'bi bi-eye' : 'bi bi-eye-slash';
        });
      }
    })();
  </script>
</body>
</html>
