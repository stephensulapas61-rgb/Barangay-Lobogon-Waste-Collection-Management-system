<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('resident', 'login.php');
$residentProfile = current_resident_profile($db);
log_page_view($db, 'resident', 'household');

$documentErrors = [];
$account = current_account();
$residentId = (int) ($residentProfile['resident_id'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'upload_document') {
    verify_csrf();
    $upload = $_FILES['document_photo'] ?? null;
    if ($residentId < 1) {
        $documentErrors[] = 'Save your profile information before adding documentation photos.';
    } elseif (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $documentErrors[] = 'Choose an image to upload.';
    } elseif ((int) $upload['size'] < 1 || (int) $upload['size'] > 5 * 1024 * 1024) {
        $documentErrors[] = 'Each image must be no larger than 5 MB.';
    } else {
        $imageInfo = @getimagesize($upload['tmp_name']);
        $mimeType = is_array($imageInfo) ? (string) ($imageInfo['mime'] ?? '') : '';
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mimeType])) {
            $documentErrors[] = 'Upload a JPG, PNG, or WEBP image.';
        } else {
            $uploadDirectory = __DIR__ . '/../uploads/resident_documents';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0750, true) && !is_dir($uploadDirectory)) {
                $documentErrors[] = 'The document storage folder is not available.';
            } else {
                $storedName = bin2hex(random_bytes(32)) . '.' . $extensions[$mimeType];
                $storedPath = $uploadDirectory . '/' . $storedName;
                if (!move_uploaded_file($upload['tmp_name'], $storedPath)) {
                    $documentErrors[] = 'The image could not be saved. Please try again.';
                } else {
                    try {
                        $originalName = substr(basename((string) $upload['name']), 0, 255);
                        $fileSize = (int) filesize($storedPath);
                        $uploaderId = (int) $account['id'];
                        $db->begin_transaction();
                        $saveDocument = $db->prepare('INSERT INTO resident_documents (resident_id, uploaded_by, original_name, stored_name, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?)');
                        $saveDocument->bind_param('iisssi', $residentId, $uploaderId, $originalName, $storedName, $mimeType, $fileSize);
                        $saveDocument->execute();
                        $saveDocument->close();
                        log_activity($db, $uploaderId, 'resident', 'uploaded', 'resident_document', null, 'Resident uploaded a household documentation image');
                        $db->commit();
                        $returnPath = (string) ($_POST['return_to'] ?? '');
                        $returnTo = in_array($returnPath, ['user-profile.php', 'Residents.php'], true) ? $returnPath : 'My_Household.php';
                        $uploadFlag = $returnTo === 'Residents.php' ? 'photo_uploaded' : 'uploaded';
                        header('Location: ' . $returnTo . '?' . $uploadFlag . '=1');
                        exit;
                    } catch (Throwable $error) {
                        try { $db->rollback(); } catch (Throwable $rollbackError) {}
                        if (is_file($storedPath)) unlink($storedPath);
                        $documentErrors[] = 'The image could not be added to your documents.';
                    }
                }
            }
        }
    }
}

$documents = [];
if ($residentId > 0) {
    $documentQuery = $db->prepare('SELECT id, original_name, mime_type, created_at FROM resident_documents WHERE resident_id = ? ORDER BY created_at DESC, id DESC');
    $documentQuery->bind_param('i', $residentId);
    $documentQuery->execute();
    $documents = $documentQuery->get_result()->fetch_all(MYSQLI_ASSOC);
    $documentQuery->close();
}
$residentPhoto = '../asset/Logo.png';
foreach ($documents as $document) {
    if (in_array($document['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
        $residentPhoto = 'resident-document.php?id=' . (int) $document['id'];
        break;
    }
}

// Resident household page
$portalTitle = "Barangay Lobogon";
$portalSubtitle = "Waste collection management";
$activeRole = "resident";
$activePage = "household";

$resident = [
    "name" => $residentProfile['full_name'] ?? current_account()['full_name'],
    "initials" => strtoupper(substr($residentProfile['full_name'] ?? current_account()['full_name'], 0, 1)),
    "role" => "Barangay resident",
    "purok" => $residentProfile['purok'] ?? '',
    "household_number" => $residentProfile['household_number'] ?? '',
    "phone" => $residentProfile['phone'] ?? '',
    "address" => $residentProfile['address'] ?? '',
    "helper_text" => "Monitor collections, schedules, and household docs from one place."
];

$pageHeader = [
    "title" => "My Household & Verification Documents",
    "subtitle" => "Update your own household information, profile picture, and verification documents."
];

$documentCount = count($documents);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?php echo htmlspecialchars($portalTitle); ?> — My Household</title>

  <!-- Bootstrap 5.3.3 CSS CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <!-- Bootstrap Icons 1.11.3 CDN -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <style>
    :root {
      --bg-canvas: #cadad3;
      --surface-white: #ffffff;
      --surface-inner: #f8fafc;
      --border-light: #e5e7eb;
      --border-doc: #bbf7d0;
      --bg-doc: #f2fbf5;
      --text-dark: #111827;
      --text-body: #374151;
      --text-muted: #6b7280;
      --green-dark: #007d34;
      --green-footer: #008236;
      --green-title: #008a3b;
      --green-bright: #00d25b;
      --green-toggle: #008236;
      --green-soft: #dcfce7;
      --danger-red: #ef4444;
    }

    * {
      box-sizing: border-box;
    }

    body {
      margin: 0;
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
      font-size: 14px;
      color: var(--text-dark);
      background-color: var(--bg-canvas);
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

    /* Sidebar Search Input */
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

    .nav-link-item.active .nav-badge {
      background-color: #ffffff;
      color: var(--green-dark);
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

    /* Right Main Canvas with Faded Street Scene Backdrop */
    .main-canvas {
      flex: 1 1 auto;
      position: relative;
      background-color: var(--bg-canvas);
      padding: 36px 24px 48px;
      display: flex;
      justify-content: center;
      align-items: flex-start;
      overflow-x: hidden;
    }

    .main-canvas::before {
      content: "";
      position: absolute;
      inset: 0;
      background-image: url("https://picsum.photos/1600/1000?random=64");
      background-size: cover;
      background-position: center;
      opacity: 0.25;
      pointer-events: none;
    }

    .household-card-shell {
      position: relative;
      z-index: 1;
      width: 100%;
      max-width: 900px;
      background-color: var(--surface-white);
      border-radius: 14px;
      box-shadow: 0 12px 30px rgba(17, 24, 39, 0.08);
      padding: 26px 28px 28px;
    }

    /* Top Header Row */
    .header-action-row {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 14px;
      margin-bottom: 20px;
    }

    .page-title-group {
      display: flex;
      align-items: center;
      gap: 13px;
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
      font-size: 20px;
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

    .btn-edit-docs {
      background-color: var(--green-bright);
      color: #ffffff;
      border: none;
      border-radius: 7px;
      padding: 8px 15px;
      font-size: 12px;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      text-decoration: none;
      transition: background-color 0.15s ease;
    }

    .btn-edit-docs:hover {
      background-color: #00b84f;
      color: #ffffff;
    }

    /* Inner Household Profile & Documents Box */
    .inner-profile-box {
      background-color: var(--surface-inner);
      border: 1px solid #eef2f6;
      border-radius: 12px;
      padding: 22px 24px;
    }

    .resident-profile-header {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 18px;
      padding-bottom: 20px;
    }

    .resident-avatar-lg {
      width: 82px;
      height: 82px;
      border-radius: 50%;
      object-fit: cover;
      border: 3px solid #ffffff;
      box-shadow: 0 2px 8px rgba(17, 24, 39, 0.12);
      flex-shrink: 0;
    }

    .resident-name-row {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 8px;
      margin-bottom: 4px;
    }

    .resident-fullname {
      font-size: 17px;
      font-weight: 700;
      color: var(--text-dark);
      margin: 0;
    }

    .purok-pill {
      background-color: var(--green-soft);
      color: var(--green-dark);
      font-size: 11px;
      font-weight: 700;
      padding: 2px 9px;
      border-radius: 999px;
    }

    .household-number-line {
      font-size: 12.5px;
      color: var(--text-muted);
      margin: 0 0 5px;
    }

    .household-number-line strong {
      color: var(--text-dark);
      font-weight: 700;
    }

    .contact-meta-line {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 6px;
      font-size: 11.5px;
      color: var(--text-muted);
      margin: 0;
    }

    /* Verification Documents Section */
    .docs-header-bar {
      display: flex;
      flex-wrap: wrap;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      padding-top: 16px;
      border-top: 1px solid #e5e7eb;
      margin-bottom: 12px;
    }

    .docs-section-title {
      font-size: 11px;
      font-weight: 700;
      letter-spacing: 0.03em;
      text-transform: uppercase;
      color: var(--text-muted);
      margin: 0;
    }

    .btn-upload-doc {
      background: transparent;
      border: none;
      padding: 0;
      color: var(--green-dark);
      font-size: 11.5px;
      font-weight: 700;
      cursor: pointer;
      text-decoration: none;
    }

    .btn-upload-doc:hover {
      text-decoration: underline;
    }

    .doc-list {
      display: flex;
      flex-direction: column;
      gap: 9px;
    }

    .doc-item-row {
      background-color: var(--bg-doc);
      border: 1px solid var(--border-doc);
      border-radius: 7px;
      padding: 10px 14px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
    }

    .doc-file-info {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-size: 12px;
      font-weight: 600;
      color: var(--green-dark);
      word-break: break-all;
    }

    .btn-remove-doc {
      background: transparent;
      border: none;
      padding: 0;
      color: var(--danger-red);
      font-size: 11.5px;
      font-weight: 600;
      cursor: pointer;
      flex-shrink: 0;
    }

    .btn-remove-doc:hover {
      text-decoration: underline;
    }

    /* Bottom Portal Status Strip */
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

    /* Responsive Adjustments */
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
        padding: 20px 14px 32px;
      }
    }

    @media (max-width: 575.98px) {
      .household-card-shell {
        padding: 18px 14px;
        border-radius: 12px;
      }

      .inner-profile-box {
        padding: 16px 14px;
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
          <a href="user-collection-schedule.php" class="nav-link-item">
            <span class="nav-left">
              <i class="bi bi-calendar3"></i>
              <span>Collection Schedule</span>
            </span>
          </a>
          <a href="Residents.php" class="nav-link-item">
            <span class="nav-left"><i class="bi bi-people"></i><span>Residents</span></span>
          </a>
          <a href="My_Household.php" class="nav-link-item active" aria-current="page">
            <span class="nav-left">
              <i class="bi bi-file-earmark-text"></i>
              <span>My Household</span>
            </span>
            <span class="nav-badge" id="sidebarDocBadge"><?php echo (int) $documentCount; ?></span>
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
      <section class="household-card-shell" aria-labelledby="householdHeading">

        <!-- Card Header + Edit Action Button -->
        <header class="header-action-row">
          <div class="page-title-group">
            <div class="title-icon-badge" aria-hidden="true">
              <i class="bi bi-house-door"></i>
            </div>
            <div>
              <h2 class="page-title" id="householdHeading"><?php echo htmlspecialchars($pageHeader["title"]); ?></h2>
              <p class="page-subtitle"><?php echo htmlspecialchars($pageHeader["subtitle"]); ?></p>
            </div>
          </div>

          <a href="#edit-household" class="btn-edit-docs">
            <i class="bi bi-pencil-fill text-warning"></i>
            <span>Edit My Info &amp; Docs</span>
          </a>
        </header>

        <!-- Inner Household Info & Attached Documents Card -->
        <div class="inner-profile-box">
          <div class="resident-profile-header">
            <img
              src="<?php echo h($residentPhoto); ?>"
              alt="<?php echo htmlspecialchars($resident["name"]); ?> profile photo"
              class="resident-avatar-lg"
            />
            <div>
              <div class="resident-name-row">
                <h3 class="resident-fullname"><?php echo htmlspecialchars($resident["name"]); ?></h3>
                <span class="purok-pill"><?php echo htmlspecialchars($resident["purok"]); ?></span>
              </div>
              <p class="household-number-line">
                Household Number: <strong><?php echo htmlspecialchars($resident["household_number"]); ?></strong>
              </p>
              <p class="contact-meta-line">
                <span><i class="bi bi-telephone-fill text-danger"></i> <?php echo htmlspecialchars($resident["phone"]); ?></span>
                <span>&bull;</span>
                <span><i class="bi bi-geo-alt-fill text-danger"></i> <?php echo htmlspecialchars($resident["address"]); ?></span>
              </p>
            </div>
          </div>

          <!-- Attached Verification Documents -->
          <div class="docs-header-bar">
            <h4 class="docs-section-title" id="docsHeading">
              MY ATTACHED VERIFICATION DOCUMENTS (<span id="docHeaderCount"><?php echo (int) $documentCount; ?></span>)
            </h4>
            <form method="post" action="My_Household.php" enctype="multipart/form-data" class="d-flex flex-wrap align-items-center gap-2">
              <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
              <input type="hidden" name="action" value="upload_document">
              <input type="hidden" name="return_to" value="My_Household.php">
              <input type="file" id="docFileInput" name="document_photo" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp" required>
              <button type="submit" class="btn btn-success btn-sm"><i class="bi bi-upload me-1"></i>Upload photo</button>
            </form>
          </div>
          <p class="small text-secondary">Upload a JPG, PNG, or WEBP image up to 5 MB. Photos are visible to your signed-in account.</p>
          <?php if (isset($_GET['uploaded'])): ?><div class="alert alert-success py-2" role="status">Your documentation photo was uploaded.</div><?php endif; ?>
          <?php foreach ($documentErrors as $documentError): ?><div class="alert alert-danger py-2" role="alert"><?php echo h($documentError); ?></div><?php endforeach; ?>

          <div class="doc-list" id="documentList">
            <?php foreach ($documents as $doc): ?>
              <div class="doc-item-row" data-doc-id="<?php echo (int) $doc['id']; ?>">
                <span class="doc-file-info">
                  <i class="bi bi-file-earmark-image text-secondary"></i>
                  <a href="resident-document.php?id=<?php echo (int) $doc['id']; ?>" target="_blank" rel="noopener"><?php echo h($doc['original_name']); ?></a>
                </span>
                <span class="small text-secondary"><?php echo h(date('M j, Y', strtotime($doc['created_at']))); ?></span>
              </div>
            <?php endforeach; ?>
            <?php if (!$documents): ?><p class="text-secondary mb-0">No documentation photos are attached to your account yet.</p><?php endif; ?>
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
