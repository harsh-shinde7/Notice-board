<?php
/**
 * CampusPulse: Departmental Notice Board System
 * Login Page (Institutional Academic Login)
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (current_user() !== null) {
    header('Location: dashboard.php');
    exit;
}

$pdo = get_db();
$errorMsg = '';
$successMsg = isset($_GET['registered']) ? 'Student account created successfully! You can now sign in below.' : '';
$infoMsg = isset($_GET['logged_out']) ? 'You have been signed out safely. Please sign in again.' : '';
$identifierInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $errorMsg = 'Security token mismatch. Please refresh the page and try again.';
    } else {
        $identifierInput = trim((string) ($_POST['identifier'] ?? ''));
        $passwordInput   = (string) ($_POST['password'] ?? '');

        if ($identifierInput === '' || $passwordInput === '') {
            $errorMsg = 'Please enter both your Email / Enrollment No. and Password.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT u.user_id, u.enroll_no, u.name, u.email, u.password, u.role, u.dept_id, d.dept_name
                 FROM Users u
                 INNER JOIN Departments d ON u.dept_id = d.dept_id
                 WHERE u.email = :id_email OR u.enroll_no = :id_enroll
                 LIMIT 1'
            );
            $stmt->execute([
                ':id_email'  => $identifierInput,
                ':id_enroll' => $identifierInput,
            ]);
            $userRow = $stmt->fetch();

            if ($userRow && verify_user_password($passwordInput, $userRow['password'])) {
                login_user($userRow);
                header('Location: dashboard.php');
                exit;
            }
            $errorMsg = 'Invalid Email / Enrollment Number or Password.';
        }
    }
}

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal Login - <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<div class="cp-login-wrapper">
    <div class="cp-login-card">
        <div class="cp-login-banner">
            <div class="d-flex align-items-center gap-2 mb-1">
                <i class="bi bi-mortarboard-fill fs-4"></i>
                <h1 class="h5 mb-0 fw-bold"><?= e(APP_NAME) ?></h1>
            </div>
            <div class="small opacity-75">
                <?= e(INSTITUTE_NAME) ?> &middot; Departmental Notice Board ERP
            </div>
        </div>

        <div class="p-4">
            <?php if ($successMsg !== ''): ?>
                <div class="alert alert-success py-2 px-3 small d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill"></i>
                    <span><?= e($successMsg) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($infoMsg !== ''): ?>
                <div class="alert alert-info py-2 px-3 small d-flex align-items-center gap-2">
                    <i class="bi bi-info-circle-fill"></i>
                    <span><?= e($infoMsg) ?></span>
                </div>
            <?php endif; ?>

            <?php if ($errorMsg !== ''): ?>
                <div class="alert alert-danger py-2 px-3 small d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <span><?= e($errorMsg) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="index.php" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= e($token) ?>">

                <div class="mb-3">
                    <label for="identifier" class="form-label small fw-semibold text-secondary mb-1">
                        Institutional Email or Enrollment / Employee ID
                    </label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="bi bi-person-vcard"></i></span>
                        <input
                            type="text"
                            class="form-control"
                            id="identifier"
                            name="identifier"
                            value="<?= e($identifierInput) ?>"
                            placeholder="e.g. student@aitr.ac.in or 0827CS231014"
                            required
                        >
                    </div>
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label small fw-semibold text-secondary mb-1">
                        Portal Password
                    </label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="bi bi-key"></i></span>
                        <input
                            type="password"
                            class="form-control"
                            id="password"
                            name="password"
                            placeholder="Enter portal password"
                            required
                        >
                    </div>
                </div>

                <button type="submit" class="btn btn-navy w-100 py-2">
                    <i class="bi bi-box-arrow-in-right me-1"></i>Sign In to Academic Portal
                </button>
            </form>

            <div class="text-center mt-3 small text-secondary">
                New student?
                <a href="register.php" class="fw-semibold text-decoration-none" style="color:#162B4D;">
                    Create Student Account
                </a>
            </div>

            <div class="mt-4 p-2 bg-light border rounded-1" style="border-color:#DEE2E6 !important;font-size:0.76rem;">
                <div class="fw-semibold text-secondary mb-1">
                    <i class="bi bi-info-square me-1"></i>Seeded Credentials (Password: <code>campus123</code>)
                </div>
                <div class="text-muted">
                    Student: <code>student@aitr.ac.in</code> &middot;
                    Faculty: <code>faculty@aitr.ac.in</code> &middot;
                    Admin: <code>admin@aitr.ac.in</code>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
