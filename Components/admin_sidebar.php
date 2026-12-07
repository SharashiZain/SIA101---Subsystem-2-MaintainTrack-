<?php
require_once __DIR__ . '/../includes/admin_access.php';
/* ------------------------------------------------------------
   ADMIN SIDEBAR
   ------------------------------------------------------------ */
?>
<link rel="stylesheet" href="<?= e(appAssetUrl('assets/css/Sidebar.css')) ?>">

<aside class="role-sidebar" id="role-sidebar" data-layout-role="admin" aria-label="Admin navigation">
    <a class="sidebar-brand" href="<?= e(rolePageUrl('admin', 'Dashboard.php')) ?>">
        <span class="sidebar-brand-mark" aria-hidden="true">
            <img src="<?= e(appUrl('assets/images/Logo.png')) ?>" alt="MaintainTrack">
        </span>
        <span>MaintainTrack</span>
    </a>

    <nav class="sidebar-menu" aria-label="Main navigation">
        <?php
        /* Basic admins do not see super-admin-only modules. Pages enforce this too (mtRequireSuperAdmin). */
        $superOnlyPages = ['Users.php', 'Registry.php', 'Analytics.php'];
        $visibleItems = mtIsSuperAdmin() ? $menuItems : array_values(array_filter(
            $menuItems,
            static fn($i) => !in_array($i['href'] ?? '', $superOnlyPages, true)
        ));
        ?>
        <?php foreach ($visibleItems as $item): ?>
            <a class="menu-item" href="<?= e(roleNavigationUrl('admin', $item['href'])) ?>" data-page="<?= e($item['href']) ?>">
                <span class="menu-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24"><?= $item['icon'] ?></svg>
                    <?php if (($item['indicator'] ?? '') === 'dot'): ?><span class="notification-dot" data-notif-dot hidden></span><?php endif; ?>
                </span>
                <span><?= htmlspecialchars($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php renderSidebarRetractToggle(); ?>

    <div class="sidebar-account">
        <button class="sidebar-user" type="button" id="sidebarUserTrigger" aria-expanded="false" aria-controls="sidebarUserMenu">
            <span class="profile-avatar"><?= htmlspecialchars($userInitials) ?></span>
            <span class="profile-summary">
                <strong><?= htmlspecialchars($userName) ?></strong>
                <small><?= htmlspecialchars($userHandle) ?></small>
            </span>
            <span class="sidebar-user-chevron" aria-hidden="true">▾</span>
        </button>
        <?php renderRoleProfileMenu('admin', 'sidebar'); ?>
    </div>
</aside>

<script src="<?= e(appAssetUrl('assets/js/RoleNavigation.js')) ?>"></script>