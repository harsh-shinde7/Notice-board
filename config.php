<?php
/**
 * CampusPulse: Departmental Notice Board System
 * Core Configuration, PDO Database Connection & Auth/Security Helpers
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Database Configuration (Standard XAMPP / WAMP / Laragon defaults)
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'campuspulse_db');
define('DB_USER', 'root');
define('DB_PASS', '');

define('APP_NAME', 'CampusPulse');
define('INSTITUTE_NAME', 'Acropolis Institute of Technology & Research');
define('INSTITUTE_SHORT', 'AITR');

/**
 * Return a shared PDO instance connected to campuspulse_db.
 */
function get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        DB_HOST,
        DB_PORT,
        DB_NAME
    );

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $ex) {
        render_db_error_page($ex->getMessage());
        exit;
    }

    return $pdo;
}

/**
 * Render a clean institutional database setup error page if MySQL is unreachable.
 */
function render_db_error_page(string $errorDetails): void
{
    http_response_code(500);
    $safeMsg = htmlspecialchars($errorDetails, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Connection Required - CampusPulse</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
</head>
<body style="background:#F4F6F9;font-family:'Segoe UI',system-ui,sans-serif;color:#212529;">
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-7">
            <div class="card border" style="border-color:#DEE2E6;border-radius:4px;">
                <div class="card-header text-white py-3" style="background:#162B4D;">
                    <i class="bi bi-database-exclamation me-2"></i>
                    <strong>CampusPulse ERP — Database Setup Required</strong>
                </div>
                <div class="card-body p-4">
                    <p class="mb-3">Unable to connect to MySQL database <code>campuspulse_db</code>.</p>
                    <ol class="small text-secondary mb-3">
                        <li>Start <strong>Apache</strong> and <strong>MySQL</strong> services in XAMPP/Laragon.</li>
                        <li>Open phpMyAdmin or MySQL CLI and import <code>database.sql</code>.</li>
                        <li>Verify database credentials in <code>config.php</code> (default: user <code>root</code>, empty password).</li>
                    </ol>
                    <div class="alert alert-danger small mb-0">
                        <strong>Technical Detail:</strong> {$safeMsg}
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
HTML;
}

/**
 * HTML output escaping helper.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Generate or return the current session's CSRF token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verify a submitted CSRF token.
 */
function verify_csrf(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Verify plain password against either bcrypt/argon hash or SHA-256 hex digest.
 */
function verify_user_password(string $plain, string $storedHash): bool
{
    if (password_verify($plain, $storedHash)) {
        return true;
    }
    if (strlen($storedHash) === 64 && ctype_xdigit($storedHash)) {
        return hash_equals(strtolower($storedHash), hash('sha256', $plain));
    }
    return false;
}

/**
 * Return currently authenticated user array or null.
 */
function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

/**
 * Persist authenticated user details into session and regenerate ID.
 */
function login_user(array $userRow): void
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'user_id'   => (int) $userRow['user_id'],
        'enroll_no' => $userRow['enroll_no'],
        'name'      => $userRow['name'],
        'email'     => $userRow['email'],
        'role'      => $userRow['role'],
        'dept_id'   => (int) $userRow['dept_id'],
        'dept_name' => $userRow['dept_name'] ?? '',
    ];
}

/**
 * Require an authenticated user; redirect to login page otherwise.
 */
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        header('Location: index.php');
        exit;
    }
    return $user;
}

/**
 * Require one of the specified roles; return HTTP 403 panel if unauthorized.
 */
function require_role(array $allowedRoles): array
{
    $user = require_login();
    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access Denied - CampusPulse</title>'
           . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
           . '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">'
           . '</head><body class="bg-light p-5">'
           . '<div class="container" style="max-width:560px;">'
           . '<div class="card border"><div class="card-header text-white" style="background:#162B4D;">'
           . '<i class="bi bi-shield-lock me-2"></i>Restricted Academic Portal Area</div>'
           . '<div class="card-body"><p class="mb-3">Your current role (<strong>' . e($user['role']) . '</strong>) does not have permission to access this module.</p>'
           . '<a href="dashboard.php" class="btn btn-sm btn-primary" style="background:#162B4D;border-color:#162B4D;">Return to Notice Board</a>'
           . '</div></div></div></body></html>';
        exit;
    }
    return $user;
}

/**
 * Format YYYY-MM-DD dates cleanly for Indian academic circulars.
 */
function format_academic_date(?string $dateStr): string
{
    if (empty($dateStr)) {
        return '-';
    }
    $ts = strtotime($dateStr);
    return $ts ? date('d M Y', $ts) : $dateStr;
}
