<?php
require_once __DIR__ . '/../../config/config.php';
require_staff();

// All scholarships with their counts (grouped below, then paginated by card)
$all = db()->query(
    "SELECT s.id, s.title, s.provider, s.slots, s.deadline,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id) AS total_apps,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id AND a.status IN ('Submitted','Under Review')) AS to_review,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id AND EXISTS (SELECT 1 FROM application_documents d WHERE d.application_id = a.id AND d.status = 'Needs Correction')) AS waiting
     FROM scholarships s ORDER BY s.created_at DESC, s.id DESC"
)->fetchAll();

// Under "Local Government Scholarship", "Local Government Scholarship - Sto. Tomas" is grouped by its program name
$cards = [];
foreach ($all as $s) {
    $parts = preg_split('/\s+[-–—]\s+/u', trim((string)$s['title']), 2);
    if (mb_strtolower(trim((string)$s['provider'])) !== 'local government scholarship' || count($parts) !== 2) {
        $cards[] = $s + ['heading' => $s['title']];
        continue;
    }
    $key = 'p:' . mb_strtolower($parts[0]);
    $cards[$key] ??= ['heading' => $parts[0], 'slots' => 0, 'total_apps' => 0, 'to_review' => 0, 'waiting' => 0, 'towns' => []];
    foreach (['slots', 'total_apps', 'to_review', 'waiting'] as $f) { $cards[$key][$f] += (int)$s[$f]; }
    $cards[$key]['towns'][] = array_merge($s, ['heading' => $parts[1]]);
}

// ?program=... shows the municipality cards of that program
$program  = trim((string)($_GET['program'] ?? ''));
$selected = $program !== '' ? ($cards['p:' . mb_strtolower($program)] ?? null) : null;
$list     = $selected ? $selected['towns'] : array_values($cards);

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 12;
$pages   = max(1, (int)ceil(count($list) / $perPage));
if ($page > $pages) { $page = $pages; }
$rows    = array_slice($list, ($page - 1) * $perPage, $perPage);

$pageTitle = 'Monitor';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
/* Kulay lang. Maroon = gagawin ng staff, Gold = naghihintay sa student */
.badge.vs-review  { background:#7A1313; color:#fff; border:1px solid #7A1313; }
.badge.vs-waiting { background:#FBF0D2; color:#8A5A00; border:1px solid #EBD59A; }

/* Pagination, links at focus: walang blue */
.pagination .page-link { color:#7A1313; }
.pagination .page-link:hover { color:#5E0E0E; background:#F3EFE6; }
.pagination .page-item.active .page-link { background:#7A1313; border-color:#7A1313; color:#fff; }
.pagination .page-link:focus { box-shadow:0 0 0 .2rem rgba(224,160,48,.35); }
.monitor-card:focus-visible { outline:3px solid #E0A030; outline-offset:2px; }
</style>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 page-title mb-1"><?= $selected ? e($selected['heading']) : 'Monitor' ?></h1>
        <p class="text-muted mb-0">Select a <?= $selected ? 'municipality' : 'scholarship' ?> to see its applicants.</p>
    </div>
</div>

<?php if ($selected): ?>
    <a class="btn btn-sm btn-outline-secondary mb-3" href="<?= url('staff/monitoring/monitor.php') ?>"><i class="bi bi-arrow-left"></i> Back</a>
<?php endif; ?>

<?php if (!$rows): ?>
    <div class="panel text-center text-muted py-5">No scholarships yet.</div>
<?php else: ?>
<div class="row g-4">
    <?php foreach ($rows as $s):
        $isProgram = isset($s['towns']);
        $href = $isProgram ? url('staff/monitoring/monitor.php?program=' . urlencode($s['heading'])) : url('staff/applicants/applicants.php?id=' . (int)$s['id']);
    ?>
    <div class="col-md-6 col-lg-4">
        <a class="card monitor-card text-decoration-none h-100" href="<?= e($href) ?>">
            <div class="card-body">
                <h2 class="card-title h5"><?= e($s['heading']) ?></h2>
                <div class="d-flex gap-4 my-3">
                    <div><div class="num"><?= (int)$s['slots'] ?></div><div class="small text-muted">Total Available Slots</div></div>
                    <div><div class="num"><?= (int)$s['total_apps'] ?></div><div class="small text-muted">Submitted Applications</div></div>
                </div>
                <?php if ($s['to_review'] || $s['waiting']): ?>
                <div class="small">
                    <?php if ($s['to_review']): ?><span class="badge vs-review"><?= (int)$s['to_review'] ?> to review</span><?php endif; ?>
                    <?php if ($s['waiting']): ?><span class="badge vs-waiting"><?= (int)$s['waiting'] ?> waiting on student</span><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="card-footer bg-transparent small fw-semibold text-maroon"><?= $isProgram ? 'View municipalities' : 'View applicants' ?> <i class="bi bi-arrow-right-short"></i></div>
        </a>
    </div>
    <?php endforeach; ?>
</div>
<?php if ($pages > 1): ?>
<nav aria-label="Scholarships pagination" class="mt-4">
    <ul class="pagination justify-content-center mb-0">
        <?php for ($p = 1; $p <= $pages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= url('staff/monitoring/monitor.php?page=' . $p . ($selected ? '&program=' . urlencode($program) : '')) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>