<?php
$adminSidebarAccount = current_account() ?? [];
$adminSidebarName = trim((string) ($adminSidebarAccount['full_name'] ?? 'Administrator'));
$adminSidebarNameParts = preg_split('/\s+/', $adminSidebarName, -1, PREG_SPLIT_NO_EMPTY);
$adminSidebarInitials = strtoupper(
    substr($adminSidebarNameParts[0] ?? 'A', 0, 1)
    . substr($adminSidebarNameParts[count($adminSidebarNameParts) - 1] ?? '', 0, 1)
);
$adminSidebarItems = [
    ['page' => 'dashboard', 'href' => 'Admin_Overview.php', 'icon' => 'bi-speedometer2', 'label' => 'Dashboard Overview'],
    ['page' => 'collection-schedule', 'href' => 'Collection_Schedule.php', 'icon' => 'bi-calendar3', 'label' => 'Collection Schedules'],
    ['page' => 'reports', 'href' => 'report.php', 'icon' => 'bi-clipboard-data', 'label' => 'Waste Weigh-In Logs'],
    ['page' => 'residents', 'href' => 'Resident_Registry.php', 'icon' => 'bi-people', 'label' => 'Resident Registry'],
    ['page' => 'database-backup', 'href' => 'Database_Backup.php', 'icon' => 'bi-database-lock', 'label' => 'Database Backup & Restore'],
    ['page' => 'profile', 'href' => 'profile.php', 'icon' => 'bi-person', 'label' => 'Admin Profile'],
];
?>
<aside class="admin-shared-sidebar">
    <div>
        <img class="admin-shared-brand-logo" src="../asset/Logo.png" alt="Barangay Lobogon Seal">
        <h2 class="admin-shared-brand-title">Barangay Lobogon</h2>
        <p class="admin-shared-brand-subtitle">Waste collection management</p>

        <nav aria-label="Main Navigation">
            <?php foreach ($adminSidebarItems as $item): ?>
                <a class="admin-shared-nav-link<?php echo ($adminSidebarActive ?? '') === $item['page'] ? ' active' : ''; ?>"
                   href="<?php echo h($item['href']); ?>"
                   <?php echo ($adminSidebarActive ?? '') === $item['page'] ? 'aria-current="page"' : ''; ?>>
                    <i class="bi <?php echo h($item['icon']); ?>" aria-hidden="true"></i>
                    <span><?php echo h($item['label']); ?></span>
                </a>
            <?php endforeach; ?>
            <a class="admin-shared-nav-link" href="login.php?logout=1">
                <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                <span>Log Out</span>
            </a>
        </nav>
    </div>

    <div class="admin-shared-profile">
        <div class="d-flex align-items-center gap-2">
            <span class="admin-shared-avatar"><?php echo h($adminSidebarInitials); ?></span>
            <div>
                <div class="admin-shared-profile-name"><?php echo h($adminSidebarName); ?></div>
                <div class="admin-shared-profile-role">Barangay administrator</div>
            </div>
        </div>
        <p class="admin-shared-profile-note mb-0">Manage collections, residents, and reports.</p>
    </div>
</aside>
