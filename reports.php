<?php
/**
 * CampusPulse: Departmental Notice Board System
 * SQL Analytics & Reports Tab (Department Counts, Most Viewed, Expired Archive & Audit Trigger Log)
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$user = require_role(['Admin', 'Faculty']);
$pdo  = get_db();

// 1. Department-wise Notice Count (GROUP BY + Aggregate CASE)
$deptSql = "SELECT
    d.dept_id,
    d.dept_name,
    COUNT(n.notice_id) AS total_notices,
    COALESCE(SUM(CASE WHEN n.expiry_date >= CURDATE() THEN 1 ELSE 0 END), 0) AS active_notices,
    COALESCE(SUM(CASE WHEN n.expiry_date < CURDATE() THEN 1 ELSE 0 END), 0) AS expired_notices,
    COALESCE(SUM(CASE WHEN n.is_pinned = 1 THEN 1 ELSE 0 END), 0) AS pinned_notices
FROM Departments d
LEFT JOIN Notices n ON d.dept_id = n.dept_id
GROUP BY d.dept_id, d.dept_name
ORDER BY total_notices DESC, d.dept_name ASC";
$deptStats = $pdo->query($deptSql)->fetchAll();

$maxDeptNotices = 1;
foreach ($deptStats as $ds) {
    if ((int) $ds['total_notices'] > $maxDeptNotices) {
        $maxDeptNotices = (int) $ds['total_notices'];
    }
}

// 2. Most Viewed Notices (Multi-table JOIN + COUNT + MAX)
$mostViewedSql = "SELECT
    n.notice_id,
    n.ref_no,
    n.title,
    d.dept_name,
    c.cat_name,
    n.publish_date,
    n.expiry_date,
    COUNT(v.view_id) AS total_views,
    MAX(v.viewed_at) AS last_viewed_at
FROM Notices n
INNER JOIN Departments d ON n.dept_id = d.dept_id
INNER JOIN Categories c ON n.cat_id = c.cat_id
LEFT JOIN Notice_Views v ON n.notice_id = v.notice_id
GROUP BY n.notice_id, n.ref_no, n.title, d.dept_name, c.cat_name, n.publish_date, n.expiry_date
ORDER BY total_views DESC, n.publish_date DESC
LIMIT 10";
$mostViewed = $pdo->query($mostViewedSql)->fetchAll();

// 3. Expired Notices Archive
$expiredSql = "SELECT
    n.notice_id,
    n.ref_no,
    n.title,
    n.description,
    d.dept_name,
    c.cat_name,
    u.name AS posted_by_name,
    n.publish_date,
    n.expiry_date,
    COUNT(v.view_id) AS total_views
FROM Notices n
INNER JOIN Departments d ON n.dept_id = d.dept_id
INNER JOIN Categories c ON n.cat_id = c.cat_id
INNER JOIN Users u ON n.posted_by = u.user_id
LEFT JOIN Notice_Views v ON n.notice_id = v.notice_id
WHERE n.expiry_date < CURDATE()
GROUP BY n.notice_id, n.ref_no, n.title, n.description, d.dept_name, c.cat_name, u.name, n.publish_date, n.expiry_date
ORDER BY n.expiry_date DESC";
$expiredNotices = $pdo->query($expiredSql)->fetchAll();

// 4. Notice_Audit Table (Populated automatically by AFTER UPDATE trigger trg_audit_notice)
$auditSql = "SELECT
    audit_id,
    notice_id,
    ref_no,
    old_title,
    new_title,
    old_expiry_date,
    new_expiry_date,
    old_is_pinned,
    new_is_pinned,
    action_type,
    changed_at
FROM Notice_Audit
ORDER BY changed_at DESC, audit_id DESC
LIMIT 15";
$auditLogs = $pdo->query($auditSql)->fetchAll();

$activePage = 'reports';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports &amp; SQL Analytics - <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php require __DIR__ . '/includes/navbar.php'; ?>

<main class="container-fluid px-3 px-lg-4 py-4">
    <!-- Admin/Faculty Sub-header & Tab Navigation -->
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h1 class="h4 fw-bold mb-0" style="color:#162B4D;">
                <i class="bi bi-bar-chart-line me-2"></i>SQL Analytics &amp; Notice Reports
            </h1>
            <div class="small text-secondary">
                Aggregate SQL queries, readership analytics, expired archive, and <code>trg_audit_notice</code> audit log
            </div>
        </div>
        <ul class="nav nav-tabs border-bottom-0">
            <li class="nav-item">
                <a class="nav-link text-secondary" href="manage.php">
                    <i class="bi bi-pencil-square me-1"></i>Manage Notices
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link active fw-semibold" style="color:#162B4D;border-color:#DEE2E6 #DEE2E6 #FFFFFF;" href="reports.php">
                    <i class="bi bi-bar-chart-line me-1"></i>Reports &amp; Analytics
                </a>
            </li>
        </ul>
    </div>

    <div class="row g-4 mb-4">
        <!-- Report 1: Department-wise Notice Count -->
        <div class="col-lg-5">
            <div class="cp-card h-100">
                <div class="cp-card-header d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-building me-1"></i>Department-Wise Notice Distribution</span>
                    <span class="badge bg-light text-secondary border">GROUP BY</span>
                </div>
                <div class="table-responsive">
                    <table class="table cp-table align-middle">
                        <thead>
                            <tr>
                                <th>Department</th>
                                <th class="text-center">Active</th>
                                <th class="text-center">Expired</th>
                                <th class="text-center">Pinned</th>
                                <th class="text-end">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($deptStats as $ds): ?>
                                <?php $pct = (int) round(((int) $ds['total_notices'] / $maxDeptNotices) * 100); ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold small text-dark mb-1"><?= e($ds['dept_name']) ?></div>
                                        <div class="cp-progress">
                                            <div class="cp-progress-bar" style="width:<?= $pct ?>%;"></div>
                                        </div>
                                    </td>
                                    <td class="text-center small fw-semibold text-success"><?= (int) $ds['active_notices'] ?></td>
                                    <td class="text-center small text-secondary"><?= (int) $ds['expired_notices'] ?></td>
                                    <td class="text-center small text-warning-emphasis"><?= (int) $ds['pinned_notices'] ?></td>
                                    <td class="text-end fw-bold" style="color:#162B4D;"><?= (int) $ds['total_notices'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="p-2 border-top bg-light">
                    <details class="small">
                        <summary class="text-secondary fw-semibold" style="cursor:pointer;">
                            <i class="bi bi-code-square me-1"></i>Inspect SQL Query
                        </summary>
                        <pre class="mb-0 mt-2 p-2 bg-white border rounded-1 small" style="font-size:0.74rem;"><?= e($deptSql) ?></pre>
                    </details>
                </div>
            </div>
        </div>

        <!-- Report 2: Most Viewed Notices -->
        <div class="col-lg-7">
            <div class="cp-card h-100">
                <div class="cp-card-header d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-eye me-1"></i>Most Viewed Notices (Readership Ranking)</span>
                    <span class="badge bg-light text-secondary border">JOIN + COUNT</span>
                </div>
                <div class="table-responsive">
                    <table class="table cp-table align-middle">
                        <thead>
                            <tr>
                                <th style="width:45px;">#</th>
                                <th>Ref. No. &amp; Notice Title</th>
                                <th>Department</th>
                                <th class="text-center">Views</th>
                                <th class="text-end">Last Viewed</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($mostViewed)): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-4 text-secondary">No notice view data recorded yet.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($mostViewed as $idx => $mv): ?>
                                    <tr>
                                        <td class="fw-bold text-secondary small"><?= $idx + 1 ?></td>
                                        <td>
                                            <span class="cp-ref-code"><?= e($mv['ref_no']) ?></span>
                                            <div class="small fw-semibold text-dark mt-1"><?= e($mv['title']) ?></div>
                                        </td>
                                        <td><span class="badge cp-badge-dept"><?= e($mv['dept_name']) ?></span></td>
                                        <td class="text-center">
                                            <span class="badge bg-light text-dark border fw-bold">
                                                <?= (int) $mv['total_views'] ?>
                                            </span>
                                        </td>
                                        <td class="text-end small text-secondary text-nowrap">
                                            <?= $mv['last_viewed_at'] ? e(date('d M Y, H:i', strtotime($mv['last_viewed_at']))) : 'No views yet' ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="p-2 border-top bg-light">
                    <details class="small">
                        <summary class="text-secondary fw-semibold" style="cursor:pointer;">
                            <i class="bi bi-code-square me-1"></i>Inspect SQL Query
                        </summary>
                        <pre class="mb-0 mt-2 p-2 bg-white border rounded-1 small" style="font-size:0.74rem;"><?= e($mostViewedSql) ?></pre>
                    </details>
                </div>
            </div>
        </div>
    </div>

    <!-- Report 3: Expired Notices Archive -->
    <div class="cp-card mb-4">
        <div class="cp-card-header d-flex align-items-center justify-content-between">
            <span><i class="bi bi-archive me-1"></i>Expired Notices Archive (<?= count($expiredNotices) ?>)</span>
            <span class="badge bg-light text-secondary border">expiry_date &lt; CURDATE()</span>
        </div>
        <div class="table-responsive">
            <table class="table cp-table align-middle">
                <thead>
                    <tr>
                        <th style="width:160px;">Ref. No.</th>
                        <th>Archived Circular Title</th>
                        <th>Department</th>
                        <th>Category</th>
                        <th>Issued / Expired On</th>
                        <th class="text-center">Total Views</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($expiredNotices)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-4 text-secondary">No expired notices in the archive.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($expiredNotices as $exp): ?>
                            <tr>
                                <td><span class="cp-ref-code"><?= e($exp['ref_no']) ?></span></td>
                                <td>
                                    <div class="fw-semibold text-dark small"><?= e($exp['title']) ?></div>
                                    <div class="text-muted" style="font-size:0.75rem;">
                                        Issued by <?= e($exp['posted_by_name']) ?>
                                    </div>
                                </td>
                                <td><span class="badge cp-badge-dept"><?= e($exp['dept_name']) ?></span></td>
                                <td><span class="badge cp-badge-cat"><?= e($exp['cat_name']) ?></span></td>
                                <td class="small text-nowrap">
                                    <div>Issued: <?= e(format_academic_date($exp['publish_date'])) ?></div>
                                    <div class="text-danger fw-medium">Expired: <?= e(format_academic_date($exp['expiry_date'])) ?></div>
                                </td>
                                <td class="text-center small fw-semibold"><?= (int) $exp['total_views'] ?></td>
                                <td class="text-end">
                                    <a href="manage.php?edit=<?= (int) $exp['notice_id'] ?>" class="btn btn-sm btn-outline-navy">
                                        <i class="bi bi-calendar-plus me-1"></i>Extend / Edit
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="p-2 border-top bg-light">
            <details class="small">
                <summary class="text-secondary fw-semibold" style="cursor:pointer;">
                    <i class="bi bi-code-square me-1"></i>Inspect SQL Query
                </summary>
                <pre class="mb-0 mt-2 p-2 bg-white border rounded-1 small" style="font-size:0.74rem;"><?= e($expiredSql) ?></pre>
            </details>
        </div>
    </div>

    <!-- Report 4: Trigger Audit Trail (Notice_Audit) -->
    <div class="cp-card">
        <div class="cp-card-header d-flex align-items-center justify-content-between">
            <span><i class="bi bi-clock-history me-1"></i>Notice Modification Audit Log (<code>Notice_Audit</code>)</span>
            <span class="badge bg-light text-secondary border">Trigger: trg_audit_notice</span>
        </div>
        <div class="table-responsive">
            <table class="table cp-table align-middle">
                <thead>
                    <tr>
                        <th>Audit ID</th>
                        <th>Ref. No.</th>
                        <th>Title Change (Old &rarr; New)</th>
                        <th>Expiry Change (Old &rarr; New)</th>
                        <th class="text-center">Pinned</th>
                        <th class="text-end">Logged At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($auditLogs)): ?>
                        <tr>
                            <td colspan="6" class="text-center py-4 text-secondary">
                                No notice updates logged yet. Edit any notice in Manage Notices to fire <code>trg_audit_notice</code>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($auditLogs as $log): ?>
                            <tr class="small">
                                <td class="fw-semibold text-secondary">#<?= (int) $log['audit_id'] ?></td>
                                <td><span class="cp-ref-code"><?= e($log['ref_no']) ?></span></td>
                                <td>
                                    <?php if ($log['old_title'] === $log['new_title']): ?>
                                        <span class="text-muted">Unchanged:</span> <?= e($log['new_title']) ?>
                                    <?php else: ?>
                                        <div class="text-danger text-decoration-line-through"><?= e($log['old_title']) ?></div>
                                        <div class="text-success fw-medium"><?= e($log['new_title']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap">
                                    <?php if ($log['old_expiry_date'] === $log['new_expiry_date']): ?>
                                        <span class="text-muted">Unchanged (<?= e(format_academic_date($log['new_expiry_date'])) ?>)</span>
                                    <?php else: ?>
                                        <span class="text-secondary"><?= e(format_academic_date($log['old_expiry_date'])) ?></span>
                                        <i class="bi bi-arrow-right mx-1"></i>
                                        <strong class="text-dark"><?= e(format_academic_date($log['new_expiry_date'])) ?></strong>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?= (int) $log['old_is_pinned'] ?> &rarr; <?= (int) $log['new_is_pinned'] ?>
                                </td>
                                <td class="text-end text-secondary text-nowrap">
                                    <?= e(date('d M Y, H:i:s', strtotime($log['changed_at']))) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
