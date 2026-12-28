<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');
log_page_view($db, 'resident', 'dashboard');

// Barangay Lobogon - Resident Front-End Portal (Dashboard)
$portalTitle = "Barangay Lobogon";
$portalSubtitle = "Waste collection management";
$activeRole = "Resident";
$activeNav = "Dashboard";

$account = current_account();
$residentProfile = current_resident_profile($db);
$residentName = (string) ($residentProfile['full_name'] ?? $account['full_name'] ?? 'Resident');
$resident = [
    'initials' => strtoupper(substr($residentName, 0, 1)),
    'display_name' => $residentName,
    'role_label' => 'Barangay resident',
    'full_name' => $residentName,
    'avatar' => '../asset/Logo.png',
    'purok' => (string) ($residentProfile['purok'] ?? ''),
    'household_badge' => 0,
    'residents_badge' => 0,
];

$nextRow = $db->query(
    "SELECT collection_date, start_time, end_time, zone, waste_type, status
     FROM collection_schedule
     WHERE LOWER(status) = 'upcoming'
     ORDER BY collection_date, start_time, id
     LIMIT 1"
)->fetch_assoc();
$formatTime = static function (?string $time, string $fallback): string {
    return $time ? date('g:ia', strtotime($time)) : $fallback;
};
$nextCollection = $nextRow ? [
    'date' => date('F j, Y', strtotime($nextRow['collection_date'])),
    'time' => $formatTime($nextRow['start_time'], '7:00am') . ' - ' . $formatTime($nextRow['end_time'], '12:00pm'),
    'purok' => $nextRow['zone'],
    'waste_type' => $nextRow['waste_type'] === 'Recycle' ? 'Recyclable' : $nextRow['waste_type'],
    'status' => ucfirst(strtolower($nextRow['status'])),
] : [
    'date' => 'No upcoming collection',
    'time' => 'Check back for the next schedule',
    'purok' => '—',
    'waste_type' => '—',
    'status' => 'No schedule',
];
$statusColors = ['upcoming' => 'upcoming', 'completed' => 'completed', 'cancelled' => 'cancelled'];
$nextCollection['status_class'] = $statusColors[strtolower($nextCollection['status'])] ?? 'upcoming';

$lastRow = $db->query(
    'SELECT collection_date, zone, waste_type, status
     FROM collection_schedule
     ORDER BY collection_date DESC, start_time DESC, id DESC
     LIMIT 1'
)->fetch_assoc();
$lastSchedule = $lastRow ? [
    'date' => date('F j, Y', strtotime($lastRow['collection_date'])),
    'detail' => ($lastRow['waste_type'] === 'Recycle' ? 'Recyclable' : $lastRow['waste_type']) . ' · ' . $lastRow['zone'],
    'status' => ucfirst(strtolower($lastRow['status'])),
    'status_class' => $statusColors[strtolower($lastRow['status'])] ?? 'upcoming',
] : ['date' => 'No schedules yet', 'detail' => 'No collection schedule has been created.', 'status' => '', 'status_class' => 'upcoming'];

$wasteTotals = ['residual' => 0.0, 'recyclable' => 0.0, 'biodegradable' => 0.0];
$wasteTypeResult = $db->query(
    "SELECT LOWER(waste_type) AS type_key, COALESCE(SUM(weight_kg), 0) AS total_weight
     FROM waste_records
     WHERE status = 'collected'
     GROUP BY LOWER(waste_type)"
);
while ($typeRow = $wasteTypeResult->fetch_assoc()) {
    $typeKey = preg_replace('/[^a-z]/', '', $typeRow['type_key']);
    if ($typeKey === 'residual') $wasteTotals['residual'] += (float) $typeRow['total_weight'];
    if ($typeKey === 'recycle' || $typeKey === 'recyclable') $wasteTotals['recyclable'] += (float) $typeRow['total_weight'];
    if ($typeKey === 'biodegradable') $wasteTotals['biodegradable'] += (float) $typeRow['total_weight'];
}
$totalRow = $db->query("SELECT COALESCE(SUM(weight_kg), 0) AS total_weight, COUNT(*) AS record_count FROM waste_records WHERE status = 'collected'")->fetch_assoc();
$completedSchedules = (int) $db->query("SELECT COUNT(*) AS total FROM collection_schedule WHERE LOWER(status) = 'completed'")->fetch_assoc()['total'];
$totalWaste = [
    'weight' => number_format((float) $totalRow['total_weight'], 2) . ' kg',
    'subtext' => number_format($completedSchedules) . ' completed schedule(s) · ' . number_format((int) $totalRow['record_count']) . ' collected waste record(s)',
];
$wasteSummary = [
    ['type' => 'Residual', 'weight' => number_format($wasteTotals['residual'], 2) . ' kg', 'color' => '#ef4444'],
    ['type' => 'Recyclable', 'weight' => number_format($wasteTotals['recyclable'], 2) . ' kg', 'color' => '#f97316'],
    ['type' => 'Biodegradable', 'weight' => number_format($wasteTotals['biodegradable'], 2) . ' kg', 'color' => '#10b981'],
];

$recentWaste = [];
$recentResult = $db->query(
    "SELECT collection_date, waste_type, purok, weight_kg
     FROM waste_records
     WHERE status = 'collected'
     ORDER BY collection_date DESC, id DESC
     LIMIT 5"
);
while ($wasteRow = $recentResult->fetch_assoc()) {
    $recentWaste[] = [
        'date' => date('F j, Y', strtotime($wasteRow['collection_date'])),
        'waste_type' => $wasteRow['waste_type'] === 'Recycle' ? 'Recyclable' : $wasteRow['waste_type'],
        'purok' => $wasteRow['purok'],
        'weight' => number_format((float) $wasteRow['weight_kg'], 2) . ' kg',
    ];
}

$navItems = [
    ["label" => "Dashboard", "icon" => "bi-house-door-fill", "href" => "Dashboard.php", "badge" => null, "badge_type" => null],
    ["label" => "Collection Schedule", "icon" => "bi-calendar3", "href" => "user-collection-schedule.php", "badge" => null, "badge_type" => null],
    ["label" => "Residents", "icon" => "bi-people", "href" => "Residents.php", "badge" => null, "badge_type" => null],
    ["label" => "My Household", "icon" => "bi-house-heart", "href" => "My_Household.php", "badge" => $resident['household_badge'], "badge_type" => "mint"],
    ["label" => "Profile", "icon" => "bi-person", "href" => "user-profile.php", "badge" => null, "badge_type" => null],
    ["label" => "Log Out", "icon" => "bi-box-arrow-right", "href" => "login.php?logout=1", "badge" => null, "badge_type" => null],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Resident Dashboard — <?php echo htmlspecialchars($portalTitle); ?></title>

  <!-- Bootstrap 5 CSS CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <!-- Bootstrap Icons CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-sidebar: #ffffff;
      --bg-canvas: #9ec0b5;
      --emerald-bright: #00d26a;
      --emerald-bright-hover: #00bd5f;
      --emerald-dark: #007a3d;
      --emerald-dark-hover: #006633;
      --emerald-bar: #00a854;
      --mint-soft: #d1fae5;
      --mint-border: #a7f3d0;
      --text-primary: #111827;
      --text-secondary: #6b7280;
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

    .portal-shell {
      display: flex;
      min-height: 100vh;
      width: 100%;
    }

    /* Left Sidebar */
    .sidebar {
      width: 245px;
      min-width: 245px;
      background-color: var(--bg-sidebar);
      border-right: 1px solid var(--border-light);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      padding: 20px 14px 14px;
      z-index: 1030;
    }

    .brand-box {
      text-align: center;
      margin-bottom: 14px;
    }

    .brand-logo-wrap {
      width: 52px;
      height: 52px;
      border-radius: 50%;
      margin: 0 auto 8px;
      padding: 2px;
      background: linear-gradient(135deg, #d1fae5, #e5e7eb);
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .brand-logo {
      width: 100%;
      height: 100%;
      border-radius: 50%;
      object-fit: cover;
    }

    .brand-title {
      font-size: 14px;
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
      gap: 4px;
      background-color: #f3f4f6;
      border: 1px solid #e5e7eb;
      border-radius: 9px;
      padding: 3px;
      margin-bottom: 12px;
    }

    .role-btn {
      flex: 1;
      border: none;
      border-radius: 7px;
      padding: 6px 8px;
      font-size: 11.5px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      cursor: pointer;
      transition: all 0.15s ease;
      text-decoration: none;
    }

    .role-btn.active {
      background-color: var(--emerald-dark);
      color: #ffffff;
    }

    .role-btn.inactive {
      background-color: transparent;
      color: #374151;
    }

    /* Sidebar Search */
    .sidebar-search {
      margin-bottom: 14px;
    }

    .sidebar-search input {
      width: 100%;
      height: 33px;
      border: 1px solid #e5e7eb;
      border-radius: 8px;
      padding: 0 11px;
      font-size: 12px;
      color: var(--text-primary);
      background-color: #ffffff;
    }

    .sidebar-search input::placeholder {
      color: #9ca3af;
    }

    .sidebar-search input:focus {
      outline: none;
      border-color: var(--emerald-bright);
    }

    /* Navigation List */
    .nav-list {
      list-style: none;
      padding: 0;
      margin: 0;
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .nav-item-link {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 9px 12px;
      border-radius: 9px;
      text-decoration: none;
      font-size: 12.5px;
      font-weight: 500;
      color: #1f2937;
      transition: background-color 0.15s ease, color 0.15s ease;
    }

    .nav-item-link .nav-left {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .nav-item-link i {
      font-size: 14px;
      color: #6b7280;
    }

    .nav-item-link:hover:not(.active) {
      background-color: #f3f4f6;
    }

    .nav-item-link.active {
      background-color: var(--emerald-bright);
      color: #ffffff;
      font-weight: 600;
    }

    .nav-item-link.active i {
      color: #ffffff;
    }

    .nav-item-link.emerald-text {
      color: #059669;
      font-weight: 500;
    }

    .nav-item-link.emerald-text i {
      color: #059669;
    }

    .nav-badge {
      font-size: 10.5px;
      font-weight: 700;
      min-width: 20px;
      height: 20px;
      padding: 0 6px;
      border-radius: 999px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }

    .nav-badge.mint {
      background-color: #d1fae5;
      color: #065f46;
    }

    /* Sidebar Footer Card */
    .sidebar-footer-card {
      border: 1px solid #e5e7eb;
      border-radius: 12px;
      padding: 11px 12px;
      background-color: #ffffff;
      margin-top: 16px;
    }

    .user-row {
      display: flex;
      align-items: center;
      gap: 9px;
      margin-bottom: 7px;
    }

    .user-initials {
      width: 30px;
      height: 30px;
      border-radius: 50%;
      background-color: #dbeafe;
      color: #1d4ed8;
      font-size: 11px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .user-name {
      font-size: 11.5px;
      font-weight: 700;
      color: var(--text-primary);
      line-height: 1.2;
    }

    .user-role {
      font-size: 10px;
      color: var(--text-secondary);
      line-height: 1.2;
    }

    .user-note {
      font-size: 9.8px;
      color: #6b7280;
      line-height: 1.38;
      margin: 0;
    }

    /* Main Content Backdrop */
    .main-wrapper {
      flex: 1;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      background:
        radial-gradient(circle at 20% 25%, rgba(255, 255, 255, 0.22) 0%, transparent 45%),
        radial-gradient(circle at 80% 75%, rgba(16, 185, 129, 0.14) 0%, transparent 50%),
        linear-gradient(180deg, #9fc2b7 0%, #99bbb0 62%, #b7cfc7 100%);
      overflow-x: hidden;
    }

    .content-container {
      padding: 36px 40px 28px;
      flex: 1;
      display: flex;
      align-items: flex-start;
      justify-content: center;
    }

    /* Main White Sheet */
    .dashboard-sheet {
      width: 100%;
      max-width: 1080px;
      background-color: #ffffff;
      border-radius: 16px;
      padding: 24px 26px 26px;
      box-shadow: 0 12px 32px rgba(15, 23, 42, 0.09);
    }

    /* Header Profile Greeting */
    .dashboard-header {
      display: flex;
      align-items: center;
      gap: 14px;
      margin-bottom: 22px;
    }

    .header-avatar {
      width: 52px;
      height: 52px;
      border-radius: 50%;
      object-fit: cover;
      border: 2px solid #059669;
      background-color: #111827;
      flex-shrink: 0;
    }

    .welcome-title-group {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }

    .welcome-title {
      font-size: 24px;
      font-weight: 800;
      color: #059669;
      margin: 0;
      line-height: 1.2;
    }

    .portal-badge {
      background-color: #d1fae5;
      color: #047857;
      font-size: 11px;
      font-weight: 700;
      padding: 3px 10px;
      border-radius: 999px;
      display: inline-block;
    }

    .header-sub {
      font-size: 12px;
      color: #4b5563;
      margin: 3px 0 0;
    }

    .checkmark-icon {
      color: #10b981;
      margin-right: 4px;
      font-size: 13px;
    }

    /* Top Cards Grid */
    .metric-card {
      border-radius: 12px;
      padding: 14px 16px;
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      height: 100%;
    }

    .metric-card-next {
      background-color: #bbf7d0;
      border: 1px solid #86efac;
    }

    .metric-card-last {
      background-color: #bfdbfe;
      border: 1px solid #93c5fd;
    }

    .metric-card-waste {
      background-color: #fed7aa;
      border: 1px solid #fdba74;
    }

    .metric-card-label {
      font-size: 11.5px;
      font-weight: 700;
      display: flex;
      align-items: center;
      gap: 6px;
      margin-bottom: 8px;
    }

    .metric-card-next .metric-card-label { color: #065f46; }
    .metric-card-last .metric-card-label { color: #1e40af; }
    .metric-card-waste .metric-card-label { color: #9a3412; }

    .metric-card-dot {
      width: 12px;
      height: 12px;
      border-radius: 50%;
      background-color: #10b981;
      display: inline-block;
    }

    .metric-card-main {
      font-size: 18px;
      font-weight: 800;
      color: #111827;
      margin-bottom: 2px;
      line-height: 1.2;
    }

    .metric-card-sub {
      font-size: 10.5px;
      color: #4b5563;
      margin: 0;
    }

    /* Section Inner Box */
    .card-panel {
      border: 1px solid #e5e7eb;
      border-radius: 12px;
      background-color: #ffffff;
      height: 100%;
      display: flex;
      flex-direction: column;
    }

    .panel-heading {
      border-bottom: 1px solid #e5e7eb;
      padding: 12px 16px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      background-color: #f9fafb;
      border-top-left-radius: 11px;
      border-top-right-radius: 11px;
    }

    .panel-title {
      font-size: 13.5px;
      font-weight: 700;
      color: #111827;
      margin: 0;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .panel-title i {
      color: #4b5563;
      font-size: 14px;
    }

    .panel-link-btn {
      font-size: 11.5px;
      font-weight: 600;
      color: #059669;
      text-decoration: none;
      border: 1px solid #d1d5db;
      border-radius: 6px;
      padding: 4px 11px;
      background-color: #ffffff;
      transition: background-color 0.15s ease;
    }

    .panel-link-btn:hover {
      background-color: #f3f4f6;
      color: #047857;
    }

    .panel-body {
      padding: 16px;
      flex: 1;
    }

    /* Collection List Detail */
    .detail-row {
      display: flex;
      justify-content: space-between;
      gap: 16px;
      padding: 10px 0;
      border-bottom: 1px solid #f3f4f6;
      font-size: 12px;
    }

    .detail-row:last-child {
      border-bottom: none;
      padding-bottom: 0;
    }

    .detail-row:first-child {
      padding-top: 0;
    }

    .detail-label-col {
      display: flex;
      align-items: center;
      gap: 8px;
      color: #4b5563;
      font-weight: 500;
    }

    .detail-label-col i {
      font-size: 13.5px;
    }

    .detail-val-col {
      font-weight: 700;
      color: #111827;
      text-align: right;
    }

    .status-pill-upcoming {
      background-color: #e5e7eb;
      color: #4b5563;
      font-size: 10.5px;
      font-weight: 700;
      padding: 2px 9px;
      border-radius: 999px;
      display: inline-block;
    }
    .status-pill-completed { background:#dcfce7; color:#166534; }
    .status-pill-cancelled { background:#ffedd5; color:#c2410c; }
    .status-pill-completed,.status-pill-cancelled { font-size:10.5px; font-weight:700; padding:2px 9px; border-radius:999px; display:inline-block; }

    /* Waste Summary List */
    .summary-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 10px 0;
      border-bottom: 1px solid #f3f4f6;
      font-size: 12px;
    }

    .summary-row:last-child {
      border-bottom: none;
      padding-bottom: 0;
    }

    .summary-row:first-child {
      padding-top: 0;
    }

    .summary-type {
      display: flex;
      align-items: center;
      gap: 8px;
      font-weight: 600;
      color: #111827;
    }

    .summary-dot {
      width: 10px;
      height: 10px;
      border-radius: 50%;
      display: inline-block;
    }

    .summary-weight {
      font-weight: 700;
      color: #111827;
    }

    .summary-footer-labels {
      border-top: 1px solid #e5e7eb;
      padding-top: 12px;
      margin-top: 12px;
      display: flex;
      gap: 14px;
      font-size: 10.5px;
      color: #6b7280;
    }

    /* Recent Waste Table */
    .waste-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 0;
    }

    .waste-table th {
      font-size: 11.5px;
      font-weight: 700;
      color: #4b5563;
      background-color: #f9fafb;
      padding: 10px 12px;
      border-bottom: 1px solid #e5e7eb;
      text-align: left;
    }

    .waste-table td {
      font-size: 11.5px;
      padding: 12px;
      border-bottom: 1px solid #f3f4f6;
      color: #111827;
      vertical-align: middle;
    }

    .waste-table tr:last-child td {
      border-bottom: none;
    }

    .waste-table .col-weight {
      font-weight: 700;
      color: #059669;
      text-align: right;
    }

    .waste-table th.th-weight {
      text-align: right;
    }

    /* Collection Reminder Bar */
    .reminder-bar {
      background-color: #bbf7d0;
      border: 1px solid #86efac;
      border-radius: 10px;
      padding: 12px 16px;
      display: flex;
      align-items: center;
      gap: 12px;
      margin-top: 16px;
    }

    .reminder-bell-badge {
      width: 32px;
      height: 32px;
      border-radius: 50%;
      background-color: #10b981;
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 15px;
      flex-shrink: 0;
    }

    .reminder-text-group {
      line-height: 1.35;
    }

    .reminder-title {
      font-size: 11.5px;
      font-weight: 700;
      color: #065f46;
      margin: 0;
    }

    .reminder-sub {
      font-size: 10.5px;
      color: #047857;
      margin: 0;
    }

    /* Bottom Admin Status Bar */
    .portal-bottom-bar {
      background-color: var(--emerald-bar);
      color: #ffffff;
      font-size: 11px;
      font-weight: 600;
      padding: 6px 16px;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    /* Responsive Adjustments */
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
        padding: 20px 14px;
      }
    }

    @media (max-width: 575.98px) {
      .dashboard-sheet {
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
    <aside class="sidebar" aria-label="Resident Sidebar Navigation">
      <div>
        <div class="brand-box">
          <div class="brand-logo-wrap">
            <img
              src="../asset/Logo.png"
              alt="<?php echo htmlspecialchars($portalTitle); ?> Logo"
              class="brand-logo"
            />
          </div>
          <h1 class="brand-title"><?php echo htmlspecialchars($portalTitle); ?></h1>
          <p class="brand-subtitle"><?php echo htmlspecialchars($portalSubtitle); ?></p>
        </div>

        <ul class="nav-list" id="sidebarNavList">
          <?php foreach ($navItems as $item): ?>
            <?php
              $isActive = ($item['label'] === $activeNav);
              $isEmeraldText = !empty($item['is_emerald_text']);
            ?>
            <li>
              <a
                href="<?php echo htmlspecialchars($item['href']); ?>"
                class="nav-item-link <?php echo $isActive ? 'active' : ''; ?> <?php echo $isEmeraldText ? 'emerald-text' : ''; ?>"
              >
                <span class="nav-left">
                  <i class="bi <?php echo htmlspecialchars($item['icon']); ?>"></i>
                  <span><?php echo htmlspecialchars($item['label']); ?></span>
                </span>
                <?php if (!empty($item['badge'])): ?>
                  <span class="nav-badge <?php echo htmlspecialchars($item['badge_type']); ?>">
                    <?php echo (int)$item['badge']; ?>
                  </span>
                <?php endif; ?>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>

      <div class="sidebar-footer-card">
        <div class="user-row">
          <span class="user-initials"><?php echo htmlspecialchars($resident['initials']); ?></span>
          <div>
            <div class="user-name"><?php echo htmlspecialchars($resident['display_name']); ?></div>
            <div class="user-role"><?php echo htmlspecialchars($resident['role_label']); ?></div>
          </div>
        </div>
        <p class="user-note">Monitor collections, schedules, and household docs from one place.</p>
      </div>
    </aside>

    <!-- Main Right Area -->
    <div class="main-wrapper">
      <main class="content-container">
        <section class="dashboard-sheet" aria-label="Resident Dashboard">
          
          <!-- Header Greeting -->
          <div class="dashboard-header">
            <img
              src="<?php echo htmlspecialchars($resident['avatar']); ?>"
              alt="<?php echo htmlspecialchars($resident['full_name']); ?>"
              class="header-avatar"
            />
            <div>
              <div class="welcome-title-group">
                <h2 class="welcome-title">Welcome, <?php echo htmlspecialchars($resident['full_name']); ?></h2>
                <span class="portal-badge">Resident Portal</span>
              </div>
              <p class="header-sub">
                <i class="bi bi-check-lg checkmark-icon"></i>Together we keep Barangay Lobogon clean and green for a healthier community.
              </p>
            </div>
          </div>

          <!-- Top Metric Cards Grid -->
          <div class="row g-3 mb-4">
            <div class="col-12 col-md-4">
              <div class="metric-card metric-card-next">
                <div class="metric-card-label">
                  <span class="metric-card-dot"></span> Next Collection
                </div>
                <div class="metric-card-main"><?php echo htmlspecialchars($nextCollection['date']); ?></div>
                <p class="metric-card-sub"><?php echo htmlspecialchars($nextCollection['time']); ?></p>
              </div>
            </div>

            <div class="col-12 col-md-4">
              <div class="metric-card metric-card-last">
                <div class="metric-card-label">
                  <i class="bi bi-clock-history"></i> Last Schedule
                </div>
                <div class="metric-card-main"><?php echo htmlspecialchars($lastSchedule['date']); ?></div>
                <p class="metric-card-sub"><?php echo htmlspecialchars($lastSchedule['detail']); ?> <?php if ($lastSchedule['status'] !== ''): ?><span class="status-pill-<?php echo htmlspecialchars($lastSchedule['status_class']); ?>"><?php echo htmlspecialchars($lastSchedule['status']); ?></span><?php endif; ?></p>
              </div>
            </div>

            <div class="col-12 col-md-4">
              <div class="metric-card metric-card-waste">
                <div class="metric-card-label">
                  <i class="bi bi-trash3"></i> Waste Collected
                </div>
                <div class="metric-card-main"><?php echo htmlspecialchars($totalWaste['weight']); ?></div>
                <p class="metric-card-sub"><?php echo htmlspecialchars($totalWaste['subtext']); ?></p>
              </div>
            </div>
          </div>

          <!-- Middle Split Panels -->
          <div class="row g-3 mb-4">
            <!-- Left: Upcoming Collection -->
            <div class="col-12 col-md-7">
              <div class="card-panel">
                <div class="panel-heading">
                  <h3 class="panel-title">
                    <i class="bi bi-calendar-event"></i> Upcoming Collection
                  </h3>
                </div>
                <div class="panel-body">
                  <div class="detail-row">
                    <span class="detail-label-col">
                      <i class="bi bi-calendar3 text-primary"></i> Date
                    </span>
                    <span class="detail-val-col"><?php echo htmlspecialchars($nextCollection['date']); ?></span>
                  </div>
                  <div class="detail-row">
                    <span class="detail-label-col">
                      <i class="bi bi-clock text-primary"></i> Time
                    </span>
                    <span class="detail-val-col"><?php echo htmlspecialchars($nextCollection['time']); ?></span>
                  </div>
                  <div class="detail-row">
                    <span class="detail-label-col">
                      <i class="bi bi-geo-alt-fill text-danger"></i> Purok / Zone
                    </span>
                    <span class="detail-val-col"><?php echo htmlspecialchars($nextCollection['purok']); ?></span>
                  </div>
                  <div class="detail-row">
                    <span class="detail-label-col">
                      <i class="bi bi-recycle text-success"></i> Waste Type
                    </span>
                    <span class="detail-val-col"><?php echo htmlspecialchars($nextCollection['waste_type']); ?></span>
                  </div>
                  <div class="detail-row">
                    <span class="detail-label-col">
                      <i class="bi bi-check-circle-fill text-success"></i> Collection Status
                    </span>
                    <span class="detail-val-col">
                      <span class="status-pill-<?php echo htmlspecialchars($nextCollection['status_class']); ?>">• <?php echo htmlspecialchars($nextCollection['status']); ?></span>
                    </span>
                  </div>
                </div>
              </div>
            </div>

            <!-- Right: Waste Summary -->
            <div class="col-12 col-md-5">
              <div class="card-panel">
                <div class="panel-heading">
                  <h3 class="panel-title">Waste Summary</h3>
                </div>
                <div class="panel-body">
                  <?php foreach ($wasteSummary as $item): ?>
                    <div class="summary-row">
                      <span class="summary-type">
                        <span class="summary-dot" style="background-color: <?php echo htmlspecialchars($item['color']); ?>;"></span>
                        <?php echo htmlspecialchars($item['type']); ?>
                      </span>
                      <span class="summary-weight"><?php echo htmlspecialchars($item['weight']); ?></span>
                    </div>
                  <?php endforeach; ?>
                  <div class="summary-footer-labels">
                    <span>Residual</span>
                    <span>Recyclable</span>
                    <span>Biodegradable</span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Bottom: Recent Collected Waste -->
          <div class="card-panel">
            <div class="panel-heading">
              <h3 class="panel-title">
                <i class="bi bi-clock-history"></i> Recent Collected Waste
              </h3>
            </div>
            <div class="table-responsive">
              <table class="waste-table">
                <thead>
                  <tr>
                    <th>Date Collected</th>
                    <th>Waste Type</th>
                    <th>Purok / Zone</th>
                    <th class="th-weight">Weight</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (!$recentWaste): ?>
                    <tr><td colspan="4" class="text-center text-muted py-4">No completed waste collections have been recorded yet.</td></tr>
                  <?php else: foreach ($recentWaste as $row): ?>
                    <tr>
                      <td class="fw-semibold"><?php echo htmlspecialchars($row['date']); ?></td>
                      <td><?php echo htmlspecialchars($row['waste_type']); ?></td>
                      <td><?php echo htmlspecialchars($row['purok']); ?></td>
                      <td class="col-weight"><?php echo htmlspecialchars($row['weight']); ?></td>
                    </tr>
                  <?php endforeach; endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Collection Reminder Banner -->
          <div class="reminder-bar">
            <span class="reminder-bell-badge">
              <i class="bi bi-bell-fill"></i>
            </span>
            <div class="reminder-text-group">
              <h4 class="reminder-title">Collection Reminder</h4>
              <p class="reminder-sub">Please put out waste before 7:00am on the scheduled collection date.</p>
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
