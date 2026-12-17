<?php
/**
 * CampusPulse: Departmental Notice Board System
 * Main Notice Board (Uses SQL View v_active_notices + Notice_Views tracking)
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$user = require_login();
$pdo  = get_db();

// ----------------------------------------------------------------------------
// AJAX Endpoint: Record a view in Notice_Views when circular modal is opened
// ----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_view') {
    header('Content-Type: application/json; charset=UTF-8');

    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
        exit;
    }

    $noticeId = filter_input(INPUT_POST, 'notice_id', FILTER_VALIDATE_INT);
    if (!$noticeId || $noticeId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid notice ID']);
        exit;
    }

    try {
        $checkStmt = $pdo->prepare('SELECT notice_id FROM Notices WHERE notice_id = :nid LIMIT 1');
        $checkStmt->execute([':nid' => $noticeId]);
        if (!$checkStmt->fetch()) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Notice not found']);
            exit;
        }

        $viewStmt = $pdo->prepare(
            'INSERT INTO Notice_Views (notice_id, user_id, viewed_at)
             VALUES (:nid, :uid, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE viewed_at = CURRENT_TIMESTAMP'
        );
        $viewStmt->execute([
            ':nid' => $noticeId,
            ':uid' => $user['user_id'],
        ]);

        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM Notice_Views WHERE notice_id = :nid');
        $countStmt->execute([':nid' => $noticeId]);
        $viewCount = (int) $countStmt->fetchColumn();

        echo json_encode([
            'ok'         => true,
            'notice_id'  => $noticeId,
            'view_count' => $viewCount,
            'viewed_at'  => date('d M Y, h:i A'),
        ]);
    } catch (PDOException $ex) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Database error recording view']);
    }
    exit;
}

// ----------------------------------------------------------------------------
// Load Filter Dropdowns & Summary Metrics
// ----------------------------------------------------------------------------
$departments = $pdo->query('SELECT dept_id, dept_name FROM Departments ORDER BY dept_name ASC')->fetchAll();
$categories  = $pdo->query('SELECT cat_id, cat_name FROM Categories ORDER BY cat_name ASC')->fetchAll();

$keyword = trim((string) ($_GET['q'] ?? ''));
$deptFilter = filter_input(INPUT_GET, 'dept_id', FILTER_VALIDATE_INT) ?: 0;
$catFilter  = filter_input(INPUT_GET, 'cat_id', FILTER_VALIDATE_INT) ?: 0;

// Summary strip stats from v_active_notices
$statsStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_active,
        COALESCE(SUM(CASE WHEN v.is_pinned = 1 THEN 1 ELSE 0 END), 0) AS total_pinned,
        COUNT(DISTINCT v.dept_id) AS active_depts,
        COALESCE(SUM(CASE WHEN nv.view_id IS NULL THEN 1 ELSE 0 END), 0) AS unread_count
     FROM v_active_notices v
     LEFT JOIN Notice_Views nv
       ON v.notice_id = nv.notice_id AND nv.user_id = :uid'
);
$statsStmt->execute([':uid' => $user['user_id']]);
$stats = $statsStmt->fetch() ?: [
    'total_active' => 0,
    'total_pinned' => 0,
    'active_depts' => 0,
    'unread_count' => 0,
];

// Build filtered query on SQL View v_active_notices
$sql = 'SELECT
            v.notice_id,
            v.ref_no,
            v.title,
            v.description,
            v.posted_by,
            v.posted_by_name,
            v.posted_by_role,
            v.dept_id,
            v.dept_name,
            v.cat_id,
            v.cat_name,
            v.publish_date,
            v.expiry_date,
            v.is_pinned,
            v.view_count,
            nv.viewed_at AS user_viewed_at
        FROM v_active_notices v
        LEFT JOIN Notice_Views nv
          ON v.notice_id = nv.notice_id AND nv.user_id = :current_uid
        WHERE 1 = 1';

$params = [':current_uid' => $user['user_id']];

if ($keyword !== '') {
    $sql .= ' AND (v.ref_no LIKE :kw1 OR v.title LIKE :kw2 OR v.description LIKE :kw3)';
    $like = '%' . $keyword . '%';
    $params[':kw1'] = $like;
    $params[':kw2'] = $like;
    $params[':kw3'] = $like;
}

if ($deptFilter > 0) {
    $sql .= ' AND v.dept_id = :dept_id';
    $params[':dept_id'] = $deptFilter;
}

if ($catFilter > 0) {
    $sql .= ' AND v.cat_id = :cat_id';
    $params[':cat_id'] = $catFilter;
}

$sql .= ' ORDER BY v.is_pinned DESC, v.publish_date DESC, v.notice_id DESC';

$noticeStmt = $pdo->prepare($sql);
$noticeStmt->execute($params);
$notices = $noticeStmt->fetchAll();

// Prepare JSON payload for formal circular modal
$noticesMap = [];
foreach ($notices as $row) {
    $noticesMap[(int) $row['notice_id']] = [
        'notice_id'      => (int) $row['notice_id'],
        'ref_no'         => $row['ref_no'],
        'title'          => $row['title'],
        'description'    => $row['description'],
        'posted_by_name' => $row['posted_by_name'],
        'posted_by_role' => $row['posted_by_role'],
        'dept_name'      => $row['dept_name'],
        'cat_name'       => $row['cat_name'],
        'publish_date'   => format_academic_date($row['publish_date']),
        'expiry_date'    => format_academic_date($row['expiry_date']),
        'is_pinned'      => (int) $row['is_pinned'],
        'view_count'     => (int) $row['view_count'],
    ];
}

$activePage = 'dashboard';
$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notice Board - <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php require __DIR__ . '/includes/navbar.php'; ?>

<main class="container-fluid px-3 px-lg-4 py-4 no-print">
    <!-- Page Header -->
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h1 class="h4 fw-bold mb-0" style="color:#162B4D;">
                <i class="bi bi-journal-text me-2"></i>Departmental Notice Board
            </h1>
            <div class="small text-secondary">
                Official active circulars &amp; academic notifications (sourced from SQL View <code>v_active_notices</code>)
            </div>
        </div>
        <div class="small text-secondary">
            <i class="bi bi-calendar3 me-1"></i>Portal Date: <strong><?= date('d M Y') ?></strong>
        </div>
    </div>

    <!-- Summary Strip -->
    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3">
            <div class="cp-stat-box">
                <div class="cp-stat-label"><i class="bi bi-file-earmark-text me-1"></i>Active Circulars</div>
                <div class="cp-stat-value"><?= (int) $stats['total_active'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="cp-stat-box">
                <div class="cp-stat-label"><i class="bi bi-pin-angle me-1"></i>Pinned Notices</div>
                <div class="cp-stat-value"><?= (int) $stats['total_pinned'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="cp-stat-box">
                <div class="cp-stat-label"><i class="bi bi-envelope-open me-1"></i>Unread by You</div>
                <div class="cp-stat-value" id="stat-unread-count"><?= (int) $stats['unread_count'] ?></div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="cp-stat-box">
                <div class="cp-stat-label"><i class="bi bi-diagram-3 me-1"></i>Active Departments</div>
                <div class="cp-stat-value"><?= (int) $stats['active_depts'] ?></div>
            </div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="cp-card mb-3">
        <div class="cp-card-header d-flex align-items-center justify-content-between">
            <span><i class="bi bi-funnel me-1"></i>Filter Circulars</span>
            <?php if ($keyword !== '' || $deptFilter > 0 || $catFilter > 0): ?>
                <span class="small fw-normal text-secondary">
                    Showing <?= count($notices) ?> matching notice(s)
                </span>
            <?php endif; ?>
        </div>
        <div class="p-3">
            <form method="GET" action="dashboard.php" class="row g-2 align-items-end">
                <div class="col-md-5">
                    <label for="q" class="form-label small fw-semibold text-secondary mb-1">Keyword / Reference No.</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                        <input
                            type="text"
                            class="form-control"
                            id="q"
                            name="q"
                            value="<?= e($keyword) ?>"
                            placeholder="Search by Ref. No. (e.g. AITR/CSE), title, or description..."
                        >
                    </div>
                </div>
                <div class="col-md-3">
                    <label for="dept_id" class="form-label small fw-semibold text-secondary mb-1">Department</label>
                    <select class="form-select form-select-sm" id="dept_id" name="dept_id">
                        <option value="0">All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= (int) $dept['dept_id'] ?>" <?= $deptFilter === (int) $dept['dept_id'] ? 'selected' : '' ?>>
                                <?= e($dept['dept_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label for="cat_id" class="form-label small fw-semibold text-secondary mb-1">Category</label>
                    <select class="form-select form-select-sm" id="cat_id" name="cat_id">
                        <option value="0">All Categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int) $cat['cat_id'] ?>" <?= $catFilter === (int) $cat['cat_id'] ? 'selected' : '' ?>>
                                <?= e($cat['cat_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex gap-2">
                    <button type="submit" class="btn btn-navy btn-sm flex-grow-1">
                        <i class="bi bi-search me-1"></i>Apply
                    </button>
                    <a href="dashboard.php" class="btn btn-outline-secondary btn-sm" title="Reset Filters">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Notice Board Structured Table -->
    <div class="cp-card">
        <div class="cp-card-header d-flex align-items-center justify-content-between">
            <span><i class="bi bi-list-ul me-1"></i>Active Notices &amp; Official Circulars</span>
            <span class="small fw-normal text-secondary">Pinned circulars are displayed first</span>
        </div>

        <div class="table-responsive">
            <table class="table cp-table align-middle">
                <thead>
                    <tr>
                        <th style="width:165px;">Ref. No.</th>
                        <th>Circular Title &amp; Summary</th>
                        <th style="width:155px;">Department</th>
                        <th style="width:155px;">Category</th>
                        <th style="width:155px;">Schedule</th>
                        <th class="text-center" style="width:90px;">Views</th>
                        <th class="text-end" style="width:130px;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($notices)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-secondary">
                                <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                                No active notices match your current filter criteria.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($notices as $notice): ?>
                            <?php
                                $nid = (int) $notice['notice_id'];
                                $isPinned = ((int) $notice['is_pinned'] === 1);
                                $isRead = !empty($notice['user_viewed_at']);
                                $excerpt = mb_strlen($notice['description']) > 110
                                    ? mb_substr($notice['description'], 0, 110) . '...'
                                    : $notice['description'];
                            ?>
                            <tr class="<?= $isPinned ? 'cp-row-pinned' : '' ?>" data-notice-row="<?= $nid ?>">
                                <td>
                                    <span class="cp-ref-code"><?= e($notice['ref_no']) ?></span>
                                    <div class="mt-1 d-flex flex-wrap gap-1">
                                        <?php if ($isPinned): ?>
                                            <span class="cp-badge-pinned">
                                                <i class="bi bi-pin-angle-fill me-1"></i>PINNED
                                            </span>
                                        <?php endif; ?>
                                        <span class="badge <?= $isRead ? 'cp-badge-read' : 'cp-badge-unread' ?>" data-read-badge="<?= $nid ?>">
                                            <?= $isRead ? 'Viewed' : 'New' ?>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark mb-1"><?= e($notice['title']) ?></div>
                                    <div class="small text-secondary"><?= e($excerpt) ?></div>
                                    <div class="mt-1 text-muted" style="font-size:0.75rem;">
                                        <i class="bi bi-person me-1"></i>Issued by <?= e($notice['posted_by_name']) ?>
                                        (<?= e($notice['posted_by_role']) ?>)
                                    </div>
                                </td>
                                <td>
                                    <span class="badge cp-badge-dept"><?= e($notice['dept_name']) ?></span>
                                </td>
                                <td>
                                    <span class="badge cp-badge-cat"><?= e($notice['cat_name']) ?></span>
                                </td>
                                <td class="small">
                                    <div><span class="text-secondary">Issued:</span> <?= e(format_academic_date($notice['publish_date'])) ?></div>
                                    <div><span class="text-secondary">Valid Till:</span> <strong><?= e(format_academic_date($notice['expiry_date'])) ?></strong></div>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-light text-dark border" data-view-count="<?= $nid ?>">
                                        <i class="bi bi-eye me-1"></i><span class="view-num"><?= (int) $notice['view_count'] ?></span>
                                    </span>
                                </td>
                                <td class="text-end">
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-navy view-notice-btn"
                                        data-notice-id="<?= $nid ?>"
                                    >
                                        <i class="bi bi-file-earmark-text me-1"></i>View Notice
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<!-- Formal Circular Modal -->
<div class="modal fade" id="circularModal" tabindex="-1" aria-labelledby="circularModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0">
            <div class="modal-header text-white py-2 px-3 no-print" style="background:#162B4D;">
                <h2 class="modal-title fs-6 fw-semibold" id="circularModalLabel">
                    <i class="bi bi-file-earmark-richtext me-2"></i>Official Academic Circular
                </h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-3 p-md-4 bg-light">
                <div class="cp-circular-sheet">
                    <div class="cp-circular-letterhead">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                            <div>
                                <div class="text-uppercase fw-bold" style="color:#162B4D;font-size:1.05rem;letter-spacing:0.02em;">
                                    <?= e(INSTITUTE_NAME) ?>
                                </div>
                                <div class="small text-secondary">
                                    Office of the <span id="modal-dept-header" class="fw-semibold text-dark"></span>
                                </div>
                            </div>
                            <div class="text-md-end">
                                <div class="small text-secondary">Reference No.</div>
                                <span class="cp-ref-code" id="modal-ref-no"></span>
                            </div>
                        </div>
                    </div>

                    <div class="row g-2 mb-3 small border-bottom pb-2" style="border-color:#DEE2E6 !important;">
                        <div class="col-sm-4">
                            <span class="text-secondary">Category:</span>
                            <strong id="modal-cat-name"></strong>
                        </div>
                        <div class="col-sm-4">
                            <span class="text-secondary">Issue Date:</span>
                            <strong id="modal-publish-date"></strong>
                        </div>
                        <div class="col-sm-4">
                            <span class="text-secondary">Valid Until:</span>
                            <strong id="modal-expiry-date"></strong>
                        </div>
                    </div>

                    <div class="mb-2">
                        <span id="modal-pinned-pill" class="cp-badge-pinned d-none me-2">
                            <i class="bi bi-pin-angle-fill me-1"></i>PINNED CIRCULAR
                        </span>
                    </div>

                    <h3 class="h5 fw-bold text-dark mb-3" id="modal-title"></h3>

                    <div class="cp-circular-body mb-4" id="modal-description"></div>

                    <div class="border-top pt-3 d-flex flex-wrap justify-content-between align-items-end gap-2 small" style="border-color:#DEE2E6 !important;">
                        <div>
                            <div class="text-secondary">Recorded Readership: <strong id="modal-view-count">0</strong> user(s)</div>
                            <div class="text-success small" id="modal-view-status"></div>
                        </div>
                        <div class="text-end">
                            <div class="fw-bold text-dark" id="modal-posted-by"></div>
                            <div class="text-secondary" id="modal-posted-role"></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer bg-white py-2 px-3 no-print">
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i>Print Circular
                </button>
                <button type="button" class="btn btn-sm btn-navy" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script id="notices-json" type="application/json"><?= json_encode($noticesMap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    const noticesData = JSON.parse(document.getElementById('notices-json').textContent || '{}');
    const csrfToken = <?= json_encode($token) ?>;
    const modalEl = document.getElementById('circularModal');
    const circularModal = new bootstrap.Modal(modalEl);

    document.querySelectorAll('.view-notice-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const nid = btn.getAttribute('data-notice-id');
            const notice = noticesData[nid];
            if (!notice) return;

            document.getElementById('modal-dept-header').textContent = notice.dept_name;
            document.getElementById('modal-ref-no').textContent = notice.ref_no;
            document.getElementById('modal-cat-name').textContent = notice.cat_name;
            document.getElementById('modal-publish-date').textContent = notice.publish_date;
            document.getElementById('modal-expiry-date').textContent = notice.expiry_date;
            document.getElementById('modal-title').textContent = notice.title;
            document.getElementById('modal-description').textContent = notice.description;
            document.getElementById('modal-posted-by').textContent = notice.posted_by_name;
            document.getElementById('modal-posted-role').textContent = notice.posted_by_role + ' · ' + notice.dept_name;
            document.getElementById('modal-view-count').textContent = notice.view_count;
            document.getElementById('modal-view-status').textContent = 'Recording view in Notice_Views...';

            const pinnedPill = document.getElementById('modal-pinned-pill');
            if (notice.is_pinned === 1) {
                pinnedPill.classList.remove('d-none');
            } else {
                pinnedPill.classList.add('d-none');
            }

            circularModal.show();

            // Record view in Notice_Views via POST
            const body = new URLSearchParams();
            body.append('action', 'record_view');
            body.append('notice_id', nid);
            body.append('csrf_token', csrfToken);

            fetch('dashboard.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString()
            })
            .then(function (resp) { return resp.json(); })
            .then(function (data) {
                if (data && data.ok) {
                    notice.view_count = data.view_count;
                    document.getElementById('modal-view-count').textContent = data.view_count;
                    document.getElementById('modal-view-status').textContent = 'View logged in Notice_Views (' + data.viewed_at + ')';

                    const countBadge = document.querySelector('[data-view-count="' + nid + '"] .view-num');
                    if (countBadge) countBadge.textContent = data.view_count;

                    const readBadge = document.querySelector('[data-read-badge="' + nid + '"]');
                    if (readBadge && readBadge.classList.contains('cp-badge-unread')) {
                        readBadge.classList.remove('cp-badge-unread');
                        readBadge.classList.add('cp-badge-read');
                        readBadge.textContent = 'Viewed';

                        const unreadStat = document.getElementById('stat-unread-count');
                        if (unreadStat) {
                            const currentUnread = parseInt(unreadStat.textContent, 10) || 0;
                            if (currentUnread > 0) unreadStat.textContent = currentUnread - 1;
                        }
                    }
                } else {
                    document.getElementById('modal-view-status').textContent = 'Unable to log view.';
                }
            })
            .catch(function () {
                document.getElementById('modal-view-status').textContent = 'Network error logging view.';
            });
        });
    });
})();
</script>
</body>
</html>
