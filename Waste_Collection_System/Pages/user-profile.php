<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');
$residentProfile = current_resident_profile($db);
log_page_view($db, 'resident', 'profile');

$profileErrors = [];
$profileSaved = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'update_profile') {
    verify_csrf();
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    $purok = trim((string) ($_POST['purok'] ?? ''));
    $householdNumber = trim((string) ($_POST['household_number'] ?? ''));

    if ($fullName === '' || strlen($fullName) > 100) $profileErrors[] = 'Enter your name (up to 100 characters).';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) $profileErrors[] = 'Enter a valid email address up to 100 characters.';
    if (strlen($phone) > 30) $profileErrors[] = 'Phone number must be 30 characters or fewer.';
    if ($address === '' || strlen($address) > 50) $profileErrors[] = 'Enter an address up to 50 characters.';
    if (strlen($purok) > 80 || strlen($householdNumber) > 80) $profileErrors[] = 'Purok and household number must be 80 characters or fewer.';

    if (!$profileErrors) {
        $accountId = (int) current_account()['id'];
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
        $profileNewValues = [
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone,
            'address' => $address,
            'purok' => $purok,
            'household_number' => $householdNumber,
        ];
        $profileChangeDetails = [];
        foreach ($profileFieldLabels as $field => $label) {
            $oldValue = trim($profileOriginalValues[$field]);
            $newValue = trim($profileNewValues[$field]);
            if ($oldValue !== $newValue) {
                $profileChangeDetails[] = $label . ' changed from "' . $oldValue . '" to "' . $newValue . '"';
            }
        }
        try {
            $db->begin_transaction();
            $updateAccount = $db->prepare('UPDATE user_accounts SET full_name = ?, email = ?, phone = ?, address = ? WHERE id = ? AND role = \'resident\'');
            $updateAccount->bind_param('ssssi', $fullName, $email, $phone, $address, $accountId);
            $updateAccount->execute();
            $updateAccount->close();

            $residentId = (int) ($residentProfile['resident_id'] ?? 0);
            if ($residentId > 0) {
                $updateResident = $db->prepare('UPDATE residents SET full_name = ?, email = ?, contact_number = ?, address = ?, purok = ?, household_number = ? WHERE id = ?');
                $updateResident->bind_param('ssssssi', $fullName, $email, $phone, $address, $purok, $householdNumber, $residentId);
                $updateResident->execute();
                $updateResident->close();
            } else {
                $insertResident = $db->prepare("INSERT INTO residents (full_name, address, contact_number, email, purok, household_number, account_status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
                $insertResident->bind_param('ssssss', $fullName, $address, $phone, $email, $purok, $householdNumber);
                $insertResident->execute();
                $residentId = (int) $insertResident->insert_id;
                $insertResident->close();
                $linkResident = $db->prepare('UPDATE user_accounts SET resident_id = ? WHERE id = ? AND role = \'resident\'');
                $linkResident->bind_param('ii', $residentId, $accountId);
                $linkResident->execute();
                $linkResident->close();
            }

            if ($profileChangeDetails) {
                log_activity(
                    $db,
                    $accountId,
                    'resident',
                    'updated',
                    'resident_profile',
                    $residentId,
                    sprintf(
                        'Resident card updated by %s (resident #%d). Changes: %s',
                        $fullName,
                        $residentId,
                        implode('; ', $profileChangeDetails)
                    )
                );
            }
            $db->commit();
            header('Location: user-profile.php?saved=1');
            exit;
        } catch (mysqli_sql_exception $error) {
            $db->rollback();
            $profileErrors[] = $error->getCode() === 1062 ? 'That email address is already in use.' : 'Your profile could not be saved. Please try again.';
        }
    }
    $residentProfile = array_merge($residentProfile, [
        'full_name' => $fullName, 'email' => $email, 'phone' => $phone,
        'address' => $address, 'purok' => $purok, 'household_number' => $householdNumber,
    ]);
}
$profileSaved = isset($_GET['saved']);

$profilePhoto = '../asset/Logo.png';
if (!empty($residentProfile['resident_id'])) {
    $photoResidentId = (int) $residentProfile['resident_id'];
    $photoQuery = $db->prepare("SELECT id FROM resident_documents WHERE resident_id = ? AND mime_type IN ('image/jpeg', 'image/png', 'image/webp') ORDER BY created_at DESC, id DESC LIMIT 1");
    $photoQuery->bind_param('i', $photoResidentId);
    $photoQuery->execute();
    $profilePhotoRow = $photoQuery->get_result()->fetch_assoc();
    $photoQuery->close();
    if ($profilePhotoRow) $profilePhoto = 'resident-document.php?id=' . (int) $profilePhotoRow['id'];
}

// Resident profile page
$portalTitle = "Barangay Lobogon";
$portalSubtitle = "Waste collection management";
$activeRole = "Resident";
$activeNav = "Profile";
$householdBadgeCount = 0;

$resident = [
    "initials" => strtoupper(substr($residentProfile['full_name'] ?? current_account()['full_name'], 0, 1)),
    "display_name" => $residentProfile['full_name'] ?? current_account()['full_name'],
    "role_label" => "Barangay resident",
    "full_name" => $residentProfile['full_name'] ?? current_account()['full_name'],
    "email" => $residentProfile['email'] ?? current_account()['email'],
    "phone" => $residentProfile['phone'] ?? '',
    "household_number" => $residentProfile['household_number'] ?? '',
    "purok" => $residentProfile['purok'] ?? '',
    "address" => $residentProfile['address'] ?? '',
    "account_type" => "Resident",
    "account_created" => !empty($residentProfile['created_at']) ? date('F j, Y', strtotime($residentProfile['created_at'])) : '',
    "status" => ucfirst($residentProfile['status'] ?? 'active'),
];

$navItems = [
    ["label" => "Dashboard", "icon" => "bi-house-door", "href" => "Dashboard.php", "badge" => null],
    ["label" => "Collection Schedule", "icon" => "bi-calendar3", "href" => "user-collection-schedule.php", "badge" => null],
    ["label" => "Residents", "icon" => "bi-people", "href" => "Residents.php", "badge" => null],
    ["label" => "My Household", "icon" => "bi-house-heart", "href" => "My_Household.php", "badge" => $householdBadgeCount],
    ["label" => "Profile", "icon" => "bi-person", "href" => "user-profile.php", "badge" => null],
    ["label" => "Log Out", "icon" => "bi-box-arrow-right", "href" => "login.php?logout=1", "badge" => null],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>My Profile — <?php echo htmlspecialchars($portalTitle); ?></title>

  <!-- Bootstrap 5 CSS CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <!-- Bootstrap Icons CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-sidebar: #ffffff;
      --bg-canvas: #dcebe3;
      --emerald-main: #00ab55;
      --emerald-hover: #009449;
      --emerald-pill-soft: #e4f5ec;
      --emerald-dark-btn: #056638;
      --emerald-dark-btn-hover: #04522d;
      --text-primary: #111827;
      --text-secondary: #6b7280;
      --input-bg: #e5e7eb;
      --border-light: #e5e7eb;
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      color: var(--text-primary);
      background-color: var(--bg-canvas);
      min-height: 100vh;
    }

    /* Outer Layout */
    .portal-shell {
      display: flex;
      min-height: 100vh;
      width: 100%;
    }

    /* Left Sidebar */
    .sidebar {
      width: 235px;
      min-width: 235px;
      background-color: var(--bg-sidebar);
      border-right: 1px solid var(--border-light);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 18px 14px 14px;
      z-index: 1030;
    }

    .brand-box {
      text-align: center;
      margin-bottom: 14px;
    }

    .brand-logo {
      width: 44px;
      height: 44px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #d1fae5;
      margin-bottom: 6px;
    }

    .brand-title {
      font-size: 13.5px;
      font-weight: 700;
      color: var(--text-primary);
      margin: 0;
      line-height: 1.25;
    }

    .brand-subtitle {
      font-size: 10.5px;
      color: var(--text-secondary);
      margin: 2px 0 0;
    }

    /* Role Switcher */
    .role-switcher {
      display: flex;
      gap: 6px;
      margin-bottom: 12px;
    }

    .role-btn {
      flex: 1;
      border: none;
      border-radius: 6px;
      padding: 5px 8px;
      font-size: 11px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      cursor: pointer;
      transition: all 0.15s ease;
    }

    .role-btn.active {
      background-color: var(--emerald-main);
      color: #ffffff;
    }

    .role-btn.inactive {
      background-color: var(--emerald-pill-soft);
      color: var(--emerald-dark-btn);
    }

    /* Search Input */
    .sidebar-search {
      position: relative;
      margin-bottom: 12px;
    }

    .sidebar-search input {
      width: 100%;
      height: 30px;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      padding: 0 10px;
      font-size: 11.5px;
      color: var(--text-primary);
      background-color: #ffffff;
    }

    .sidebar-search input::placeholder {
      color: #9ca3af;
    }

    .sidebar-search input:focus {
      outline: none;
      border-color: var(--emerald-main);
    }

    /* Navigation List */
    .nav-list {
      list-style: none;
      padding: 0;
      margin: 0;
      display: flex;
      flex-direction: column;
      gap: 3px;
    }

    .nav-item-link {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 7px 10px;
      border-radius: 7px;
      text-decoration: none;
      font-size: 12px;
      font-weight: 500;
      color: #374151;
      transition: background-color 0.15s ease, color 0.15s ease;
    }

    .nav-item-link .nav-left {
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .nav-item-link i {
      font-size: 13px;
    }

    .nav-item-link:hover:not(.active) {
      background-color: #f3f4f6;
      color: var(--text-primary);
    }

    .nav-item-link.active {
      background-color: var(--emerald-main);
      color: #ffffff;
      font-weight: 600;
    }

    .nav-badge {
      background-color: #d1fae5;
      color: var(--emerald-dark-btn);
      font-size: 10px;
      font-weight: 700;
      padding: 1px 6px;
      border-radius: 999px;
    }

    /* Bottom User Footer */
    .sidebar-footer {
      border-top: 1px solid #f3f4f6;
      padding-top: 10px;
      margin-top: 14px;
    }

    .user-mini-row {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 6px;
    }

    .user-initials {
      width: 28px;
      height: 28px;
      border-radius: 50%;
      background-color: #dbeafe;
      color: #1d4ed8;
      font-size: 10.5px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .user-mini-name {
      font-size: 11px;
      font-weight: 700;
      color: var(--text-primary);
      line-height: 1.2;
    }

    .user-mini-role {
      font-size: 10px;
      color: var(--text-secondary);
      line-height: 1.2;
    }

    .sidebar-note {
      font-size: 9.5px;
      color: #6b7280;
      line-height: 1.35;
      margin: 0;
    }

    /* Main Content Canvas */
    .main-wrapper {
      flex: 1;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      position: relative;
      background-color: #cde3d8;
      background-image:
        linear-gradient(135deg, rgba(16, 185, 129, 0.14) 25%, transparent 25%),
        linear-gradient(225deg, rgba(5, 150, 105, 0.14) 25%, transparent 25%),
        linear-gradient(45deg, rgba(16, 185, 129, 0.10) 25%, transparent 25%),
        linear-gradient(315deg, rgba(255, 255, 255, 0.25) 25%, #d6eae0 25%);
      background-position: 36px 0, 36px 0, 0 0, 0 0;
      background-size: 72px 72px;
      background-repeat: repeat;
      overflow-x: hidden;
    }

    .content-container {
      padding: 24px 28px 20px;
      flex: 1;
    }

    /* Main Profile White Card */
    .profile-sheet {
      background-color: #ffffff;
      border-radius: 14px;
      padding: 20px 22px;
      box-shadow: 0 10px 28px rgba(15, 23, 42, 0.08);
      max-width: 980px;
      margin: 0 auto;
    }

    .sheet-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 18px;
      flex-wrap: wrap;
    }

    .sheet-title-group {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .sheet-icon-badge {
      width: 28px;
      height: 28px;
      border-radius: 7px;
      background-color: var(--emerald-main);
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 14px;
    }

    .sheet-title {
      font-size: 20px;
      font-weight: 700;
      color: var(--text-primary);
      margin: 0;
      line-height: 1.2;
    }

    .sheet-subtitle {
      font-size: 11.5px;
      color: var(--text-secondary);
      margin: 2px 0 0;
    }

    .btn-edit-docs {
      background-color: var(--emerald-main);
      color: #ffffff;
      border: none;
      border-radius: 7px;
      padding: 7px 14px;
      font-size: 11.5px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      text-decoration: none;
      cursor: pointer;
      transition: background-color 0.15s ease;
    }

    .btn-edit-docs:hover {
      background-color: var(--emerald-hover);
      color: #ffffff;
    }

    /* Green Section Cards */
    .green-panel {
      background-color: var(--emerald-main);
      color: #ffffff;
      border-radius: 10px;
      padding: 14px 16px 16px;
    }

    .green-panel-header {
      font-size: 13.5px;
      font-weight: 700;
      color: #ffffff;
      padding-bottom: 8px;
      margin-bottom: 14px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.28);
    }

    .personal-body-grid {
      display: flex;
      gap: 16px;
      align-items: flex-start;
    }

    .avatar-column {
      flex: 0 0 92px;
      display: flex;
      justify-content: center;
      padding-top: 6px;
    }

    .resident-avatar {
      width: 84px;
      height: 84px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid rgba(255, 255, 255, 0.55);
      background-color: #111827;
    }

    .fields-column {
      flex: 1;
      min-width: 0;
    }

    .sync-helper-text {
      font-size: 10.5px;
      color: rgba(255, 255, 255, 0.92);
      margin-bottom: 10px;
      line-height: 1.35;
    }

    .field-group {
      margin-bottom: 9px;
    }

    .field-label {
      display: flex;
      align-items: center;
      gap: 5px;
      font-size: 10.5px;
      font-weight: 600;
      color: #ffffff;
      margin-bottom: 3px;
    }

    .field-value-box {
      width: 100%;
      background-color: var(--input-bg);
      color: #1f2937;
      border: none;
      border-radius: 5px;
      padding: 6px 10px;
      font-size: 11px;
      font-weight: 500;
    }

    .field-value-box:focus {
      outline: 2px solid var(--emerald-dark-btn);
      outline-offset: 1px;
      background-color: #ffffff;
    }

    /* Quick Actions */
    .quick-actions-wrap {
      margin-top: 14px;
      padding-top: 10px;
      border-top: 1px solid rgba(255, 255, 255, 0.28);
    }

    .quick-actions-title {
      font-size: 11px;
      font-weight: 700;
      color: #ffffff;
      margin-bottom: 9px;
    }

    .quick-action-btn {
      background-color: #ffffff;
      color: var(--text-primary);
      border: none;
      border-radius: 6px;
      padding: 6px 12px;
      font-size: 11px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      text-decoration: none;
      transition: background-color 0.15s ease, transform 0.1s ease;
    }

    .quick-action-btn:hover {
      background-color: #f3f4f6;
      color: var(--text-primary);
    }

    .quick-actions-row {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 8px;
    }

    .quick-actions-row:last-child {
      margin-bottom: 0;
    }

    /* Account Information Rows */
    .account-meta-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      padding: 7px 0;
      font-size: 11px;
    }

    .account-meta-label {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      color: #ffffff;
      font-weight: 500;
    }

    .account-meta-val {
      font-weight: 700;
      color: #ffffff;
      text-align: right;
    }

    .dark-status-pill {
      background-color: var(--emerald-dark-btn);
      color: #ffffff;
      font-size: 10px;
      font-weight: 600;
      padding: 3px 9px;
      border-radius: 999px;
      display: inline-block;
    }

    /* Admin Access Card */
    .admin-access-desc {
      font-size: 10.5px;
      color: rgba(255, 255, 255, 0.95);
      line-height: 1.4;
      margin-bottom: 12px;
    }

    .btn-open-admin {
      width: 100%;
      background-color: var(--emerald-dark-btn);
      color: #ffffff;
      border: none;
      border-radius: 6px;
      padding: 7px 12px;
      font-size: 11px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      text-decoration: none;
      transition: background-color 0.15s ease;
    }

    .btn-open-admin:hover {
      background-color: var(--emerald-dark-btn-hover);
      color: #ffffff;
    }

    /* Bottom Portal Bar */
    .portal-bottom-bar {
      background-color: var(--emerald-main);
      color: #ffffff;
      font-size: 10.5px;
      font-weight: 500;
      padding: 5px 14px;
      display: flex;
      align-items: center;
      gap: 6px;
    }

    /* Responsive Breakpoints */
    @media (max-width: 991.98px) {
      .portal-shell {
        flex-direction: column;
      }

      .sidebar {
        width: 100%;
        min-width: 100%;
        border-right: none;
        border-bottom: 1px solid var(--border-light);
      }

      .content-container {
        padding: 18px 14px;
      }
    }

    @media (max-width: 575.98px) {
      .personal-body-grid {
        flex-direction: column;
        align-items: center;
      }

      .avatar-column {
        flex: none;
        padding-top: 0;
      }

      .fields-column {
        width: 100%;
      }

      .profile-sheet {
        padding: 16px 14px;
      }
    }
  </style>
<link rel="stylesheet" href="../asset/site-background.css">
<link rel="stylesheet" href="../asset/resident-portal-theme.css">
</head>
<body>
  <div class="portal-shell">
    <!-- Left Sidebar -->
    <aside class="sidebar" aria-label="Primary Sidebar Navigation">
      <div>
        <div class="brand-box">
          <img
            src="../asset/Logo.png"
            alt="<?php echo htmlspecialchars($portalTitle); ?> Emblem"
            class="brand-logo"
          />
          <h1 class="brand-title"><?php echo htmlspecialchars($portalTitle); ?></h1>
          <p class="brand-subtitle"><?php echo htmlspecialchars($portalSubtitle); ?></p>
        </div>

        <ul class="nav-list" id="sidebarNavList">
          <?php foreach ($navItems as $item): ?>
            <?php $isActive = ($item['label'] === $activeNav); ?>
            <li>
              <a
                href="<?php echo htmlspecialchars($item['href']); ?>"
                class="nav-item-link <?php echo $isActive ? 'active' : ''; ?>"
              >
                <span class="nav-left">
                  <i class="bi <?php echo htmlspecialchars($item['icon']); ?>"></i>
                  <span><?php echo htmlspecialchars($item['label']); ?></span>
                </span>
                <?php if (!empty($item['badge'])): ?>
                  <span class="nav-badge"><?php echo (int)$item['badge']; ?></span>
                <?php endif; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>

      <div class="sidebar-footer">
        <div class="user-mini-row">
          <span class="user-initials"><?php echo htmlspecialchars($resident['initials']); ?></span>
          <div>
            <div class="user-mini-name"><?php echo htmlspecialchars($resident['display_name']); ?></div>
            <div class="user-mini-role"><?php echo htmlspecialchars($resident['role_label']); ?></div>
          </div>
        </div>
        <p class="sidebar-note">
          Monitor collections, schedules, and household docs from one place.
        </p>
      </div>
    </aside>

    <!-- Main Content Area -->
    <div class="main-wrapper">
      <main class="content-container">
        <section class="profile-sheet" aria-label="My Profile">
          <!-- Top Header -->
          <div class="sheet-header">
            <div class="sheet-title-group">
              <span class="sheet-icon-badge">
                <i class="bi bi-person-vcard-fill"></i>
              </span>
              <div>
                <h2 class="sheet-title">My Profile</h2>
                <p class="sheet-subtitle">Update your resident information and account status.</p>
              </div>
            </div>

            <button type="submit" form="profileUpdateForm" class="btn-edit-docs">
              <i class="bi bi-check2-circle"></i> Save Profile
            </button>
          </div>

          <?php if ($profileSaved): ?><div class="alert alert-success py-2" role="status">Your profile has been updated.</div><?php endif; ?>
          <?php if (isset($_GET['uploaded'])): ?><div class="alert alert-success py-2" role="status">Your photo was saved to your profile documentation.</div><?php endif; ?>
          <?php foreach ($profileErrors as $profileError): ?><div class="alert alert-danger py-2" role="alert"><?php echo htmlspecialchars($profileError); ?></div><?php endforeach; ?>

          <!-- Two-Column Grid -->
          <div class="row g-3 align-items-start">
            <!-- Left Column: Personal Information -->
            <div class="col-lg-8">
              <div class="green-panel" id="profile-info">
                <div class="green-panel-header">Personal Information</div>

                <div class="personal-body-grid">
                  <div class="avatar-column">
                    <img
                      src="<?php echo h($profilePhoto); ?>"
                      alt="<?php echo htmlspecialchars($resident['full_name']); ?> avatar"
                      class="resident-avatar"
                    />
                  </div>

                  <div class="fields-column">
                    <p class="sync-helper-text">
                      Update the information connected to your resident account.
                    </p>

                    <form id="profileUpdateForm" method="post" action="user-profile.php">
                      <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                      <input type="hidden" name="action" value="update_profile">

                    <div class="field-group">
                      <label class="field-label" for="profileFullName">Full name</label>
                      <input
                        type="text"
                        id="profileFullName"
                        name="full_name"
                        class="field-value-box"
                        value="<?php echo htmlspecialchars($resident['full_name']); ?>"
                        maxlength="100"
                        required
                      />
                    </div>

                    <div class="field-group">
                      <label class="field-label" for="profileEmail">
                        <i class="bi bi-envelope-fill"></i> Email Address
                      </label>
                      <input
                        type="email"
                        id="profileEmail"
                        name="email"
                        class="field-value-box"
                        value="<?php echo htmlspecialchars($resident['email']); ?>"
                        maxlength="100"
                        required
                      />
                    </div>

                    <div class="field-group">
                      <label class="field-label" for="profilePhone">
                        <i class="bi bi-telephone-fill"></i> Phone Number
                      </label>
                      <input
                        type="text"
                        id="profilePhone"
                        name="phone"
                        class="field-value-box"
                        value="<?php echo htmlspecialchars($resident['phone']); ?>"
                        maxlength="30"
                      />
                    </div>

                    <div class="field-group">
                      <label class="field-label" for="profileHousehold">
                        <i class="bi bi-house-fill"></i> Household Number
                      </label>
                      <input
                        type="text"
                        id="profileHousehold"
                        name="household_number"
                        class="field-value-box"
                        value="<?php echo htmlspecialchars($resident['household_number']); ?>"
                        maxlength="80"
                      />
                    </div>

                    <div class="field-group">
                      <label class="field-label" for="profilePurok">Purok / Zone</label>
                      <input type="text" id="profilePurok" name="purok" class="field-value-box" value="<?php echo htmlspecialchars($resident['purok']); ?>" maxlength="80" />
                    </div>

                    <div class="field-group mb-0">
                      <label class="field-label" for="profileAddress">
                        <i class="bi bi-geo-alt-fill"></i> Address
                      </label>
                      <input
                        type="text"
                        id="profileAddress"
                        name="address"
                        class="field-value-box"
                        value="<?php echo htmlspecialchars($resident['address']); ?>"
                        maxlength="50"
                        required
                      />
                    </div>
                    </form>
                  </div>
                </div>

                <!-- Quick Actions -->
                <div class="quick-actions-wrap">
                  <div class="quick-actions-title">Quick Actions</div>
                  <div class="quick-actions-row">
                    <a href="user-collection-schedule.php" class="quick-action-btn">
                      <i class="bi bi-calendar3"></i> View Collection Schedule
                    </a>
                  </div>
                  <div class="quick-actions-row">
                    <a href="My_Household.php" class="quick-action-btn">
                      <i class="bi bi-folder2-open"></i> My Household Docs
                    </a>
                  </div>
                  <form class="quick-actions-row" method="post" action="My_Household.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                    <input type="hidden" name="action" value="upload_document">
                    <input type="hidden" name="return_to" value="user-profile.php">
                    <label class="quick-action-btn" for="profileDocumentationPhoto"><i class="bi bi-image"></i> Choose own profile photo</label>
                    <input class="form-control form-control-sm" type="file" id="profileDocumentationPhoto" name="document_photo" accept="image/jpeg,image/png,image/webp" required>
                    <button type="submit" class="quick-action-btn"><i class="bi bi-upload"></i> Upload to my profile</button>
                    <small class="w-100 text-white-50">JPG, PNG, or WEBP up to 5 MB. Only you can view your documentation photos.</small>
                  </form>
                </div>
              </div>
            </div>

            <!-- Right Column: Account Info & Admin Access -->
            <div class="col-lg-4 d-flex flex-column gap-3">
              <!-- Account Information -->
              <div class="green-panel">
                <div class="green-panel-header">Account Information</div>

                <div class="account-meta-row">
                  <span class="account-meta-label">
                    <i class="bi bi-person-badge-fill"></i> Account Type
                  </span>
                  <span class="dark-status-pill"><?php echo htmlspecialchars($resident['account_type']); ?></span>
                </div>

                <div class="account-meta-row">
                  <span class="account-meta-label">
                    <i class="bi bi-calendar-check-fill"></i> Account Created
                  </span>
                  <span class="account-meta-val"><?php echo htmlspecialchars($resident['account_created']); ?></span>
                </div>

                <div class="account-meta-row pb-0">
                  <span class="account-meta-label">
                    <i class="bi bi-check-circle-fill"></i> Status
                  </span>
                  <span class="dark-status-pill"><?php echo htmlspecialchars($resident['status']); ?></span>
                </div>
              </div>

            </div>
          </div>
        </section>
      </main>

      <!-- Bottom Status Strip -->
      <footer class="portal-bottom-bar">
        <span>|</span>
        <span>Resident Front-End Portal</span>
      </footer>
    </div>
  </div>

  <!-- Bootstrap 5 JS Bundle CDN -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
