<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');
log_page_view($db, 'admin', 'reports');

$portalTitle = "Barangay Lobogon";
$portalSubtitle = "Waste collection management";
$activeRole = "Admin";
$activeNav = "Waste Weigh-In Logs";
$adminOffice = [
    "initials" => "BL",
    "name" => "Brgy. Admin Office",
    "role" => "Waste Management Admin",
    "note" => "Manage collection schedules, reports, and resident documents.",
];

$residentOptions = [];
$residentResult = $db->query(
    "SELECT id, full_name
     FROM residents
     WHERE account_status = 'active'
     ORDER BY full_name"
);
while ($residentOption = $residentResult->fetch_assoc()) {
    $residentOptions[] = $residentOption;
}

$disposalValues = [
    'resident_id' => '',
    'date' => date('Y-m-d'),
    'zone' => 'Purok - 1',
    'waste_type' => 'Biodegradable',
    'weight' => '',
];
$requestedResidentId = filter_var($_GET['resident_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestedResidentId !== false) {
    foreach ($residentOptions as $residentOption) {
        if ((int) $residentOption['id'] === $requestedResidentId) {
            $disposalValues['resident_id'] = (string) $requestedResidentId;
            break;
        }
    }
}
$disposalErrors = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') !== 'record_resident_disposal') {
        http_response_code(400);
        exit('Invalid waste record action.');
    }

    $disposalValues = [
        'resident_id' => trim((string) ($_POST['resident_id'] ?? '')),
        'date' => trim((string) ($_POST['collection_date'] ?? '')),
        'zone' => trim((string) ($_POST['purok'] ?? '')),
        'waste_type' => trim((string) ($_POST['waste_type'] ?? '')),
        'weight' => trim((string) ($_POST['weight_kg'] ?? '')),
    ];
    $residentId = filter_var($disposalValues['resident_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $residentName = '';
    if ($residentId === false) {
        $disposalErrors[] = 'Select an active resident.';
    } else {
        $residentLookup = $db->prepare("SELECT full_name FROM residents WHERE id = ? AND account_status = 'active' LIMIT 1");
        $residentLookup->bind_param('i', $residentId);
        $residentLookup->execute();
        $residentRow = $residentLookup->get_result()->fetch_assoc();
        $residentLookup->close();
        if (!$residentRow) {
            $disposalErrors[] = 'Select an active resident.';
        } else {
            $residentName = (string) $residentRow['full_name'];
        }
    }

    $disposalDate = DateTimeImmutable::createFromFormat('!Y-m-d', $disposalValues['date']);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$disposalDate || $disposalDate->format('Y-m-d') !== $disposalValues['date']
        || ($dateErrors !== false && ($dateErrors['warning_count'] || $dateErrors['error_count']))) {
        $disposalErrors[] = 'Choose a valid disposal date.';
    }

    $zones = ['Purok - 1', 'Purok - 2', 'Purok - 3', 'Purok - 4', 'Purok - 5'];
    $wasteTypes = ['Biodegradable', 'Recyclable', 'Residual'];
    if (!in_array($disposalValues['zone'], $zones, true)) {
        $disposalErrors[] = 'Choose a valid Purok / Zone.';
    }
    if (!in_array($disposalValues['waste_type'], $wasteTypes, true)) {
        $disposalErrors[] = 'Choose a valid waste type.';
    }
    $weight = filter_var($disposalValues['weight'], FILTER_VALIDATE_FLOAT);
    if ($weight === false || $weight <= 0 || $weight >= 100000000
        || !preg_match('/^\d+(?:\.\d{1,2})?$/', $disposalValues['weight'])) {
        $disposalErrors[] = 'Enter a positive waste weight below 100,000,000 kg.';
    }

    if (!$disposalErrors) {
        $accountId = (int) current_account()['id'];
        $db->begin_transaction();
        try {
            $insert = $db->prepare(
                "INSERT INTO waste_records (resident_id, collection_date, purok, waste_type, weight_kg, status, recorded_by)
                 VALUES (?, ?, ?, ?, ?, 'collected', ?)"
            );
            $insert->bind_param(
                'isssdi',
                $residentId,
                $disposalValues['date'],
                $disposalValues['zone'],
                $disposalValues['waste_type'],
                $weight,
                $accountId
            );
            $insert->execute();
            $recordId = (int) $insert->insert_id;
            $insert->close();
            log_activity(
                $db,
                $accountId,
                'admin',
                'recorded',
                'waste_record',
                $recordId,
                sprintf('Recorded %.2f kg of %s waste for %s', $weight, $disposalValues['waste_type'], $residentName)
            );
            $db->commit();
            header('Location: report.php?recorded=1&resident_id=' . $residentId);
            exit;
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    }
}

$reportingPeriods = ['all' => 'All Recorded Dates'];
$periodResult = $db->query(
    "SELECT DISTINCT DATE_FORMAT(collection_date, '%Y-%m') AS period_key,
            DATE_FORMAT(collection_date, '%M %Y') AS period_label,
            YEAR(collection_date) AS year_key
     FROM waste_records
     ORDER BY period_key DESC"
);
$seenYears = [];
while ($periodRow = $periodResult->fetch_assoc()) {
    $reportingPeriods['month:' . $periodRow['period_key']] = $periodRow['period_label'];
    $seenYears[(string) $periodRow['year_key']] = true;
}
foreach (array_keys($seenYears) as $year) {
    $reportingPeriods['year:' . $year] = $year . ' Summary';
}

$zoneFilters = ['all' => 'All Zones'];
$zoneResult = $db->query('SELECT DISTINCT purok FROM waste_records ORDER BY purok');
while ($zoneRow = $zoneResult->fetch_assoc()) {
    $zoneFilters[$zoneRow['purok']] = $zoneRow['purok'];
}

$wasteTypeFilters = ['all' => 'All Waste Types'];
$wasteTypeResult = $db->query('SELECT DISTINCT waste_type FROM waste_records ORDER BY waste_type');
while ($typeRow = $wasteTypeResult->fetch_assoc()) {
    $displayType = $typeRow['waste_type'] === 'Recycle' ? 'Recyclable' : $typeRow['waste_type'];
    $wasteTypeFilters[$displayType] = $displayType;
}

$statusFilters = ['all' => 'All Statuses'];
$statusResult = $db->query('SELECT DISTINCT status FROM waste_records ORDER BY status');
while ($statusRow = $statusResult->fetch_assoc()) {
    $statusFilters[$statusRow['status']] = ucfirst(str_replace('_', ' ', $statusRow['status']));
}

$selectedPeriod = (string) ($_GET['period'] ?? 'all');
$selectedZone = (string) ($_GET['zone'] ?? 'all');
$selectedWasteType = (string) ($_GET['waste_type'] ?? 'all');
$selectedStatus = (string) ($_GET['status'] ?? 'all');
if (!isset($reportingPeriods[$selectedPeriod])) $selectedPeriod = 'all';
if (!isset($zoneFilters[$selectedZone])) $selectedZone = 'all';
if (!isset($wasteTypeFilters[$selectedWasteType])) $selectedWasteType = 'all';
if (!isset($statusFilters[$selectedStatus])) $selectedStatus = 'all';

$monthFilter = preg_match('/^month:/', $selectedPeriod) ? substr($selectedPeriod, 6) : '';
$yearFilter = preg_match('/^year:/', $selectedPeriod) ? substr($selectedPeriod, 5) : '';
$zoneFilter = $selectedZone === 'all' ? '' : $selectedZone;
$typeFilter = $selectedWasteType === 'all' ? '' : $selectedWasteType;
$statusFilter = $selectedStatus === 'all' ? '' : $selectedStatus;
$logsQuery = $db->prepare(
    "SELECT wr.id, wr.collection_date, wr.created_at, wr.purok, wr.waste_type, wr.weight_kg, wr.status, wr.notes,
            r.full_name AS resident_name
     FROM waste_records wr
     LEFT JOIN residents r ON r.id = wr.resident_id
     WHERE (? = '' OR DATE_FORMAT(wr.collection_date, '%Y-%m') = ?)
       AND (? = '' OR YEAR(wr.collection_date) = ?)
       AND (? = '' OR wr.purok = ?)
       AND (? = '' OR wr.waste_type = ? OR (? = 'Recyclable' AND wr.waste_type = 'Recycle'))
       AND (? = '' OR wr.status = ?)
     ORDER BY wr.collection_date DESC, wr.id DESC"
);
$logsQuery->bind_param(
    'sssssssssss',
    $monthFilter,
    $monthFilter,
    $yearFilter,
    $yearFilter,
    $zoneFilter,
    $zoneFilter,
    $typeFilter,
    $typeFilter,
    $typeFilter,
    $statusFilter,
    $statusFilter
);
$logsQuery->execute();
$logRows = $logsQuery->get_result()->fetch_all(MYSQLI_ASSOC);
$logsQuery->close();
$requestedViewRecordId = filter_var($_GET['view_record'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$viewRecordId = $requestedViewRecordId === false ? 0 : (int) $requestedViewRecordId;

$detailedLogs = [];
$purokTotals = [];
$weightTotals = ['total' => 0.0, 'Biodegradable' => 0.0, 'Recyclable' => 0.0, 'Residual' => 0.0];
foreach ($logRows as $row) {
    $wasteType = $row['waste_type'] === 'Recycle' ? 'Recyclable' : $row['waste_type'];
    $weight = (float) $row['weight_kg'];
    $weightTotals['total'] += $weight;
    if (isset($weightTotals[$wasteType])) $weightTotals[$wasteType] += $weight;
    $detailedLogs[] = [
        'id' => (int) $row['id'],
        'date' => date('F j, Y', strtotime($row['collection_date'])),
        'time' => date('g:ia', strtotime($row['created_at'])),
        'resident' => $row['resident_name'] ?: '—',
        'purok' => $row['purok'],
        'waste_type' => $wasteType,
        'weight' => number_format($weight, 2),
        'status' => ucfirst(str_replace('_', ' ', $row['status'])),
        'remarks' => $row['notes'] ?: '—',
    ];

    $zone = $row['purok'];
    if (!isset($purokTotals[$zone])) {
        $purokTotals[$zone] = ['bio' => 0.0, 'rec' => 0.0, 'res' => 0.0, 'total' => 0.0];
    }
    if ($wasteType === 'Biodegradable') $purokTotals[$zone]['bio'] += $weight;
    if ($wasteType === 'Recyclable') $purokTotals[$zone]['rec'] += $weight;
    if ($wasteType === 'Residual') $purokTotals[$zone]['res'] += $weight;
    $purokTotals[$zone]['total'] += $weight;
}

$summaryCards = [];
$cardDefinitions = [
    ['TOTAL COLLECTED', 'total', '#ecfdf5', '#6ee7b7', '#059669', '#065f46', '#10b981'],
    ['BIODEGRADABLE', 'Biodegradable', '#f0fdf4', '#86efac', '#16a34a', '#14532d', '#22c55e'],
    ['RECYCLABLE', 'Recyclable', '#eff6ff', '#93c5fd', '#2563eb', '#1e3a8a', '#3b82f6'],
    ['RESIDUAL', 'Residual', '#fffbeb', '#fcd34d', '#d97706', '#78350f', '#f59e0b'],
];
foreach ($cardDefinitions as [$label, $key, $background, $border, $labelColor, $valueColor, $subColor]) {
    $value = $weightTotals[$key];
    $summaryCards[] = [
        'label' => $label,
        'value' => number_format($value, 2) . ' kg',
        'sub' => $key === 'total'
            ? count($detailedLogs) . ' log entr' . (count($detailedLogs) === 1 ? 'y' : 'ies')
            : number_format($weightTotals['total'] > 0 ? $value / $weightTotals['total'] * 100 : 0, 1) . '%',
        'bg' => $background,
        'border' => $border,
        'label_color' => $labelColor,
        'value_color' => $valueColor,
        'sub_color' => $subColor,
    ];
}
$summaryCards[] = [
    'label' => 'HOUSEHOLDS',
    'value' => (string) (int) $db->query("SELECT COUNT(*) AS total FROM residents WHERE account_status = 'active'")->fetch_assoc()['total'],
    'sub' => 'Registered',
    'bg' => '#f9fafb',
    'border' => '#d1d5db',
    'label_color' => '#4b5563',
    'value_color' => '#111827',
    'sub_color' => '#6b7280',
];
$summaryCards[] = [
    'label' => 'SCHEDULES',
    'value' => (string) (int) $db->query('SELECT COUNT(*) AS total FROM collection_schedule')->fetch_assoc()['total'],
    'sub' => 'Published',
    'bg' => '#f9fafb',
    'border' => '#d1d5db',
    'label_color' => '#4b5563',
    'value_color' => '#111827',
    'sub_color' => '#6b7280',
];

$purokBreakdown = [];
foreach ($purokTotals as $zone => $totals) {
    $purokBreakdown[] = [
        'purok' => $zone,
        'bio' => number_format($totals['bio'], 2),
        'rec' => number_format($totals['rec'], 2),
        'res' => number_format($totals['res'], 2),
        'total' => number_format($totals['total'], 2) . ' kg',
        'share' => number_format($weightTotals['total'] > 0 ? $totals['total'] / $weightTotals['total'] * 100 : 0, 1) . '%',
        'highlight' => $totals['total'] > 0,
    ];
}
$filteredTotal = number_format($weightTotals['total'], 2) . ' kg';
$selectedPeriodLabel = $reportingPeriods[$selectedPeriod];
$selectedScope = implode(' • ', [
    $selectedZone === 'all' ? 'All Zones' : $zoneFilters[$selectedZone],
    $selectedWasteType === 'all' ? 'All Waste Types' : $wasteTypeFilters[$selectedWasteType],
    $selectedStatus === 'all' ? 'All Statuses' : $statusFilters[$selectedStatus],
]);

$navItems = [
    ["label" => "Dashboard Overview", "icon" => "bi-speedometer2", "href" => "Admin_Overview.php", "badge" => null, "badge_type" => null],
    ["label" => "Collection Schedules", "icon" => "bi-calendar3", "href" => "Collection_Schedule.php", "badge" => null, "badge_type" => null],
    ["label" => "Waste Weigh-In Logs", "icon" => "bi-clipboard-data", "href" => "report.php", "badge" => null, "badge_type" => null],
    ["label" => "Resident Registry", "icon" => "bi-people", "href" => "Resident_Registry.php", "badge" => null, "badge_type" => null],
    ["label" => "Admin Profile", "icon" => "bi-person", "href" => "profile.php", "badge" => null, "badge_type" => null],
    ["label" => "Database Backup & Restore", "icon" => "bi-database-lock", "href" => "Database_Backup.php", "badge" => null, "badge_type" => null],
    ["label" => "Log Out", "icon" => "bi-box-arrow-right", "href" => "login.php?logout=1", "badge" => null, "badge_type" => null],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Waste Management Reports — <?php echo htmlspecialchars($portalTitle); ?></title>

  <!-- Bootstrap 5 CSS CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <!-- Bootstrap Icons CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-sidebar: #0c141d;
      --bg-canvas: #a9bcc9;
      --emerald-bright: #00c853;
      --emerald-bright-hover: #008f45;
      --emerald-dark: #087c3d;
      --emerald-dark-hover: #066331;
      --emerald-bar: #00a651;
      --mint-filter-bg: #d1fae5;
      --mint-filter-border: #6ee7b7;
      --text-primary: #111827;
      --text-secondary: #6b7280;
      --border-light: #e5e7eb;
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
      color: var(--text-primary);
      background: linear-gradient(125deg, #b5c7d3 0%, #a9bcc9 48%, #9db0be 100%);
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
      background-color: #0c141d;
      border-right: 1px solid #1b2836;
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
      color: #ffffff;
      margin: 0;
      line-height: 1.25;
    }

    .brand-subtitle {
      font-size: 10.5px;
      color: #94a3b8;
      margin: 2px 0 0;
    }

    /* Role Switcher */
    /* Sidebar Search */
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
      color: #cbd5e1;
      transition: background-color 0.15s ease, color 0.15s ease;
    }

    .nav-item-link .nav-left {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .nav-item-link i {
      font-size: 14px;
      color: #94a3b8;
    }

    .nav-item-link:hover:not(.active) {
      background-color: rgba(255, 255, 255, 0.07);
      color: #ffffff;
    }

    .nav-item-link.active {
      background-color: #00c853;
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

    .nav-badge.amber {
      background-color: #fef3c7;
      color: #b45309;
    }

    /* Sidebar Footer Card */
    .sidebar-footer-card {
      border: 1px solid #263442;
      border-radius: 12px;
      padding: 11px 12px;
      background-color: #17212c;
      margin-top: 16px;
    }

    .office-row {
      display: flex;
      align-items: center;
      gap: 9px;
      margin-bottom: 7px;
    }

    .office-initials {
      width: 30px;
      height: 30px;
      border-radius: 50%;
      background-color: #d1fae5;
      color: #047857;
      font-size: 11px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .office-name {
      font-size: 11.5px;
      font-weight: 700;
      color: #ffffff;
      line-height: 1.2;
    }

    .office-role {
      font-size: 10px;
      color: #94a3b8;
      line-height: 1.2;
    }

    .office-note {
      font-size: 9.8px;
      color: #94a3b8;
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
        linear-gradient(125deg, #b5c7d3 0%, #a9bcc9 48%, #9db0be 100%);
      overflow-x: hidden;
    }

    .content-container {
      padding: 24px 28px 20px;
      flex: 1;
      display: flex;
      align-items: flex-start;
      justify-content: center;
    }

    /* Main White Sheet */
    .reports-sheet {
      width: 100%;
      max-width: 1120px;
      background-color: #ffffff;
      border-radius: 16px;
      padding: 22px 24px 26px;
      box-shadow: 0 12px 32px rgba(15, 23, 42, 0.09);
    }

    /* Sheet Header */
    .sheet-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 16px;
      flex-wrap: wrap;
    }

    .header-left {
      display: flex;
      align-items: center;
      gap: 11px;
    }

    .header-report-badge {
      width: 34px;
      height: 34px;
      border-radius: 8px;
      background-color: var(--emerald-dark);
      color: #ffffff;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 16px;
      flex-shrink: 0;
    }

    .sheet-title {
      font-size: 18px;
      font-weight: 700;
      color: var(--text-primary);
      margin: 0;
      line-height: 1.2;
    }

    .sheet-subtitle {
      font-size: 11px;
      color: #94a3b8;
      margin: 2px 0 0;
    }

    .header-actions {
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .btn-export-csv {
      background-color: #ffffff;
      color: #1f2937;
      border: 1px solid #d1d5db;
      border-radius: 7px;
      padding: 6px 12px;
      font-size: 11px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      cursor: pointer;
    }

    .btn-export-csv:hover {
      background-color: #f9fafb;
    }

    .btn-print-pdf {
      background-color: var(--emerald-bright);
      color: #ffffff;
      border: none;
      border-radius: 7px;
      padding: 6px 13px;
      font-size: 11px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      cursor: pointer;
    }

    .btn-print-pdf:hover {
      background-color: var(--emerald-bright-hover);
    }

    /* Filter Bar */
    .report-filter-bar {
      background-color: var(--mint-filter-bg);
      border: 1px solid var(--mint-filter-border);
      border-radius: 10px;
      padding: 10px 12px;
      margin-bottom: 18px;
    }

    .record-disposal-panel {
      background: #f8fafc;
      border: 1px solid var(--border-light);
      border-radius: 10px;
      padding: 14px;
      margin-bottom: 18px;
    }

    .record-disposal-panel h3 {
      font-size: 14px;
      font-weight: 700;
      margin: 0 0 10px;
    }

    .filter-label {
      display: flex;
      align-items: center;
      gap: 4px;
      font-size: 10px;
      font-weight: 700;
      color: #065f46;
      margin-bottom: 4px;
    }

    .filter-select {
      width: 100%;
      height: 30px;
      border: 1px solid #a7f3d0;
      border-radius: 6px;
      padding: 0 8px;
      font-size: 10.5px;
      font-weight: 600;
      color: #111827;
      background-color: #ffffff;
    }

    /* Official Document Container */
    .official-doc-box {
      border: 1px solid #e5e7eb;
      border-radius: 10px;
      padding: 20px 22px;
      background-color: #ffffff;
    }

    .doc-top-meta {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 16px;
      padding-bottom: 14px;
      border-bottom: 2px solid #065f46;
      margin-bottom: 14px;
      flex-wrap: wrap;
    }

    .doc-gov-left {
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .doc-seal-img {
      width: 48px;
      height: 48px;
      border-radius: 50%;
      object-fit: cover;
      border: 1px solid #d1fae5;
      flex-shrink: 0;
    }

    .doc-gov-lines {
      font-size: 9px;
      font-weight: 700;
      letter-spacing: 0.03em;
      color: #6b7280;
      line-height: 1.3;
      text-transform: uppercase;
    }

    .doc-brgy-name {
      font-size: 12.5px;
      font-weight: 800;
      color: #065f46;
      margin: 1px 0;
    }

    .doc-committee {
      font-size: 9.5px;
      color: #6b7280;
      margin: 0;
    }

    .doc-ref-right {
      text-align: right;
      font-size: 9.5px;
      color: #4b5563;
      line-height: 1.45;
    }

    .doc-ref-right strong {
      color: #111827;
    }

    .doc-report-banner {
      text-align: center;
      margin-bottom: 14px;
    }

    .doc-report-title {
      font-size: 12px;
      font-weight: 800;
      letter-spacing: 0.03em;
      color: #111827;
      margin: 0 0 2px;
      text-transform: uppercase;
    }

    .doc-report-sub {
      font-size: 9.5px;
      color: #6b7280;
      margin: 0;
    }

    /* 6 Metric Mini Cards */
    .metric-grid-6 {
      display: grid;
      grid-template-columns: repeat(6, 1fr);
      gap: 8px;
      margin-bottom: 18px;
    }

    .metric-tile {
      border-radius: 7px;
      padding: 8px 6px;
      text-align: center;
    }

    .metric-tile-label {
      font-size: 8px;
      font-weight: 800;
      letter-spacing: 0.02em;
      margin-bottom: 3px;
      text-transform: uppercase;
    }

    .metric-tile-val {
      font-size: 12px;
      font-weight: 800;
      line-height: 1.2;
      margin-bottom: 2px;
    }

    .metric-tile-sub {
      font-size: 8.5px;
      font-weight: 600;
      margin: 0;
    }

    /* Section Titles inside Report */
    .report-sec-title {
      font-size: 10px;
      font-weight: 800;
      letter-spacing: 0.03em;
      color: #065f46;
      text-transform: uppercase;
      margin: 0 0 8px;
    }

    /* Report Tables */
    .rep-table {
      width: 100%;
      border-collapse: collapse;
      margin-bottom: 16px;
    }

    .rep-table thead th {
      background-color: var(--emerald-dark);
      color: #ffffff;
      font-size: 9.5px;
      font-weight: 700;
      padding: 6px 10px;
      border: 1px solid #006633;
      white-space: nowrap;
    }

    .rep-table tbody td {
      font-size: 9.5px;
      padding: 6px 10px;
      border-bottom: 1px solid #e5e7eb;
      color: #374151;
      white-space: nowrap;
    }

    .rep-table tbody tr.row-highlight td {
      background-color: #f0fdf4;
      font-weight: 700;
      color: #065f46;
    }

    .total-footer-bar {
      background-color: #f3f4f6;
      border: 1px solid #e5e7eb;
      border-radius: 5px;
      padding: 6px 12px;
      display: flex;
      justify-content: flex-end;
      align-items: center;
      gap: 24px;
      font-size: 9.5px;
      font-weight: 800;
      color: #111827;
      margin-bottom: 18px;
    }

    .total-footer-bar .total-kg-val {
      color: #059669;
    }

    .pill-pending-sm {
      background-color: #fef3c7;
      color: #b45309;
      font-size: 8.5px;
      font-weight: 700;
      padding: 2px 7px;
      border-radius: 999px;
      display: inline-block;
    }

    /* Signatories */
    .signatories-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 48px;
      padding-top: 18px;
      margin-top: 10px;
    }

    .sig-lead {
      font-size: 9px;
      color: #6b7280;
      margin-bottom: 28px;
    }

    .sig-line {
      border-top: 1px solid #9ca3af;
      padding-top: 4px;
      font-size: 9.5px;
      font-weight: 700;
      color: #111827;
    }

    .sig-role {
      font-size: 8.5px;
      color: #6b7280;
      margin: 1px 0 0;
    }

    /* Bottom Admin Status Bar */
    .admin-bottom-bar {
      background-color: var(--emerald-bar);
      color: #ffffff;
      font-size: 11px;
      font-weight: 600;
      padding: 6px 16px;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    @media print {
      .sidebar,
      .sheet-header,
      .report-filter-bar,
      .no-print,
      .admin-bottom-bar {
        display: none !important;
      }

      .main-wrapper {
        background: linear-gradient(125deg, #b5c7d3 0%, #a9bcc9 48%, #9db0be 100%) !important;
      }

      .content-container {
        background: transparent !important;
        padding: 14px !important;
      }

      .reports-sheet {
        background: #ffffff !important;
        padding: 0 !important;
        box-shadow: none !important;
      }
    }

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

      .metric-grid-6 {
        grid-template-columns: repeat(3, 1fr);
      }
    }

    @media (max-width: 575.98px) {
      .metric-grid-6 {
        grid-template-columns: repeat(2, 1fr);
      }

      .signatories-grid {
        grid-template-columns: 1fr;
        gap: 20px;
      }
    }
  </style>
  <link rel="stylesheet" href="../asset/admin-portal-theme.css">
  <link rel="stylesheet" href="../asset/admin-notification-bell.css">
</head>
<body>
  <div class="portal-shell">
    <!-- Left Sidebar -->
    <aside class="sidebar" aria-label="Admin Sidebar Navigation">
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

        <ul class="nav-list">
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
        <div class="office-row">
          <span class="office-initials"><?php echo htmlspecialchars($adminOffice['initials']); ?></span>
          <div>
            <div class="office-name"><?php echo htmlspecialchars($adminOffice['name']); ?></div>
            <div class="office-role"><?php echo htmlspecialchars($adminOffice['role']); ?></div>
          </div>
        </div>
        <p class="office-note"><?php echo htmlspecialchars($adminOffice['note']); ?></p>
      </div>
    </aside>

    <!-- Main Right Area -->
    <div class="main-wrapper">
      <main class="content-container">
        <section class="reports-sheet" aria-label="Waste Management Reports">
          <!-- Top Header -->
          <div class="sheet-header">
            <div class="header-left">
              <span class="header-report-badge">
                <i class="bi bi-file-earmark-bar-graph-fill"></i>
              </span>
              <div>
                <h2 class="sheet-title">Waste Management Reports</h2>
                <p class="sheet-subtitle">Filter waste collection logs and print the official Barangay Lobogon summary report.</p>
              </div>
            </div>

            <div class="header-actions">
              <?php require __DIR__ . '/../includes/admin-notification-bell.php'; ?>
              <button type="button" class="btn-export-csv" onclick="window.print()">
                <i class="bi bi-filetype-csv"></i> Export CSV
              </button>
              <button type="button" class="btn-print-pdf" onclick="window.print()">
                <i class="bi bi-printer-fill"></i> Print Report / Save as PDF
              </button>
            </div>
          </div>

          <section class="record-disposal-panel no-print" aria-labelledby="recordDisposalTitle">
            <h3 id="recordDisposalTitle"><i class="bi bi-recycle text-success me-1"></i>Record Resident Waste Disposal</h3>
            <?php if (isset($_GET['recorded'])): ?>
              <div class="alert alert-success py-2" role="status">Resident disposal recorded. It is now shown on the resident's card and in the admin activity feed.</div>
            <?php endif; ?>
            <?php foreach ($disposalErrors as $disposalError): ?>
              <div class="alert alert-danger py-2" role="alert"><?php echo h($disposalError); ?></div>
            <?php endforeach; ?>
            <form method="post" action="report.php" class="row g-2 align-items-end">
              <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
              <input type="hidden" name="action" value="record_resident_disposal">
              <div class="col-12 col-md-4">
                <label for="disposalResident" class="form-label small fw-semibold mb-1">Resident</label>
                <select id="disposalResident" name="resident_id" class="form-select form-select-sm" required>
                  <option value="">Select a resident</option>
                  <?php foreach ($residentOptions as $residentOption): ?>
                    <option value="<?php echo (int) $residentOption['id']; ?>"<?php echo $disposalValues['resident_id'] === (string) $residentOption['id'] ? ' selected' : ''; ?>><?php echo h($residentOption['full_name']); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-6 col-md-2">
                <label for="disposalDate" class="form-label small fw-semibold mb-1">Date</label>
                <input type="date" id="disposalDate" name="collection_date" class="form-control form-control-sm" value="<?php echo h($disposalValues['date']); ?>" required>
              </div>
              <div class="col-6 col-md-2">
                <label for="disposalZone" class="form-label small fw-semibold mb-1">Purok / Zone</label>
                <select id="disposalZone" name="purok" class="form-select form-select-sm" required>
                  <?php foreach (['Purok - 1', 'Purok - 2', 'Purok - 3', 'Purok - 4', 'Purok - 5'] as $zone): ?>
                    <option value="<?php echo h($zone); ?>"<?php echo $disposalValues['zone'] === $zone ? ' selected' : ''; ?>><?php echo h($zone); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-6 col-md-2">
                <label for="disposalType" class="form-label small fw-semibold mb-1">Waste Type</label>
                <select id="disposalType" name="waste_type" class="form-select form-select-sm" required>
                  <?php foreach (['Biodegradable', 'Recyclable', 'Residual'] as $wasteType): ?>
                    <option value="<?php echo h($wasteType); ?>"<?php echo $disposalValues['waste_type'] === $wasteType ? ' selected' : ''; ?>><?php echo h($wasteType); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-6 col-md-2">
                <label for="disposalWeight" class="form-label small fw-semibold mb-1">Weight (kg)</label>
                <input type="number" id="disposalWeight" name="weight_kg" class="form-control form-control-sm" min="0.01" max="99999999.99" step="0.01" value="<?php echo h($disposalValues['weight']); ?>" required>
              </div>
              <div class="col-12">
                <button type="submit" class="btn btn-success btn-sm"<?php echo $residentOptions ? '' : ' disabled'; ?>>
                  <i class="bi bi-clipboard-check me-1"></i>Save Disposal Record
                </button>
                <?php if (!$residentOptions): ?><span class="small text-secondary ms-2">Add an active resident before recording a disposal.</span><?php endif; ?>
              </div>
            </form>
          </section>

          <!-- Filter Bar -->
          <form class="report-filter-bar" method="get" action="report.php">
            <div class="row g-2">
              <div class="col-12 col-sm-6 col-lg-3">
                <label class="filter-label"><i class="bi bi-calendar3"></i> Reporting Period</label>
                <select name="period" class="filter-select" onchange="this.form.submit()">
                  <?php foreach ($reportingPeriods as $value => $period): ?>
                    <option value="<?php echo h($value); ?>" <?php echo $selectedPeriod === $value ? 'selected' : ''; ?>><?php echo h($period); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12 col-sm-6 col-lg-3">
                <label class="filter-label"><i class="bi bi-geo-alt-fill"></i> Purok / Zone</label>
                <select name="zone" class="filter-select" onchange="this.form.submit()">
                  <?php foreach ($zoneFilters as $value => $zone): ?>
                    <option value="<?php echo h($value); ?>" <?php echo $selectedZone === $value ? 'selected' : ''; ?>><?php echo h($zone); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12 col-sm-6 col-lg-3">
                <label class="filter-label"><i class="bi bi-recycle"></i> Waste Type</label>
                <select name="waste_type" class="filter-select" onchange="this.form.submit()">
                  <?php foreach ($wasteTypeFilters as $value => $wt): ?>
                    <option value="<?php echo h($value); ?>" <?php echo $selectedWasteType === $value ? 'selected' : ''; ?>><?php echo h($wt); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-12 col-sm-6 col-lg-3">
                <label class="filter-label"><i class="bi bi-funnel-fill"></i> Record Status</label>
                <select name="status" class="filter-select" onchange="this.form.submit()">
                  <?php foreach ($statusFilters as $value => $st): ?>
                    <option value="<?php echo h($value); ?>" <?php echo $selectedStatus === $value ? 'selected' : ''; ?>><?php echo h($st); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          </form>

          <!-- Official Summary Report Document -->
          <article class="official-doc-box">
            <div class="doc-top-meta">
              <div class="doc-gov-left">
                <img
                  src="https://picsum.photos/100/100?random=41"
                  alt="Barangay Seal"
                  class="doc-seal-img"
                />
                <div>
                  <div class="doc-gov-lines">REPUBLIC OF THE PHILIPPINES</div>
                  <div class="doc-gov-lines">PROVINCE OF SURIGAO DEL NORTE • MUNICIPALITY OF DEL CARMEN</div>
                  <div class="doc-brgy-name">BARANGAY LOBOGON</div>
                  <p class="doc-committee">Office of the Punong Barangay • Solid Waste Management Committee</p>
                </div>
              </div>

              <div class="doc-ref-right">
                <div><strong>Report Ref #:</strong> BL-SWM-<?php echo h(date('Ymd')); ?></div>
                <div><strong>Generated:</strong> <?php echo h(date('F j, Y')); ?></div>
                <div><strong>Period:</strong> <?php echo h($selectedPeriodLabel); ?></div>
                <div><strong>Scope:</strong> <?php echo h($selectedScope); ?></div>
              </div>
            </div>

            <div class="doc-report-banner">
              <h3 class="doc-report-title">OFFICIAL SOLID WASTE COLLECTION & MANAGEMENT SUMMARY REPORT</h3>
              <p class="doc-report-sub">Consolidated collection weights, segregation breakdown, and zone coverage for Barangay Lobogon</p>
            </div>

            <!-- 6 Summary Stat Tiles -->
            <div class="metric-grid-6">
              <?php foreach ($summaryCards as $m): ?>
                <div
                  class="metric-tile"
                  style="background-color: <?php echo htmlspecialchars($m['bg']); ?>; border: 1px solid <?php echo htmlspecialchars($m['border']); ?>;"
                >
                  <div class="metric-tile-label" style="color: <?php echo htmlspecialchars($m['label_color']); ?>;">
                    <?php echo htmlspecialchars($m['label']); ?>
                  </div>
                  <div class="metric-tile-val" style="color: <?php echo htmlspecialchars($m['value_color']); ?>;">
                    <?php echo htmlspecialchars($m['value']); ?>
                  </div>
                  <p class="metric-tile-sub" style="color: <?php echo htmlspecialchars($m['sub_color']); ?>;">
                    <?php echo htmlspecialchars($m['sub']); ?>
                  </p>
                </div>
              <?php endforeach; ?>
            </div>

            <!-- Section I: Detailed Waste Collection Logs -->
            <h4 class="report-sec-title">I. DETAILED WASTE COLLECTION LOGS</h4>
            <div class="table-responsive">
              <table class="rep-table">
                <thead>
                  <tr>
                    <th>Resident</th>
                    <th>Date Collected</th>
                    <th>Time</th>
                    <th>Purok / Zone</th>
                    <th>Waste Type</th>
                    <th class="text-end">Weight (kg)</th>
                    <th class="text-center">Status</th>
                    <th>Remarks</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (!$detailedLogs): ?>
                    <tr><td colspan="8" class="text-center text-muted py-3">No waste records match these filters.</td></tr>
                  <?php endif; ?>
                  <?php foreach ($detailedLogs as $log): ?>
                    <tr id="record-<?php echo $log['id']; ?>"<?php echo $viewRecordId === $log['id'] ? ' class="table-warning"' : ''; ?>>
                      <td class="fw-semibold"><?php echo h($log['resident']); ?></td>
                      <td class="fw-bold text-dark"><?php echo htmlspecialchars($log['date']); ?></td>
                      <td><?php echo htmlspecialchars($log['time']); ?></td>
                      <td class="fw-semibold text-dark"><?php echo htmlspecialchars($log['purok']); ?></td>
                      <td><?php echo htmlspecialchars($log['waste_type']); ?></td>
                      <td class="text-end fw-bold text-success"><?php echo htmlspecialchars($log['weight']); ?></td>
                      <td class="text-center"><span class="pill-pending-sm"><?php echo h($log['status']); ?></span></td>
                      <td><?php echo h($log['remarks']); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="total-footer-bar">
              <span>TOTAL FILTERED WASTE WEIGHT:</span>
              <span class="total-kg-val"><?php echo h($filteredTotal); ?></span>
            </div>

            <!-- Section II: Purok / Zone Collection Breakdown -->
            <h4 class="report-sec-title">II. PUROK / ZONE COLLECTION BREAKDOWN</h4>
            <div class="table-responsive">
              <table class="rep-table mb-2">
                <thead>
                  <tr>
                    <th>Purok / Zone</th>
                    <th class="text-end">Biodegradable (kg)</th>
                    <th class="text-end">Recyclable (kg)</th>
                    <th class="text-end">Residual (kg)</th>
                    <th class="text-end">Zone Total (kg)</th>
                    <th class="text-end">Share (%)</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (!$purokBreakdown): ?>
                    <tr><td colspan="6" class="text-center text-muted py-3">No zone totals for these filters.</td></tr>
                  <?php endif; ?>
                  <?php foreach ($purokBreakdown as $pz): ?>
                    <tr class="<?php echo $pz['highlight'] ? 'row-highlight' : ''; ?>">
                      <td><?php echo htmlspecialchars($pz['purok']); ?></td>
                      <td class="text-end"><?php echo htmlspecialchars($pz['bio']); ?></td>
                      <td class="text-end"><?php echo htmlspecialchars($pz['rec']); ?></td>
                      <td class="text-end"><?php echo htmlspecialchars($pz['res']); ?></td>
                      <td class="text-end"><?php echo htmlspecialchars($pz['total']); ?></td>
                      <td class="text-end"><?php echo htmlspecialchars($pz['share']); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <!-- Signatories -->
            <div class="signatories-grid">
              <div>
                <div class="sig-lead">Prepared and Certified Correct by:</div>
                <div class="sig-line">Barangay Solid Waste Officer</div>
                <p class="sig-role">MENRO / Waste Collection Coordinator, Brgy. Lobogon</p>
              </div>
              <div>
                <div class="sig-lead">Noted and Approved by:</div>
                <div class="sig-line">Punong Barangay</div>
                <p class="sig-role">Barangay Captain, Barangay Lobogon, Del Carmen</p>
              </div>
            </div>
          </article>
        </section>
      </main>

      <!-- Bottom Status Strip -->
      <footer class="admin-bottom-bar">
        <span>|</span>
        <span>Admin Back-End Control Panel</span>
      </footer>
    </div>
  </div>

  <!-- Bootstrap 5 JS Bundle CDN -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="../includes/live-refresh.js" data-sync-url="../includes/sync-status.php" data-sync-revision="<?php echo h((string) data_revision($db)); ?>" defer></script>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
