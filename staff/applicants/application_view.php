<?php
require_once __DIR__ . '/../../config/config.php';
$staff = require_staff();
$staffId = (int)$staff['id'];

$appId = (int)($_GET['id'] ?? 0);

// Opening "View Details" on a new application starts the review
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $start = db()->prepare("UPDATE applications SET status = 'Under Review' WHERE id = ? AND status = 'Submitted' RETURNING student_id, scholarship_id");
    $start->execute([$appId]);
    if ($row = $start->fetch()) {
        $t = db()->prepare('SELECT title FROM scholarships WHERE id = ?');
        $t->execute([$row['scholarship_id']]);
        [$type, $text] = status_notification('Under Review', (string)$t->fetchColumn());
        notify((int)$row['student_id'], $appId, $type, $text);
    }
}

$st = db()->prepare(
    'SELECT a.*, st.email AS student_email, sc.title, sc.deadline
     FROM applications a
     JOIN students st ON st.id = a.student_id
     JOIN scholarships sc ON sc.id = a.scholarship_id
     WHERE a.id = ?'
);
$st->execute([$appId]);
$app = $st->fetch();
if (!$app) {
    flash('danger', 'Application not found.');
    redirect('staff/monitoring/monitor.php');
}
$self = 'staff/applicants/application_view.php?id=' . $appId;

$dq = db()->prepare(
    'SELECT d.* FROM application_documents d
     JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1
     WHERE d.application_id = ? ORDER BY sr.sort_order, d.id'
);
$dq->execute([$appId]);
$docs = $dq->fetchAll();

// All uploaded versions of every document (correction history)
$filesBy = [];
$fq = db()->prepare(
    'SELECT f.* FROM document_files f JOIN application_documents d ON d.id = f.document_id
     WHERE d.application_id = ? ORDER BY f.is_current DESC, f.version_no DESC, f.id DESC'
);
$fq->execute([$appId]);
foreach ($fq->fetchAll() as $f) {
    $filesBy[(int)$f['document_id']][] = $f;
}

$errors = [];
$posted = null;
$locked = $app['status'] === 'Forwarded to Providers';
$hasCorrection = (bool)array_filter($docs, static fn($d) => $d['status'] === 'Needs Correction');
$currentFileByDoc = [];
foreach ($filesBy as $docKey => $versions) {
    // Historical versions do not count as a current submission.
    if (!empty($versions[0]['id']) && (int)($versions[0]['is_current'] ?? 0) === 1) {
        $currentFileByDoc[$docKey] = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $pdo = db();

    /* ---------- Review each document ---------- */
    if ($action === 'review_docs' && $locked) {
        flash('warning', 'Already forwarded to the Providers, so documents are locked. No further submission or status changes are allowed.');
        redirect($self);

    } elseif ($action === 'review_docs') {
        $statusIn  = (array)($_POST['doc_status'] ?? []);
        $commentIn = (array)($_POST['doc_comment'] ?? []);
        $plan = [];
        foreach ($docs as $d) {
            $did = (int)$d['id'];
            $ns  = is_string($statusIn[$did] ?? null) ? $statusIn[$did] : $d['status'];
            if (!in_array($ns, DOC_STATUSES, true)) { $ns = $d['status']; }
            $nc = mb_substr(trim(is_string($commentIn[$did] ?? null) ? $commentIn[$did] : (string)$d['staff_comment']), 0, 500);
            // A requirement with no current uploaded file cannot be verified or marked for correction.
            if (empty($currentFileByDoc[$did])) { $ns = $d['status']; $nc = (string)$d['staff_comment']; }
            if ($ns === 'Needs Correction' && $nc === '') {
                $errors[] = 'Please add a comment explaining what to correct for "' . $d['requirement_name'] . '".';
            }
            $plan[$did] = ['status' => $ns, 'comment' => $nc, 'doc' => $d,
                           'changed' => $ns !== $d['status'] || $nc !== (string)$d['staff_comment']];
        }
        if ($errors) {
            $posted = $plan;   // redisplay what the staff typed
        } else {
            try {
                $pdo->beginTransaction();
                $upd = $pdo->prepare('CALL sp_review_document(?,?,?,?,?)');
                $changedCount = 0; $anyNeeds = false; $allVerified = true; $flagged = [];
                foreach ($plan as $did => $p) {
                    if ($p['status'] === 'Needs Correction') { $anyNeeds = true; }
                    if ($p['status'] !== 'Verified' || empty($currentFileByDoc[$did])) { $allVerified = false; }
                    if (!$p['changed']) { continue; }
                    $changedCount++;
                    $upd->execute([$did, $appId, $p['status'], $p['comment'], $staffId]);
                    if ($p['status'] === 'Needs Correction') { $flagged[] = $p['doc']['requirement_name']; }
                }

                // The overall status follows the document review (trg_audit_application_status logs the change)
                $old = $app['status'];
                if ($anyNeeds)                          { $new = 'Under Review'; }
                elseif ($allVerified && $docs)          { $new = 'Requirements Verified'; }
                elseif ($changedCount > 0 || $old === 'Requirements Verified') { $new = 'Under Review'; }
                else                                    { $new = $old; }

                $pendingNotifications = [];
                if ($new !== $old) {
                    $pdo->prepare('CALL sp_update_application_status(?,?,?,?)')->execute([$appId, $new, (string)$app['staff_message'], $staffId]);
                    if (!$flagged) {
                        $pendingNotifications[] = status_notification($new, $app['title']);
                    }
                }
                if ($flagged) {
                    $pendingNotifications[] = [
                        'correction',
                        'Correction needed for "' . $app['title'] . '": ' . implode(', ', $flagged) . '. Open your application to see the details and upload the corrected file.',
                    ];
                }
                $pdo->commit();

                foreach ($pendingNotifications as [$nType, $nMsg]) {
                    notify((int)$app['student_id'], $appId, $nType, $nMsg);
                }

                flash($changedCount ? 'success' : 'info', $changedCount ? 'Document review saved.' : 'No changes to save.');
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $dbMessage = $ex->getMessage();
                if (stripos($dbMessage, 'No available scholarship slots remain') !== false) {
                    flash('warning', 'No available scholarship slots remain. The documents were not marked as verified.');
                } else {
                    flash('danger', 'Could not save the review. Please try again.');
                }
            }
            redirect($self);
        }

    /* ---------- Reminder to this student ---------- */
    } elseif ($action === 'remind') {
        $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 450);
        if ($msg === '') {
            $errors[] = 'Please write the reminder message.';
        } else {
            notify((int)$app['student_id'], $appId, 'reminder', 'Reminder from OSAS (' . $app['title'] . '): ' . $msg);
            log_activity($appId, 'staff', $staffId, 'reminder_sent', 'OSAS sent a reminder: ' . $msg);
            flash('success', 'Reminder sent to the student.');
            redirect($self);
        }
    }
}

$lq = db()->prepare('SELECT * FROM activity_log WHERE application_id = ? ORDER BY created_at DESC, id DESC LIMIT 50');
$lq->execute([$appId]);
$log = $lq->fetchAll();

$pageTitle = 'Application Details';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../../includes/layout/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('staff/monitoring/monitor.php') ?>">Monitor</a></li>
        <li class="breadcrumb-item"><a href="<?= url('staff/applicants/applicants.php?id=' . (int)$app['scholarship_id']) ?>"><?= e($app['title']) ?></a></li>
        <li class="breadcrumb-item active"><?= e($app['full_name']) ?></li>
    </ol>
</nav>

<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="row g-4">
    <!-- Left: student information -->
    <div class="col-lg-4">
        <div class="panel mb-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Student Information</h2>
            <dl class="info-list mb-0">
                <dt>Full Name</dt><dd><?= e($app['full_name']) ?></dd>
                <dt>Email</dt><dd><?= e($app['student_email']) ?></dd>
                <dt>Birthday</dt><dd><?= fmt_date($app['birthday'], 'F d, Y') ?></dd>
                <dt>Address</dt><dd><?= e($app['address']) ?></dd>
                <dt>Program</dt><dd><?= e($app['program']) ?></dd>
                <dt>Year and Section</dt><dd><?= e($app['year_section']) ?></dd>
                <dt>Applying as</dt><dd><?= $app['applicant_type'] === 'New' ? 'New applicant' : 'Existing scholar' ?></dd>
            </dl>
        </div>
        <div class="panel">
            <h2 class="h6 fw-bold text-uppercase text-muted">Scholarship</h2>
            <div class="fw-semibold"><?= e($app['title']) ?></div>
            <div class="small text-muted mt-1">Submitted <?= fmt_date($app['submitted_at'], 'M d, Y g:i A') ?><br>Deadline <?= fmt_date($app['deadline']) ?></div>
            <div class="mt-2 small">
                <?php if (!empty($app['forwarded_at'])): ?>
                    <span class="badge bg-primary">Forwarded to provider</span> <?= fmt_date($app['forwarded_at'], 'M d, Y g:i A') ?>
                <?php else: ?>
                    <span class="text-muted">Not yet forwarded to the provider</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Right: documents + management -->
    <div class="col-lg-8">
        <form method="post" class="panel mb-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="review_docs">
            <h2 class="h5 page-title mb-3">Submitted Requirements</h2>
            <?php if ($locked): ?><div class="alert alert-secondary py-2 small">Already forwarded to the Providers, so documents are locked.</div><?php endif; ?>
            <div class="d-grid gap-3 mb-3">
            <?php foreach ($docs as $d):
                $did   = (int)$d['id'];
                $files = $filesBy[$did] ?? [];
                $cur   = !empty($files[0]) && (int)($files[0]['is_current'] ?? 0) === 1 ? $files[0] : null; // only the current version is reviewable
                $ft    = FILE_TYPES[$d['file_type']];
                $stVal = $posted[$did]['status']  ?? $d['status'];
                $cmVal = $posted[$did]['comment'] ?? (string)$d['staff_comment'];
            ?>
                <div class="doc-row <?= $stVal === 'Needs Correction' ? 'needs-fix' : '' ?>">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <div>
                            <div class="fw-semibold req-label"><?= e($d['requirement_name']) ?></div>
                            <?php if ($cur): ?>
                            <small class="text-muted">
                                <i class="bi bi-paperclip"></i> <?= e($cur['original_name']) ?> · <?= e($ft['short']) ?> · <?= fmt_date($cur['uploaded_at'], 'M d, Y g:i A') ?>
                                <?php if ((int)$cur['version_no'] > 1): ?><span class="badge bg-info text-dark">Resubmitted · v<?= (int)$cur['version_no'] ?></span><?php endif; ?>
                            </small>
                            <?php else: ?><small class="text-danger">No file — status review is disabled until a file is uploaded.</small><?php endif; ?>
                        </div>
                        <?php if ($cur): ?>
                        <div class="align-self-start">
                            <button type="button" class="btn btn-sm btn-outline-secondary js-preview"
                                    data-url="<?= url('download.php?id=' . (int)$cur['id']) ?>" data-kind="<?= e($d['file_type']) ?>"
                                    data-name="<?= e($d['requirement_name']) ?>"><i class="bi bi-eye"></i> Preview</button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="doc-review">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Review <?= e($d['requirement_name']) ?>">
                            <?php foreach (['Verified' => 'success', 'Needs Correction' => 'danger', 'Submitted' => 'secondary'] as $opt => $clr):
                                $rid = 'ds-' . $did . '-' . strtolower(str_replace(' ', '', $opt)); ?>
                                <input type="radio" class="btn-check js-docstatus" name="doc_status[<?= $did ?>]" id="<?= $rid ?>" value="<?= e($opt) ?>"
                                       <?= $stVal === $opt ? 'checked' : '' ?> <?= ($locked || empty($cur)) ? 'disabled' : '' ?>>
                                <label class="btn btn-outline-<?= $clr ?>" for="<?= $rid ?>"><?= $opt === 'Submitted' ? 'Pending' : e($opt) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <input class="form-control form-control-sm mt-2 js-doccomment <?= $stVal === 'Needs Correction' ? '' : 'd-none' ?>" name="doc_comment[<?= $did ?>]" maxlength="500"
                               placeholder="What should the student fix? (required)" value="<?= e($cmVal) ?>" <?= ($locked || empty($cur)) ? 'disabled' : '' ?>>
                    </div>
                    <?php if (count($files) > 1): ?>
                        <details class="mt-2 small">
                            <summary class="text-muted">Earlier versions (<?= count($files) - 1 ?>)</summary>
                            <ul class="mb-0 mt-1">
                            <?php foreach (array_slice($files, 1) as $f): ?>
                                <li>v<?= (int)$f['version_no'] ?> · <?= e($f['original_name']) ?> · <?= fmt_date($f['uploaded_at'], 'M d, Y g:i A') ?>
                                    — <a href="<?= url('download.php?id=' . (int)$f['id']) ?>" target="_blank">open</a></li>
                            <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if (!$locked && count($docs) > 1): ?>
            <button type="button" class="btn btn-outline-success me-1" id="verify-all" <?= ($locked || $hasCorrection || count($currentFileByDoc) !== count($docs)) ? "disabled" : "" ?>><i class="bi bi-check-all"></i> Verify all</button>
            <?php endif; ?>
            <button class="btn btn-pup px-4" <?= $locked ? 'disabled' : '' ?>><i class="bi bi-check2-circle"></i> Save Document Review</button>
            <span class="small text-muted ms-2"><?= $locked ? 'Already forwarded to the Providers, so documents are locked.' : 'Marking a document “Needs Correction” keeps the application Under Review and notifies the student.' ?></span>
        </form>

        <details class="panel">
            <summary class="fw-semibold" style="cursor:pointer"><i class="bi bi-bell"></i> Send a reminder to this student</summary>
            <form method="post" class="mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remind">
                <textarea class="form-control mb-2" name="message" rows="2" maxlength="450" placeholder="e.g. Please submit your missing documents."></textarea>
                <button class="btn btn-outline-pup btn-sm"><i class="bi bi-send"></i> Send</button>
            </form>
        </details>

        <div class="panel mt-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Activity &amp; Correction History</h2>
            <div class="history-scroll" tabindex="0" aria-label="History records">
            <ul class="timeline mb-0">
            <?php foreach ($log as $l): ?>
                <li>
                    <div class="small"><span class="badge bg-light text-dark border"><?= e($l['actor_type']) ?></span> <?= e($l['detail'] ?? $l['action']) ?></div>
                    <small class="text-muted"><?= fmt_date($l['created_at'], 'M d, Y g:i A') ?></small>
                </li>
            <?php endforeach; ?>
            </ul>
            </div>
        </div>
    </div>
</div>

<!-- Document preview -->
<div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header modal-pup"><h2 class="modal-title h5" id="pv-title">Preview</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body text-center">
                <img id="pv-img" class="img-fluid d-none" alt="Document preview">
                <iframe id="pv-pdf" class="d-none" title="PDF preview" style="width:100%;height:75vh;border:0"></iframe>
            </div>
            <div class="modal-footer"><a id="pv-dl" class="btn btn-outline-pup" href="#"><i class="bi bi-download"></i> Download</a><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
        </div>
    </div>
</div>
<script>
var all = document.getElementById('verify-all');

function updateVerifyAllState() {
    if (!all) return;
    // Do not allow bulk verification while any document is marked for correction,
    // including changes that have not yet been saved to the database.
    var hasUnsavedCorrection = Array.from(document.querySelectorAll('.doc-row')).some(function (row) {
        var selected = row.querySelector('.js-docstatus:checked');
        return selected && selected.value === 'Needs Correction';
    });
    all.disabled = hasUnsavedCorrection;
    all.title = hasUnsavedCorrection
        ? 'Save the document review after resolving all correction flags before using Verify all.'
        : '';
}

document.querySelectorAll('.doc-row').forEach(function (row) {
    var box = row.querySelector('.js-doccomment');
    function sync() {
        var on = row.querySelector('.js-docstatus:checked');
        var fix = on && on.value === 'Needs Correction';
        if (box) { box.classList.toggle('d-none', !fix); box.required = fix; }
        row.classList.toggle('needs-fix', fix);
        updateVerifyAllState();
    }
    row.querySelectorAll('.js-docstatus').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
});

if (all) { all.addEventListener('click', function () {
    // Extra guard in case the button is triggered programmatically.
    if (all.disabled) return;
    document.querySelectorAll('.js-docstatus[value="Verified"]').forEach(function (r) { r.checked = true; r.dispatchEvent(new Event('change')); });
    updateVerifyAllState();
}); }
</script>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>