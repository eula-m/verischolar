<?php
/**
 * Live check for the "Send Update" dialog on the Applicant List (assets/js/send_update.js).
 * POST id=<scholarship id>, names=<List of Applicants>, csrf
 * Returns which typed names were found among THIS scholarship's applicants. Nothing is sent here.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/applicants/match.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if (!current_staff() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    echo '{}';
    exit;
}
csrf_check();

$sid   = (int)($_POST['id'] ?? 0);
$names = mb_substr((string)($_POST['names'] ?? ''), 0, 20000);
$res   = $sid > 0 ? match_applicant_names($sid, $names) : ['matched' => [], 'unmatched' => [], 'ambiguous' => []];

$amb = [];
foreach ($res['ambiguous'] as $typed => $options) {
    $amb[] = ['input' => $typed, 'options' => $options];
}
echo json_encode([
    'matched'   => array_values(array_map(fn($m) => ['name' => $m['full_name'], 'email' => $m['email'], 'input' => $m['input']], $res['matched'])),
    'unmatched' => $res['unmatched'],
    'ambiguous' => $amb,
], JSON_UNESCAPED_UNICODE);
