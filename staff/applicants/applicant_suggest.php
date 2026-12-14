<?php
/**
 * JSON suggestions for the "Search" box on the Applicant List.
 * GET ?id=<scholarship id>&q=<at least 2 letters>
 * Returns students (of that scholarship) whose name or email contains the typed letters in order.
 */
require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if (!current_staff()) {
    http_response_code(403);
    echo '[]';
    exit;
}

$sid = (int)($_GET['id'] ?? 0);
$q   = trim((string)($_GET['q'] ?? ''));
if ($sid <= 0 || mb_strlen($q) < 2 || mb_strlen($q) > 60) {
    echo '[]';
    exit;
}

// Escape LIKE wildcards so the typed text is matched literally
$lit = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);

$st = db()->prepare(
    "SELECT a.full_name, s.email
     FROM applications a
     JOIN students s ON s.id = a.student_id
     WHERE a.scholarship_id = :sid
       AND (a.full_name ILIKE :any ESCAPE '!' OR s.email ILIKE :any ESCAPE '!')
     ORDER BY CASE WHEN a.full_name ILIKE :starts ESCAPE '!' THEN 0
                   WHEN a.full_name ILIKE :word   ESCAPE '!' THEN 1
                   ELSE 2 END,
              a.full_name
     LIMIT 8"
);
$st->execute([
    ':sid'    => $sid,
    ':any'    => '%' . $lit . '%',
    ':starts' => $lit . '%',
    ':word'   => '% ' . $lit . '%',
]);

echo json_encode(array_map(
    fn($r) => ['name' => $r['full_name'], 'email' => $r['email']],
    $st->fetchAll()
), JSON_UNESCAPED_UNICODE);
