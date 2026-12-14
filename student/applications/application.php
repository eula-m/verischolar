<?php
require_once __DIR__ . '/../../config/config.php';
$me    = require_student();
$sid   = (int)$me['id'];
$appId = (int)($_GET['id'] ?? 0);

$st = db()->prepare(
    'SELECT a.*, sc.title, sc.provider, sc.deadline
     FROM applications a JOIN scholarships sc ON sc.id = a.scholarship_id
     WHERE a.id = ? AND a.student_id = ?'   // students can only open their own applications
);
$st->execute([$appId, $sid]);
$app = $st->fetch();
if (!$app) {
    flash('danger', 'Application not found.');
    redirect('student/applications/my_applications.php');
}

/* ---------- Upload a corrected / additional document ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $docId = (int)($_POST['doc_id'] ?? 0);
    $d = db()->prepare(
        'SELECT d.* FROM application_documents d
         JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1
         WHERE d.id = ? AND d.application_id = ? AND sr.scholarship_id = ?'
    );
    $d->execute([$docId, $appId, (int)$app['scholarship_id']]);
    $doc = $d->fetch();

    if (!$doc || $doc['status'] !== 'Needs Correction') {
        flash('danger', 'That document does not need a replacement.');
    } elseif ($app['status'] === 'Forwarded to Providers' && empty($app['resubmission_requested_at'])) {
        flash('warning', 'Already forwarded to the Providers, so documents are locked.');
    } else {
        $new = null;
        try {
            $new = store_upload($_FILES['file'] ?? [], $doc['requirement_name'], $doc['file_type']);
            $new['original'] = renamed_upload_name($app['full_name'], $doc['requirement_name'], $new['original']);
            $pdo = db();
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id FROM application_documents WHERE id = ? AND application_id = ? FOR UPDATE');
            $lock->execute([$docId, $appId]);
            $ver = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM document_files WHERE document_id = ?');
            $ver->execute([$docId]);
            $versionNo = (int)$ver->fetchColumn();
            if ($versionNo > 10) {
                $pdo->rollBack();
                delete_upload($new['stored']);
                flash('danger', 'Maximum resubmission limit (10 versions) reached for this document. Please contact OSAS.');
                redirect('student/applications/application.php?id=' . $appId);
            }

            $pdo->prepare('UPDATE document_files SET is_current = 0 WHERE document_id = ?')->execute([$docId]);
            $pdo->prepare('INSERT INTO document_files (document_id, version_no, original_name, stored_name, mime_type, size_bytes) VALUES (?,?,?,?,?,?)')
                ->execute([$docId, $versionNo, $new['original'], $new['stored'], $new['mime'], $new['size']]);
            $pdo->prepare("UPDATE application_documents SET status = 'Submitted', staff_comment = NULL, reviewed_at = NULL WHERE id = ?")
                ->execute([$docId]);
            $pending = $pdo->prepare("SELECT COUNT(*) FROM application_documents WHERE application_id=? AND status='Needs Correction'");
            $pending->execute([$appId]);
            if ((int)$pending->fetchColumn() === 0) {
                $pdo->prepare("UPDATE applications SET status='Under Review', resubmission_completed_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$appId]);
            } else {
                $pdo->prepare("UPDATE applications SET status='Under Review' WHERE id=?")->execute([$appId]);
            }

            log_activity($appId, 'student', $sid, 'doc_replaced', $doc['requirement_name'] . ': new file uploaded (version ' . $versionNo . ').');
            $pdo->commit();
            flash('success', 'Document resubmitted successfully. Your application is now Under Review while OSAS checks the updated requirement.');
        } catch (RuntimeException $ex) {
            if ($new) { delete_upload($new['stored']); }
            flash('danger', $ex->getMessage());
        } catch (Throwable $ex) {
            if (db()->inTransaction()) { db()->rollBack(); }
            if ($new) { delete_upload($new['stored']); }
            error_log('VeriScholar document replace failed: ' . $ex->getMessage());
            flash('danger', 'Could not save your file. Please try again.');
        }
    }
    redirect('student/applications/application.php?id=' . $appId);
}

$dq = db()->prepare(
    'SELECT d.*, f.id AS file_id, f.original_name, f.version_no, f.uploaded_at
     FROM application_documents d
     LEFT JOIN document_files f ON f.document_id = d.id AND f.is_current = 1
     WHERE d.application_id = ? ORDER BY d.id'
);
$dq->execute([$appId]);
$docs = $dq->fetchAll();
$activeRequirements = requirements_by_scholarship((int)$app['scholarship_id'])[(int)$app['scholarship_id']] ?? [];
$activeRequirementIds = array_fill_keys(array_map(static fn($r) => (int)$r['id'], $activeRequirements), true);
// Match by requirement ID so a removed requirement never reappears because another requirement has the same name.
$docs = array_values(array_filter($docs, static fn($d) => isset($activeRequirementIds[(int)$d['requirement_id']])));

$lq = db()->prepare('SELECT * FROM activity_log WHERE application_id = ? ORDER BY created_at DESC, id DESC LIMIT 30');
$lq->execute([$appId]);
$log = $lq->fetchAll();

// Progress tracker
$needsFix = in_array('Needs Correction', array_column($docs, 'status'), true);
$steps  = ['Submitted', 'Under Review', 'Requirements Verified', 'Forwarded to Providers'];
$stepIx = ['Submitted' => 0, 'Under Review' => 1, 'Requirements Verified' => 2, 'Forwarded to Providers' => 3][$app['status']];

$pageTitle = 'Application Details';
$area = 'student';
$nav  = 'applications';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
/* Kulay lang. Green = tapos, Gold = sinusuri, Red = may aayusin, Maroon = action, Beige = neutral */

/* Status badges */
.vs-status[data-status="Submitted"] > * { background:#ECE7DA !important; color:#5B5547 !important; border:1px solid #D8D1BF !important; }
.vs-status[data-status="Under Review"] > * { background:#FBF0D2 !important; color:#8A5A00 !important; border:1px solid #EBD59A !important; }
.vs-status[data-status="Requirements Verified"] > *,
.vs-status[data-status="Verified"] > * { background:#E3F1E7 !important; color:#256B3E !important; border:1px solid #B9DCC5 !important; }
.vs-status[data-status="Forwarded to Providers"] > * { background:#256B3E !important; color:#fff !important; border:1px solid #256B3E !important; }
.vs-status[data-status="Needs Correction"] > * { background:#FBE4E1 !important; color:#9E1F1A !important; border:1px solid #F1B8B2 !important; }

/* Progress tracker */
.tracker li .dot { background:#ECE7DA !important; color:#5B5547 !important; border-color:#D8D1BF !important; }
.tracker li .lbl { color:#5B5547 !important; }
.tracker li.done .dot { background:#256B3E !important; color:#fff !important; border-color:#256B3E !important; }
.tracker li.done .lbl { color:#256B3E !important; }
.tracker li.done::before, .tracker li.done::after { background-color:#256B3E !important; }
.tracker li.current .dot { background:#E0A030 !important; color:#3D2800 !important; border-color:#E0A030 !important; box-shadow:0 0 0 4px #FBF0D2 !important; }
.tracker li.current .lbl { color:#8A5A00 !important; }
.tracker li.current.warn .dot { background:#9E1F1A !important; color:#fff !important; border-color:#9E1F1A !important; box-shadow:0 0 0 4px #FBE4E1 !important; }
.tracker li.current.warn .lbl { color:#9E1F1A !important; }

/* Paalala sa itaas */
.alert.alert-warning { background:#FDF0EE; color:#9E1F1A; border-color:#F1B8B2; }
.alert.alert-light { background:#F3EFE6; color:#5B5547; border-color:#D8D1BF !important; }

/* Mga kailangang ayusin */
.doc-row.needs-fix { background:#FDF0EE !important; border-left:4px solid #C0392B !important; }
.correction-note { background:#FBE4E1 !important; color:#9E1F1A !important; border-color:#F1B8B2 !important; }
.panel.border-danger-subtle { border-color:#F1B8B2 !important; }
.panel .text-danger { color:#9E1F1A !important; }

/* Buttons at links */
.btn.vs-resubmit { background:#7A1313; border-color:#7A1313; color:#fff; }
.btn.vs-resubmit:hover, .btn.vs-resubmit:focus-visible, .btn.vs-resubmit:active { background:#5E0E0E; border-color:#5E0E0E; color:#fff; }
.breadcrumb-item a { color:#7A1313; }
.upload-input-inline:focus { border-color:#E0A030; box-shadow:0 0 0 .2rem rgba(224,160,48,.25); }
</style>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('student/applications/my_applications.php') ?>">My Applications</a></li>
        <li class="breadcrumb-item active">Details</li>
    </ol>
</nav>

<div class="panel mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h1 class="h4 page-title mb-1"><?= e($app['title']) ?></h1>
            <?php if ($p = optional_text($app['provider'])): ?><div class="text-muted"><?= e($p) ?></div><?php endif; ?>
        </div>
        <div class="fs-5"><span class="vs-status" data-status="<?= e($app['status']) ?>"><?= status_badge($app['status']) ?></span></div>
    </div>

    <ol class="tracker my-4">
        <?php foreach ($steps as $i => $label): ?>
            <li class="<?= $i < $stepIx ? 'done' : ($i === $stepIx ? 'current' . ($needsFix ? ' warn' : '') : '') ?>">
                <span class="dot"><?= ($i < $stepIx || ($i === 3 && $app['status'] === 'Forwarded to Providers')) ? '<i class="bi bi-check-lg"></i>' : $i + 1 ?></span>
                <span class="lbl"><?= e($label) ?></span>
            </li>
        <?php endforeach; ?>
    </ol>

    <div class="alert alert-<?= $needsFix ? 'warning' : 'light border' ?> mb-0">
        <?php if ($app['status'] === 'Forwarded to Providers' && empty($app['resubmission_requested_at'])): ?>
            <strong>Already forwarded to the Providers, so documents are locked.</strong>
        <?php else: ?>
            <?= e(status_description($app['status'])) ?>
        <?php endif; ?>
        <?php if ($needsFix): ?><strong>A document needs correction. Please upload a new copy below.</strong><?php endif; ?>
        <?php if ($app['staff_message']): ?>
            <hr class="my-2"><strong>Message from OSAS:</strong> <?= nl2br(e($app['staff_message'])) ?>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="panel">
            <h2 class="h5 page-title mb-3">Submitted Documents</h2>
            <div class="d-grid gap-3">
            <?php foreach ($docs as $d): $ft = FILE_TYPES[$d['file_type']]; ?>
                <div class="doc-row <?= $d['status'] === 'Needs Correction' ? 'needs-fix' : '' ?>">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <div>
                            <div class="fw-semibold req-label"><?= e($d['requirement_name']) ?></div>
                            <small class="text-muted">
                                <i class="bi bi-paperclip"></i> <?= e($d['original_name'] ?? '—') ?>
                                <?php if ($d['uploaded_at']): ?> · uploaded <?= fmt_date($d['uploaded_at'], 'M d, Y') ?><?php endif; ?>
                                <?php if ((int)$d['version_no'] > 1): ?> · version <?= (int)$d['version_no'] ?><?php endif; ?>
                            </small>
                        </div>
                        <div class="text-end">
                            <span class="vs-status" data-status="<?= e($d['status']) ?>"><?= status_badge($d['status']) ?></span>
                            <?php if ($d['file_id']): ?>
                                <a class="btn btn-sm btn-outline-secondary ms-2" target="_blank" href="<?= url('download.php?id=' . (int)$d['file_id']) ?>">View</a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($d['status'] === 'Needs Correction'): ?>
                        <div class="correction-note mt-2">
                            <i class="bi bi-chat-left-text-fill"></i>
                            <strong>OSAS:</strong> <?= $d['staff_comment'] ? e($d['staff_comment']) : 'Please upload a corrected document.' ?>
                        </div>

                    <?php elseif ($d['status'] === 'Verified' && $d['staff_comment']): ?>
                        <div class="small text-muted mt-2"><i class="bi bi-chat-left-text"></i> <?= e($d['staff_comment']) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
        <?php if ($needsFix): ?>
        <div class="panel mt-4 border border-danger-subtle">
            <h2 class="h5 text-danger mb-1">Requirements Need to Resubmit</h2>
            <p class="small text-muted mb-3">OSAS may request a corrected document or add a new requirement after submission. Attach the requested file below, then press Resubmit.</p>
            <div class="d-grid gap-3">
                <?php foreach ($docs as $d): if ($d['status'] !== 'Needs Correction') { continue; } $ft = FILE_TYPES[$d['file_type']]; ?>
                <div class="p-3 rounded border bg-light">
                    <div class="fw-semibold mb-1"><?= e($d['requirement_name']) ?></div>
                    <div class="small text-danger mb-2"><?= e($d['staff_comment'] ?: 'Please upload the required document.') ?></div>
                    <form method="post" enctype="multipart/form-data" class="row g-2">
                        <?= csrf_field() ?>
                        <input type="hidden" name="doc_id" value="<?= (int)$d['id'] ?>">
                        <div class="col-md-8">
                            <input class="form-control form-control-sm upload-input-inline" type="file" name="file" required
                                   accept="<?= e($ft['accept']) ?>" data-max="<?= MAX_UPLOAD_BYTES ?>" data-ext="<?= e(implode(',', $ft['ext'])) ?>" data-label="<?= e($ft['label']) ?>">
                            <div class="form-text">Accepted format: <?= e($ft['label']) ?></div>
                            <div class="file-error small text-danger d-none"></div>
                        </div>
                        <div class="col-md-4"><button class="btn btn-sm btn-danger vs-resubmit w-100"><i class="bi bi-upload"></i> Resubmit</button></div>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="col-lg-4">
        <div class="panel mb-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Submitted Information</h2>
            <dl class="info-list mb-0">
                <dt>Full Name</dt><dd><?= e($app['full_name']) ?></dd>
                <dt>Birthday</dt><dd><?= fmt_date($app['birthday'], 'F d, Y') ?></dd>
                <dt>Address</dt><dd><?= e($app['address']) ?></dd>
                <dt>Program / Year &amp; Section</dt><dd><?= e($app['program'] . ' ' . $app['year_section']) ?></dd>
                <dt>Applying as</dt><dd><?= $app['applicant_type'] === 'New' ? 'New applicant' : 'Existing scholar' ?></dd>
                <dt>Submitted</dt><dd><?= fmt_date($app['submitted_at'], 'M d, Y g:i A') ?></dd>
                <dt>Last updated</dt><dd><?= fmt_date($app['updated_at'], 'M d, Y g:i A') ?></dd>
            </dl>
        </div>
        <div class="panel">
            <h2 class="h6 fw-bold text-uppercase text-muted">History</h2>
            <div class="history-scroll" tabindex="0" aria-label="History records">
            <ul class="timeline mb-0">
            <?php foreach ($log as $l): ?>
                <li><div class="small"><?= e($l['detail'] ?? $l['action']) ?></div><small class="text-muted"><?= fmt_date($l['created_at'], 'M d, Y g:i A') ?></small></li>
            <?php endforeach; ?>
            </ul>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>