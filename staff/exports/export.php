<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/applicants/record.php';
require_staff();

$sid = (int)($_GET['id'] ?? 0);
$sch = find_or_404('scholarships', $sid, 'staff/monitoring/monitor.php', 'Scholarship not found.');

@set_time_limit(300);
@ini_set('memory_limit', '512M');

$apps = applicant_records($sid, (string)($_GET['status'] ?? ''));
$apps = array_values(array_filter($apps, static fn($a) => applicant_has_complete_requirements($a, $sid))); // export only complete, verified applications
$tmp  = tempnam(sys_get_temp_dir(), 'vsx');
try {
    build_applicant_record($tmp, $sch, $apps, record_columns($sid, $apps));
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: ' . XLSX_MIME);
    header('Content-Disposition: attachment; filename="' . record_filename($sch['title']) . '"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
} finally {
    @unlink($tmp);
}
