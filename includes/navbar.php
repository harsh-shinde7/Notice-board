<?php
/**
 * Shared Academic Navy Top Navigation Bar
 * Requires $user (current_user()) and $activePage ('dashboard' | 'manage' | 'reports').
 */
$isStaff = in_array($user['role'] ?? '', ['Admin', 'Faculty'], true);
?>
<nav class="navbar navbar-expand-lg cp-navbar sticky-top no-print">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand d-flex align-items-center gap-2" href="dashboard.php">
            <i class="bi bi-building-check fs-5"></i>
            <span>
                <?= e(APP_NAME) ?>
                <span class="fw-normal opacity-75 d-none d-sm-inline" style="font-size:0.82rem;">
                    | <?= e(INSTITUTE_SHORT) ?> Academic Portal
                </span>
            </span>
        </a>

        <button class="navbar-toggler border-secondary text-white" type="button" data-bs-toggle="collapse" data-bs-target="#cpNavbarMenu" aria-controls="cpNavbarMenu" aria-expanded="false" aria-label="Toggle navigation">
            <i class="bi bi-list fs-4"></i>
        </button>

        <div class="collapse navbar-collapse" id="cpNavbarMenu">
            <ul class="navbar-nav me-auto ms-lg-3 gap-1">
                <li class="nav-item">
                    <a class="nav-link <?= ($activePage ?? '') === 'dashboard' ? 'active' : '' ?>" href="dashboard.php">
                        <i class="bi bi-megaphone me-1"></i>Notice Board
                    </a>
                </li>
                <?php if ($isStaff): ?>
                    <li class="nav-item">
                        <a class="nav-link <?= ($activePage ?? '') === 'manage' ? 'active' : '' ?>" href="manage.php">
                            <i class="bi bi-pencil-square me-1"></i>Manage Notices
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= ($activePage ?? '') === 'reports' ? 'active' : '' ?>" href="reports.php">
                            <i class="bi bi-bar-chart-line me-1"></i>Reports &amp; Analytics
                        </a>
                    </li>
                <?php endif; ?>
            </ul>

            <div class="d-flex align-items-center gap-3 mt-2 mt-lg-0">
                <div class="text-white text-end lh-sm">
                    <div class="fw-semibold" style="font-size:0.84rem;">
                        <i class="bi bi-person-badge me-1"></i><?= e($user['name']) ?>
                    </div>
                    <div class="opacity-75" style="font-size:0.74rem;">
                        <?= e($user['role']) ?> &middot; <?= e($user['enroll_no']) ?>
                        <?php if (!empty($user['dept_name'])): ?>
                            &middot; <?= e($user['dept_name']) ?>
                        <?php endif; ?>
                    </div>
                </div>
                <a href="logout.php" class="btn btn-sm btn-outline-light" title="Sign Out / Switch Role">
                    <i class="bi bi-box-arrow-right me-1"></i>Logout
                </a>
            </div>
        </div>
    </div>
</nav>
