<?php
declare(strict_types=1);

/* ---------- Application ---------- */
const APP_NAME = 'VeriScholar';

/* ---------- Database (PostgreSQL) ---------- */
const DB_HOST = 'localhost';
const DB_PORT = '5432';          // dapat string
const DB_NAME = 'verischolar';
const DB_USER = 'postgres';
const DB_PASS = 'pzralLii';

/* ---------- Uploads ---------- */
const UPLOAD_DIR       = __DIR__ . '/../uploads/';
const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5 MB per file (also keep php.ini upload_max_filesize >= 5M)

/* Accepted file types that OSAS can choose for each requirement */
const FILE_TYPES = [
    'image' => [
        'label'  => 'Image (JPG or PNG)',
        'short'  => 'Image',
        'ext'    => ['jpg', 'jpeg', 'png'],
        'mime'   => ['image/jpeg', 'image/png'],
        'accept' => '.jpg,.jpeg,.png,image/jpeg,image/png',
    ],
    'pdf' => [
        'label'  => 'PDF',
        'short'  => 'PDF',
        'ext'    => ['pdf'],
        'mime'   => ['application/pdf'],
        'accept' => '.pdf,application/pdf',
    ],
];

/* ---------- Statuses ---------- */
const APPLICATION_STATUSES = [
    'Submitted',
    'Under Review',
    'Requirements Verified',
    'Forwarded to Providers',
];
const DOC_STATUSES = ['Submitted', 'Verified', 'Needs Correction'];
const APPLICANT_TYPES = [
    'New'      => 'New Scholarship Applicants',
    'Existing' => 'Existing Scholars',
    'Both'     => 'Both',
];

/* ---------- Security ---------- */
const MAX_LOGIN_ATTEMPTS    = 5;     // failed attempts allowed ...
const LOGIN_WINDOW_MINUTES  = 15;    // ... within this window
const SESSION_IDLE_SECONDS  = 7200;  // auto log-out after 2 hours of inactivity

if (session_status() === PHP_SESSION_NONE) {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('VERISCHOLAR');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > SESSION_IDLE_SECONDS) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['last_seen'] = time();

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

/* ---------- Base URL (auto-detected from the project folder name) ---------- */
$docRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
$proj    = realpath(__DIR__ . '/..') ?: '';
$base    = '';
if ($docRoot !== '' && str_starts_with($proj, $docRoot)) {
    $base = str_replace('\\', '/', substr($proj, strlen($docRoot)));
}
define('BASE_URL', rtrim($base, '/'));

date_default_timezone_set('Asia/Manila');

require_once __DIR__ . '/mail_config.php';   // Gmail SMTP + OTP + email notification settings
require_once __DIR__ . '/../includes/functions.php';