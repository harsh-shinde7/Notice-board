<?php
/**
 * CampusPulse: Departmental Notice Board System
 * Admin / Faculty Notice Management Panel (Calls sp_add_notice + Triggers trg_audit_notice)
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$user = require_role(['Admin', 'Faculty']);
$pdo  = get_db();

$departments = $pdo->query('SELECT dept_id, dept_name FROM Departments ORDER BY dept_name ASC')->fetchAll();
$categories  = $pdo->query('SELECT cat_id, cat_name FROM Categories ORDER BY cat_name ASC')->fetchAll();

$flashSuccess = '';
$flashError   = '';

// Form defaults
$formData = [
    'notice_id'    => 0,
    'ref_no'       => '',
    'title'        => '',
    'dept_id'      => (int) $user['dept_id'],
    'cat_id'       => 1,
    'publish_date' => date('Y-m-d'),
    'expiry_date'  => date('Y-m-d', strtotime('+10 days')),
    'is_pinned'    => 0,
    'description'  => '',
];
$isEditMode = false;

// Check if editing an existing notice via GET ?edit=ID
$editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT);
if ($editId && $editId > 0 && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare('SELECT * FROM Notices WHERE notice_id = :nid LIMIT 1');
    $stmt->execute([':nid' => $editId]);
    $existing = $stmt->fetch();
    if ($existing) {
        if ($user['role'] !== 'Admin' && (int) $existing['posted_by'] !== $user['user_id']) {
            $flashError = 'Faculty members can only edit notices they have published. Contact Admin for other departmental notices.';
        } else {
            $isEditMode = true;
            $formData = [
                'notice_id'    => (int) $existing['notice_id'],
                'ref_no'       => $existing['ref_no'],
                'title'        => $existing['title'],
                'dept_id'      => (int) $existing['dept_id'],
                'cat_id'       => (int) $existing['cat_id'],
                'publish_date' => $existing['publish_date'],
                'expiry_date'  => $existing['expiry_date'],
                'is_pinned'    => (int) $existing['is_pinned'],
                'description'  => $existing['description'],
            ];
        }
    } else {
        $flashError = 'Requested notice was not found.';
    }
}

// Handle POST Actions: create | update | delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $flashError = 'Security token verification failed. Please reload and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'delete') {
            $delId = filter_input(INPUT_POST, 'notice_id', FILTER_VALIDATE_INT);
            if (!$delId || $delId <= 0) {
                $flashError = 'Invalid notice ID specified for deletion.';
            } else {
                $stmt = $pdo->prepare('SELECT notice_id, ref_no, posted_by FROM Notices WHERE notice_id = :nid LIMIT 1');
                $stmt->execute([':nid' => $delId]);
                $target = $stmt->fetch();

                if (!$target) {
                    $flashError = 'Notice no longer exists.';
                } elseif ($user['role'] !== 'Admin' && (int) $target['posted_by'] !== $user['user_id']) {
                    $flashError = 'Permission denied: Faculty members can only delete their own notices.';
                } else {
                    $delStmt = $pdo->prepare('DELETE FROM Notices WHERE notice_id = :nid');
                    $delStmt->execute([':nid' => $delId]);
                    $flashSuccess = 'Notice ' . $target['ref_no'] . ' has been permanently deleted.';
                }
            }
        } elseif ($action === 'create' || $action === 'update') {
            $noticeId    = (int) ($_POST['notice_id'] ?? 0);
            $refNo       = trim((string) ($_POST['ref_no'] ?? ''));
            $title       = trim((string) ($_POST['title'] ?? ''));
            $deptId      = (int) ($_POST['dept_id'] ?? 0);
            $catId       = (int) ($_POST['cat_id'] ?? 0);
            $publishDate = trim((string) ($_POST['publish_date'] ?? ''));
            $expiryDate  = trim((string) ($_POST['expiry_date'] ?? ''));
            $isPinned    = isset($_POST['is_pinned']) ? 1 : 0;
            $description = trim((string) ($_POST['description'] ?? ''));

            $formData = [
                'notice_id'    => $noticeId,
                'ref_no'       => $refNo,
                'title'        => $title,
                'dept_id'      => $deptId,
                'cat_id'       => $catId,
                'publish_date' => $publishDate,
                'expiry_date'  => $expiryDate,
                'is_pinned'    => $isPinned,
                'description'  => $description,
            ];

            if ($action === 'create') {
                try {
                    // Invoke MySQL Stored Procedure sp_add_notice
                    $spStmt = $pdo->prepare(
                        'CALL sp_add_notice(:ref_no, :title, :description, :posted_by, :dept_id, :cat_id, :publish_date, :expiry_date, :is_pinned)'
                    );
                    $spStmt->execute([
                        ':ref_no'       => $refNo,
                        ':title'        => $title,
                        ':description'  => $description,
                        ':posted_by'    => $user['user_id'],
                        ':dept_id'      => $deptId,
                        ':cat_id'       => $catId,
                        ':publish_date' => $publishDate !== '' ? $publishDate : null,
                        ':expiry_date'  => $expiryDate !== '' ? $expiryDate : null,
                        ':is_pinned'    => $isPinned,
                    ]);
                    $spResult = $spStmt->fetch();
                    $spStmt->closeCursor();

                    $newId = $spResult['new_notice_id'] ?? '';
                    $flashSuccess = 'Notice ' . $refNo . ' published via Stored Procedure sp_add_notice (ID #' . $newId . ').';

                    // Reset form after successful publish
                    $formData = [
                        'notice_id'    => 0,
                        'ref_no'       => '',
                        'title'        => '',
                        'dept_id'      => (int) $user['dept_id'],
                        'cat_id'       => 1,
                        'publish_date' => date('Y-m-d'),
                        'expiry_date'  => date('Y-m-d', strtotime('+10 days')),
                        'is_pinned'    => 0,
                        'description'  => '',
                    ];
                } catch (PDOException $ex) {
                    $flashError = 'Stored Procedure Validation Error: ' . ($ex->errorInfo[2] ?? $ex->getMessage());
                }
            } else {
                // Update existing notice (automatically fires trg_audit_notice trigger)
                $isEditMode = true;
                $checkStmt = $pdo->prepare('SELECT notice_id, posted_by FROM Notices WHERE notice_id = :nid LIMIT 1');
                $checkStmt->execute([':nid' => $noticeId]);
                $existing = $checkStmt->fetch();

                if (!$existing) {
                    $flashError = 'Notice not found for update.';
                } elseif ($user['role'] !== 'Admin' && (int) $existing['posted_by'] !== $user['user_id']) {
                    $flashError = 'Permission denied: Faculty members can only update their own notices.';
                } elseif ($refNo === '' || $title === '' || $description === '') {
                    $flashError = 'Reference Number, Title, and Description are required.';
                } elseif ($expiryDate < $publishDate) {
                    $flashError = 'Expiry date cannot be earlier than publish date.';
                } else {
                    try {
                        $updStmt = $pdo->prepare(
                            'UPDATE Notices
                             SET ref_no = :ref_no,
                                 title = :title,
                                 description = :description,
                                 dept_id = :dept_id,
                                 cat_id = :cat_id,
                                 publish_date = :publish_date,
                                 expiry_date = :expiry_date,
                                 is_pinned = :is_pinned
                             WHERE notice_id = :nid'
                        );
                        $updStmt->execute([
                            ':ref_no'       => $refNo,
                            ':title'        => $title,
                            ':description'  => $description,
                            ':dept_id'      => $deptId,
                            ':cat_id'       => $catId,
                            ':publish_date' => $publishDate,
                            ':expiry_date'  => $expiryDate,
                            ':is_pinned'    => $isPinned,
                            ':nid'          => $noticeId,
                        ]);

                        $flashSuccess = 'Notice ' . $refNo . ' updated successfully. Change logged in Notice_Audit by trigger trg_audit_notice.';
                        $isEditMode = false;
                        $formData = [
                            'notice_id'    => 0,
                            'ref_no'       => '',
                            'title'        => '',
                            'dept_id'      => (int) $user['dept_id'],
                            'cat_id'       => 1,
                            'publish_date' => date('Y-m-d'),
                            'expiry_date'  => date('Y-m-d', strtotime('+10 days')),
                            'is_pinned'    => 0,
                            'description'  => '',
                        ];
                    } catch (PDOException $ex) {
                        $flashError = 'Unable to update notice: ' . ($ex->errorInfo[2] ?? $ex->getMessage());
                    }
                }
            }
        }
    }
}

// Fetch all notices (both active & expired) for management table
$allNotices = $pdo->query(
    'SELECT
        n.notice_id,
        n.ref_no,
        n.title,
        n.posted_by,
        u.name AS posted_by_name,
        u.role AS posted_by_role,
        d.dept_name,
        c.cat_name,
        n.publish_date,
        n.expiry_date,
        n.is_pinned,
        (n.expiry_date >= CURDATE()) AS is_active,
        COUNT(v.view_id) AS view_count
     FROM Notices n
     INNER JOIN Departments d ON n.dept_id = d.dept_id
     INNER JOIN Categories c ON n.cat_id = c.cat_id
     INNER JOIN Users u ON n.posted_by = u.user_id
     LEFT JOIN Notice_Views v ON n.notice_id = v.notice_id
     GROUP BY n.notice_id, n.ref_no, n.title, n.posted_by, u.name, u.role, d.dept_name, c.cat_name, n.publish_date, n.expiry_date, n.is_pinned
     ORDER BY n.publish_date DESC, n.notice_id DESC'
)->fetchAll();

$activePage = 'manage';
$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Notices - <?= e(APP_NAME) ?></title>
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
                <i class="bi bi-sliders me-2"></i><?= e($user['role']) ?> Control Panel
            </h1>
            <div class="small text-secondary">
                Publish circulars via <code>sp_add_notice</code> &middot; Updates automatically trigger <code>trg_audit_notice</code>
            </div>
        </div>
        <ul class="nav nav-tabs border-bottom-0">
            <li class="nav-item">
                <a class="nav-link active fw-semibold" style="color:#162B4D;border-color:#DEE2E6 #DEE2E6 #FFFFFF;" href="manage.php">
                    <i class="bi bi-pencil-square me-1"></i>Manage Notices
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link text-secondary" href="reports.php">
                    <i class="bi bi-bar-chart-line me-1"></i>Reports &amp; Analytics
                </a>
            </li>
        </ul>
    </div>

    <?php if ($flashSuccess !== ''): ?>
        <div class="alert alert-success py-2 px-3 small d-flex align-items-center gap-2">
            <i class="bi bi-check-circle-fill"></i>
            <span><?= e($flashSuccess) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($flashError !== ''): ?>
        <div class="alert alert-danger py-2 px-3 small d-flex align-items-center gap-2">
            <i class="bi bi-exclamation-octagon-fill"></i>
            <span><?= e($flashError) ?></span>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Publish / Edit Form -->
        <div class="col-lg-5">
            <div class="cp-card">
                <div class="cp-card-header d-flex align-items-center justify-content-between">
                    <span>
                        <i class="bi <?= $isEditMode ? 'bi-pencil' : 'bi-plus-square' ?> me-1"></i>
                        <?= $isEditMode ? 'Edit Notice (' . e($formData['ref_no']) . ')' : 'Publish New Circular' ?>
                    </span>
                    <?php if ($isEditMode): ?>
                        <a href="manage.php" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:0.75rem;">
                            Cancel Edit
                        </a>
                    <?php endif; ?>
                </div>

                <div class="p-3">
                    <form method="POST" action="manage.php">
                        <input type="hidden" name="csrf_token" value="<?= e($token) ?>">
                        <input type="hidden" name="action" value="<?= $isEditMode ? 'update' : 'create' ?>">
                        <input type="hidden" name="notice_id" value="<?= (int) $formData['notice_id'] ?>">

                        <div class="row g-2 mb-2">
                            <div class="col-sm-6">
                                <label for="ref_no" class="form-label small fw-semibold text-secondary mb-1">
                                    Official Reference No. *
                                </label>
                                <input
                                    type="text"
                                    class="form-control form-control-sm font-monospace"
                                    id="ref_no"
                                    name="ref_no"
                                    value="<?= e($formData['ref_no']) ?>"
                                    placeholder="e.g. AITR/CSE/2026/118"
                                    maxlength="50"
                                    required
                                >
                            </div>
                            <div class="col-sm-6">
                                <label for="dept_id" class="form-label small fw-semibold text-secondary mb-1">
                                    Issuing Department *
                                </label>
                                <select class="form-select form-select-sm" id="dept_id" name="dept_id" required>
                                    <?php foreach ($departments as $dept): ?>
                                        <option value="<?= (int) $dept['dept_id'] ?>" <?= (int) $formData['dept_id'] === (int) $dept['dept_id'] ? 'selected' : '' ?>>
                                            <?= e($dept['dept_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="mb-2">
                            <label for="title" class="form-label small fw-semibold text-secondary mb-1">
                                Circular Subject / Title *
                            </label>
                            <input
                                type="text"
                                class="form-control form-control-sm"
                                id="title"
                                name="title"
                                value="<?= e($formData['title']) ?>"
                                placeholder="Concise academic notice subject"
                                maxlength="200"
                                required
                            >
                        </div>

                        <div class="row g-2 mb-2">
                            <div class="col-sm-4">
                                <label for="cat_id" class="form-label small fw-semibold text-secondary mb-1">
                                    Category *
                                </label>
                                <select class="form-select form-select-sm" id="cat_id" name="cat_id" required>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?= (int) $cat['cat_id'] ?>" <?= (int) $formData['cat_id'] === (int) $cat['cat_id'] ? 'selected' : '' ?>>
                                            <?= e($cat['cat_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-4">
                                <label for="publish_date" class="form-label small fw-semibold text-secondary mb-1">
                                    Publish Date *
                                </label>
                                <input
                                    type="date"
                                    class="form-control form-control-sm"
                                    id="publish_date"
                                    name="publish_date"
                                    value="<?= e($formData['publish_date']) ?>"
                                    required
                                >
                            </div>
                            <div class="col-sm-4">
                                <label for="expiry_date" class="form-label small fw-semibold text-secondary mb-1">
                                    Expiry Date *
                                </label>
                                <input
                                    type="date"
                                    class="form-control form-control-sm"
                                    id="expiry_date"
                                    name="expiry_date"
                                    value="<?= e($formData['expiry_date']) ?>"
                                    required
                                >
                            </div>
                        </div>

                        <div class="mb-2">
                            <label for="description" class="form-label small fw-semibold text-secondary mb-1">
                                Circular Body / Instructions *
                            </label>
                            <textarea
                                class="form-control form-control-sm"
                                id="description"
                                name="description"
                                rows="5"
                                placeholder="Enter complete official circular text, venue, deadlines, and instructions..."
                                required
                            ><?= e($formData['description']) ?></textarea>
                        </div>

                        <div class="form-check mb-3">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                id="is_pinned"
                                name="is_pinned"
                                value="1"
                                <?= (int) $formData['is_pinned'] === 1 ? 'checked' : '' ?>
                            >
                            <label class="form-check-label small fw-semibold text-dark" for="is_pinned">
                                <i class="bi bi-pin-angle me-1"></i>Pin this notice to the top of the Notice Board
                            </label>
                        </div>

                        <button type="submit" class="btn btn-navy btn-sm w-100 py-2">
                            <i class="bi <?= $isEditMode ? 'bi-save' : 'bi-send-check' ?> me-1"></i>
                            <?= $isEditMode ? 'Save Changes (Triggers trg_audit_notice)' : 'Publish Notice (Calls sp_add_notice)' ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Existing Notices Directory -->
        <div class="col-lg-7">
            <div class="cp-card">
                <div class="cp-card-header d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-table me-1"></i>Published &amp; Archived Notices (<?= count($allNotices) ?>)</span>
                    <span class="small fw-normal text-secondary">
                        <?php if ($user['role'] === 'Faculty'): ?>
                            You can edit/delete notices issued by you
                        <?php else: ?>
                            Admin: Full edit/delete access across all departments
                        <?php endif; ?>
                    </span>
                </div>

                <div class="table-responsive">
                    <table class="table cp-table align-middle">
                        <thead>
                            <tr>
                                <th>Ref. No. &amp; Title</th>
                                <th>Dept / Author</th>
                                <th>Validity</th>
                                <th class="text-center">Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allNotices as $row): ?>
                                <?php
                                    $nid = (int) $row['notice_id'];
                                    $canModify = ($user['role'] === 'Admin' || (int) $row['posted_by'] === $user['user_id']);
                                    $isActive = ((int) $row['is_active'] === 1);
                                ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-1 flex-wrap mb-1">
                                            <span class="cp-ref-code"><?= e($row['ref_no']) ?></span>
                                            <?php if ((int) $row['is_pinned'] === 1): ?>
                                                <span class="cp-badge-pinned">PINNED</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="fw-semibold text-dark small"><?= e($row['title']) ?></div>
                                    </td>
                                    <td class="small">
                                        <div class="fw-medium"><?= e($row['dept_name']) ?></div>
                                        <div class="text-muted" style="font-size:0.75rem;">
                                            <?= e($row['posted_by_name']) ?>
                                        </div>
                                    </td>
                                    <td class="small text-nowrap">
                                        <div><?= e(format_academic_date($row['publish_date'])) ?></div>
                                        <div class="text-muted">to <?= e(format_academic_date($row['expiry_date'])) ?></div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($isActive): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Expired</span>
                                        <?php endif; ?>
                                        <div class="text-muted mt-1" style="font-size:0.72rem;">
                                            <i class="bi bi-eye me-1"></i><?= (int) $row['view_count'] ?>
                                        </div>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <?php if ($canModify): ?>
                                            <a href="manage.php?edit=<?= $nid ?>" class="btn btn-sm btn-outline-navy me-1" title="Edit Notice">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <form method="POST" action="manage.php" class="d-inline" onsubmit="return confirm('Delete notice <?= e($row['ref_no']) ?> permanently?');">
                                                <input type="hidden" name="csrf_token" value="<?= e($token) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="notice_id" value="<?= $nid ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Notice">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="badge bg-light text-secondary border" title="Published by another faculty/admin">
                                                <i class="bi bi-lock"></i> Read-Only
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
