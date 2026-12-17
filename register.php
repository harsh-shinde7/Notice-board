<?php
/**
 * CampusPulse: Departmental Notice Board System
 * Student Registration Page
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (current_user() !== null) {
    header('Location: dashboard.php');
    exit;
}

$pdo = get_db();
$departments = $pdo->query('SELECT dept_id, dept_name FROM Departments ORDER BY dept_name ASC')->fetchAll();
$validDeptIds = array_map(static fn(array $d): int => (int) $d['dept_id'], $departments);

$errorMsg = '';
$formData = [
    'enroll_no' => '',
    'name'      => '',
    'email'     => '',
    'dept_id'   => $validDeptIds[0] ?? 1,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $errorMsg = 'Security token mismatch. Please refresh the page and try again.';
    } else {
        $enrollNo        = trim((string) ($_POST['enroll_no'] ?? ''));
        $name            = trim((string) ($_POST['name'] ?? ''));
        $email           = strtolower(trim((string) ($_POST['email'] ?? '')));
        $deptId          = filter_input(INPUT_POST, 'dept_id', FILTER_VALIDATE_INT) ?: 0;
        $password        = (string) ($_POST['password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        $formData = [
            'enroll_no' => $enrollNo,
            'name'      => $name,
            'email'     => $email,
            'dept_id'   => $deptId,
        ];

        if ($enrollNo === '' || $name === '' || $email === '' || $password === '' || $confirmPassword === '') {
            $errorMsg = 'Please fill in all required fields.';
        } elseif (mb_strlen($enrollNo) > 30) {
            $errorMsg = 'Enrollment No. must be 30 characters or fewer.';
        } elseif (mb_strlen($name) > 100) {
            $errorMsg = 'Full Name must be 100 characters or fewer.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) {
            $errorMsg = 'Please enter a valid institutional email address (max 120 characters).';
        } elseif (!in_array($deptId, $validDeptIds, true)) {
            $errorMsg = 'Please select a valid department.';
        } elseif (strlen($password) < 6) {
            $errorMsg = 'Password must be at least 6 characters long.';
        } elseif ($password !== $confirmPassword) {
            $errorMsg = 'Password and Confirm Password do not match.';
        } else {
            try {
                $dupStmt = $pdo->prepare(
                    'SELECT enroll_no, email FROM Users WHERE enroll_no = :enroll_no OR email = :email LIMIT 1'
                );
                $dupStmt->execute([
                    ':enroll_no' => $enrollNo,
                    ':email'     => $email,
                ]);
                $existing = $dupStmt->fetch();

                if ($existing) {
                    if (strcasecmp($existing['enroll_no'], $enrollNo) === 0) {
                        $errorMsg = 'An account with this Enrollment Number already exists.';
                    } else {
                        $errorMsg = 'An account with this Email address already exists.';
                    }
                } else {
                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                    $insStmt = $pdo->prepare(
                        'INSERT INTO Users (enroll_no, name, email, password, role, dept_id)
                         VALUES (:enroll_no, :name, :email, :password, :role, :dept_id)'
                    );
                    $insStmt->execute([
                        ':enroll_no' => $enrollNo,
                        ':name'      => $name,
                        ':email'     => $email,
                        ':password'  => $hashedPassword,
                        ':role'      => 'Student',
                        ':dept_id'   => $deptId,
                    ]);

                    header('Location: index.php?registered=1');
                    exit;
                }
            } catch (PDOException $ex) {
                if ((string) $ex->getCode() === '23000') {
                    $errorMsg = 'Enrollment Number or Email is already registered.';
                } else {
                    $errorMsg = 'Unable to create account right now. Please try again.';
                }
            }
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
    <title>Student Registration - <?= e(APP_NAME) ?></title>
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
                <?= e(INSTITUTE_NAME) ?> &middot; Student Portal Registration
            </div>
        </div>

        <div class="p-4">
            <?php if ($errorMsg !== ''): ?>
                <div class="alert alert-danger py-2 px-3 small d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <span><?= e($errorMsg) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="register.php" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= e($token) ?>">

                <div class="mb-3">
                    <label for="enroll_no" class="form-label small fw-semibold text-secondary mb-1">
                        Enrollment Number *
                    </label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="bi bi-hash"></i></span>
                        <input
                            type="text"
                            class="form-control"
                            id="enroll_no"
                            name="enroll_no"
                            value="<?= e($formData['enroll_no']) ?>"
                            placeholder="e.g. 0827CS231150"
                            maxlength="30"
                            required
                        >
                    </div>
                </div>

                <div class="mb-3">
                    <label for="name" class="form-label small fw-semibold text-secondary mb-1">
                        Full Name *
                    </label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="bi bi-person"></i></span>
                        <input
                            type="text"
                            class="form-control"
                            id="name"
                            name="name"
                            value="<?= e($formData['name']) ?>"
                            placeholder="Enter your full name"
                            maxlength="100"
                            required
                        >
                    </div>
                </div>

                <div class="mb-3">
                    <label for="email" class="form-label small fw-semibold text-secondary mb-1">
                        Institutional Email *
                    </label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="bi bi-envelope"></i></span>
                        <input
                            type="email"
                            class="form-control"
                            id="email"
                            name="email"
                            value="<?= e($formData['email']) ?>"
                            placeholder="e.g. name@aitr.ac.in"
                            maxlength="120"
                            required
                        >
                    </div>
                </div>

                <div class="mb-3">
                    <label for="dept_id" class="form-label small fw-semibold text-secondary mb-1">
                        Department *
                    </label>
                    <select class="form-select form-select-sm" id="dept_id" name="dept_id" required>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= (int) $dept['dept_id'] ?>" <?= (int) $formData['dept_id'] === (int) $dept['dept_id'] ? 'selected' : '' ?>>
                                <?= e($dept['dept_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-sm-6">
                        <label for="password" class="form-label small fw-semibold text-secondary mb-1">
                            Password *
                        </label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-light"><i class="bi bi-key"></i></span>
                            <input
                                type="password"
                                class="form-control"
                                id="password"
                                name="password"
                                placeholder="Min 6 characters"
                                minlength="6"
                                required
                            >
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <label for="confirm_password" class="form-label small fw-semibold text-secondary mb-1">
                            Confirm Password *
                        </label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text bg-light"><i class="bi bi-key-fill"></i></span>
                            <input
                                type="password"
                                class="form-control"
                                id="confirm_password"
                                name="confirm_password"
                                placeholder="Re-enter password"
                                minlength="6"
                                required
                            >
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn btn-navy w-100 py-2">
                    <i class="bi bi-person-plus me-1"></i>Register Student Account
                </button>
            </form>

            <div class="text-center mt-3 small text-secondary">
                Already have an account?
                <a href="index.php" class="fw-semibold text-decoration-none" style="color:#162B4D;">
                    Sign In
                </a>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
