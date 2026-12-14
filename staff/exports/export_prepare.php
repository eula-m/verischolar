<?php
/**
 * Used by assets/js/record_export.js to turn submitted documents into the pictures embedded in the XLSX.
 *   GET  ?id=<scholarship>   files that still have no preview
 *   GET  ?file=<file id>     the original file (staff only)
 *   POST file, page, rendered, total, image   one finished page picture
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/applicants/record.php';
require_staff();

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

function stored_file(int $id): ?array
{
    $q = db()->prepare('SELECT * FROM document_files WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $file     = stored_file((int)($_POST['file'] ?? 0));
    $page     = (int)($_POST['page'] ?? 0);
    $rendered = (int)($_POST['rendered'] ?? 0);
    $total    = (int)($_POST['total'] ?? 0);
    $up       = $_FILES['image'] ?? null;

    if (!$file || $page < 1 || $page > $rendered || $rendered > PREVIEW_MAX_PAGES || $total < $rendered
        || !$up || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])
        || (int)$up['size'] > 2 * 1024 * 1024
        || (@getimagesize($up['tmp_name'])['mime'] ?? '') !== 'image/jpeg') {
        json_out(['error' => 'Invalid preview.'], 400);
    }
    if (!is_dir(preview_dir()) && !mkdir(preview_dir(), 0775, true) && !is_dir(preview_dir())) {
        json_out(['error' => 'Could not create the uploads/previews folder.'], 500);
    }
    $stem = preview_dir() . preview_stem($file['stored_name']);
    if (!move_uploaded_file($up['tmp_name'], "$stem-$page.jpg")) {
        json_out(['error' => 'Could not save the preview.'], 500);
    }
    if ($page === $rendered) {   // pages are sent in order, so the last one completes the set
        file_put_contents("$stem.json", json_encode(['rendered' => $rendered, 'total' => $total]));
    }
    json_out(['ok' => true]);
}

if (isset($_GET['file'])) {
    $file = stored_file((int)$_GET['file']);
    $path = $file ? UPLOAD_DIR . basename($file['stored_name']) : '';
    if (!$file || !is_file($path)) {
        json_out(['error' => 'File not found.'], 404);
    }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}

$missing = [];
foreach (applicant_records((int)($_GET['id'] ?? 0)) as $a) {
    foreach ($a['docs'] as $doc) {
        if (!empty($doc['file_id']) && !preview_info($doc['stored_name'])
            && is_file(UPLOAD_DIR . basename($doc['stored_name']))) {
            $missing[] = [
                'id'    => (int)$doc['file_id'],
                'pdf'   => $doc['mime_type'] === 'application/pdf',
                'label' => $a['full_name'] . ' – ' . $doc['requirement_name'],
            ];
        }
    }
}
json_out(['files' => $missing, 'maxPages' => PREVIEW_MAX_PAGES]);
