<?php
require_once __DIR__ . '/../../config/config.php';
$me  = require_student();
$sid = (int)$me['id'];

$st = db()->prepare('SELECT * FROM fn_get_student_applications(?)');
$st->execute([$sid]);
$apps = $st->fetchAll();

$pageTitle = 'My Applications';
$area = 'student';
$nav  = 'applications';
require __DIR__ . '/../../includes/layout/header.php';
?>
<h1 class="h3 page-title mb-3">My Applications</h1>
<style>
  .app-card .badge.bg-info,
  .app-card .badge.text-bg-info {
    background-color: #FBF0D2 !important;
    color: #8A5A00 !important;
    border: 1px solid #EBD59A;
  }
</style>

<?php if (!$apps): ?>
    <div class="panel text-center text-muted py-5">
        You haven't applied for any scholarship yet.
        <div class="mt-3"><a class="btn btn-pup" href="<?= url('student/applications/home.php') ?>">Browse Scholarships</a></div>
    </div>
<?php else: ?>
<div class="row g-4">
    <?php foreach ($apps as $a): ?>
    <div class="col-md-6 col-lg-4">
        <div class="card app-card h-100">
            <div class="card-body d-flex flex-column">
                <h2 class="card-title h5 mb-2"><?= e($a['title']) ?></h2>
                <div class="small text-muted mb-2">Submitted <?= fmt_date($a['submitted_at'], 'M d, Y g:i A') ?></div>
                <div class="mb-2"><?= status_badge($a['status']) ?></div>
                <?php if ((int)$a['needs_fix'] > 0): ?>
                    <div class="small text-danger mb-2"><?= (int)$a['needs_fix'] ?> document(s) need correction</div>
                <?php endif; ?>
                <a class="btn btn-outline-pup mt-auto" href="<?= url('student/applications/application.php?id=' . (int)$a['id']) ?>">View Details</a>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>