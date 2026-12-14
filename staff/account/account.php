<?php
require_once __DIR__ . '/../../config/config.php';
$me = require_staff(true);   // reachable while the first-login password change is pending
$forced  = (int)$me['must_change_password'] === 1;
$isAdmin = is_staff_admin($me);

$tab = (string)($_GET['tab'] ?? 'me');
if ($forced || !in_array($tab, ['me', 'staff', 'students'], true) || ($tab === 'staff' && !$isAdmin)) {
    $tab = 'me';
}
$errors = [];
$old = ['username' => '', 'full_name' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'change_password') {
        $cur = (string)($_POST['current'] ?? ''); $new = (string)($_POST['new'] ?? ''); $new2 = (string)($_POST['new2'] ?? '');
        if (!password_verify($cur, $me['password_hash'])) {
            $errors[] = 'Current password is incorrect.';
        } else {
            array_push($errors, ...password_errors($new));
            if ($new !== $new2) { $errors[] = 'New passwords do not match.'; }
            if ($new === $cur)  { $errors[] = 'Choose a password different from the current one.'; }
        }
        if (!$errors) {
            db()->prepare('UPDATE staff SET password_hash = ?, must_change_password = 0 WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            flash('success', 'Password changed.');
            redirect('staff/account/account.php');
        }
    } elseif ($forced) {
        $errors[] = 'Please change your password first.';
    } elseif ($action === 'add_staff') {
        if (!$isAdmin) {
            http_response_code(403);
            exit('Only OSAS administrators can manage staff accounts.');
        }
        $tab = 'staff';
        $old['username']  = trim((string)($_POST['username'] ?? ''));
        $old['full_name'] = trim((string)($_POST['full_name'] ?? ''));
        $role = ($_POST['role'] ?? 'staff') === 'admin' ? 'admin' : 'staff';
        $pwd = (string)($_POST['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9 _.\-]{3,50}$/', $old['username'])) { $errors[] = 'Username must be 3–50 characters (letters, numbers, spaces, . _ -).'; }
        if ($old['full_name'] === '' || mb_strlen($old['full_name']) > 120) { $errors[] = 'Please enter the staff member\'s full name.'; }
        array_push($errors, ...password_errors($pwd));
        if (!$errors) {
            $c = db()->prepare('SELECT COUNT(*) FROM staff WHERE LOWER(username) = LOWER(?)');
            $c->execute([$old['username']]);
            if ((int)$c->fetchColumn() > 0) { $errors[] = 'That username is already taken.'; }
        }
        if (!$errors) {
            db()->prepare('INSERT INTO staff (username, full_name, role, password_hash, must_change_password) VALUES (?,?,?,?,1)')
                ->execute([$old['username'], $old['full_name'], $role, password_hash($pwd, PASSWORD_DEFAULT)]);
            flash('success', 'OSAS account created. The new user must change the password at first login.');
            redirect('staff/account/account.php?tab=staff');
        }
    } elseif ($action === 'toggle_staff') {
        if (!$isAdmin) {
            http_response_code(403);
            exit('Only OSAS administrators can manage staff accounts.');
        }
        $sid = (int)($_POST['id'] ?? 0);
        if ($sid === (int)$me['id']) {
            flash('danger', 'You cannot deactivate your own account.');
        } else {
            db()->prepare('UPDATE staff SET is_active = 1 - is_active WHERE id = ?')->execute([$sid]);
            flash('success', 'Account updated.');
        }
        redirect('staff/account/account.php?tab=staff');
    } elseif ($action === 'reset_student') {
        $stu = db()->prepare('SELECT id, full_name FROM students WHERE id = ?');
        $stu->execute([(int)($_POST['id'] ?? 0)]);
        if ($row = $stu->fetch()) {
            $temp = 'Vs' . random_int(10000000, 99999999);
            db()->prepare('UPDATE students SET password_hash = ?, must_change_password = 1 WHERE id = ?')
                ->execute([password_hash($temp, PASSWORD_DEFAULT), $row['id']]);
            flash('success', 'Temporary password for ' . $row['full_name'] . ': ' . $temp . '  (shown once; the student will be prompted to change it on login).');
        }
        redirect('staff/account/account.php?tab=students&q=' . urlencode((string)($_POST['q'] ?? '')));
    }
}

$staffList = $students = [];
if ($tab === 'staff') {
    $staffList = db()->query('SELECT id, username, full_name, role, is_active, created_at FROM staff ORDER BY id')->fetchAll();
}
$q = trim((string)($_GET['q'] ?? ''));
if ($tab === 'students') {
    $sql = 'SELECT s.id, s.email, s.full_name, s.program, s.year_section, s.created_at,
                   s.has_existing_scholarship,
                   (SELECT COUNT(*) FROM applications a WHERE a.student_id=s.id) AS application_count
            FROM students s WHERE 1=1';
    $args = [];
    if ($q !== '') { $sql .= ' AND (s.full_name ILIKE ? OR s.email ILIKE ?)'; $args[] = '%' . $q . '%'; $args[] = '%' . $q . '%'; }
    $programFilter = trim((string)($_GET['program'] ?? ''));
    $yearFilter = trim((string)($_GET['year'] ?? ''));
    $scholarFilter = (string)($_GET['scholarship'] ?? '');
    if ($programFilter !== '') { $sql .= ' AND s.program=?'; $args[] = $programFilter; }
    if ($yearFilter !== '') { $sql .= ' AND s.year_section ILIKE ?'; $args[] = $yearFilter . '%'; }
    if ($scholarFilter === 'yes') { $sql .= ' AND s.has_existing_scholarship=1'; }
    elseif ($scholarFilter === 'no') { $sql .= ' AND COALESCE(s.has_existing_scholarship,0)=0'; }
    $programOptions = db()->query('SELECT DISTINCT program FROM students ORDER BY program')->fetchAll(PDO::FETCH_COLUMN);
    $yearOptions = db()->query("SELECT DISTINCT split_part(year_section, '-', 1) AS yr FROM students ORDER BY yr")->fetchAll(PDO::FETCH_COLUMN);
    $studentTotal = (int)db()->query('SELECT COUNT(*) FROM students')->fetchColumn();
    $stq = db()->prepare($sql . ' ORDER BY s.created_at DESC LIMIT 50');
    $stq->execute($args);
    $students = $stq->fetchAll();
}

$pageTitle = 'Account';
$area = 'staff';
$nav  = 'account';
require __DIR__ . '/../../includes/layout/header.php';
?>
<h1 class="h3 page-title mb-3">Account</h1>

<?php if ($forced): ?>
    <div class="alert alert-warning"><i class="bi bi-shield-exclamation"></i> This account still uses a default or temporary password. Please set a new password to continue.</div>
<?php endif; ?>
<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<ul class="nav nav-tabs mb-4 account-tabs">
    <li class="nav-item"><a class="nav-link <?= $tab === 'me' ? 'active' : '' ?>" href="<?= url('staff/account/account.php') ?>">My Account</a></li>
    <?php if (!$forced): ?>
    <?php if ($isAdmin): ?><li class="nav-item"><a class="nav-link <?= $tab === 'staff' ? 'active' : '' ?>" href="<?= url('staff/account/account.php?tab=staff') ?>">OSAS Accounts</a></li><?php endif; ?>
    <li class="nav-item"><a class="nav-link <?= $tab === 'students' ? 'active' : '' ?>" href="<?= url('staff/account/account.php?tab=students') ?>">Student Accounts</a></li>
    <?php endif; ?>
</ul>

<?php if ($tab === 'me'): ?>
<div class="row g-4">
    <div class="col-lg-5">
        <div class="panel">
            <h2 class="h5 mb-3">Profile</h2>
            <dl class="info-list info-list-wide mb-0"><dt>Name</dt><dd><?= e($me['full_name']) ?></dd><dt>Username</dt><dd><?= e($me['username']) ?></dd></dl>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="panel">
            <h2 class="h5 mb-3">Change Password</h2>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="change_password">
                <div class="mb-3"><label class="form-label" for="current">Current Password</label><input class="form-control" type="password" id="current" name="current" required autocomplete="current-password"></div>
                <div class="mb-3"><label class="form-label" for="new">New Password</label><input class="form-control" type="password" id="new" name="new" required autocomplete="new-password"><div class="form-text">At least 8 characters, one uppercase letter and two numbers.</div></div>
                <div class="mb-3"><label class="form-label" for="new2">Confirm New Password</label><input class="form-control" type="password" id="new2" name="new2" required autocomplete="new-password"></div>
                <button class="btn btn-pup">Update Password</button>
            </form>
        </div>
    </div>
</div>

<?php elseif ($tab === 'staff'): ?>
<div class="row g-4">
    <div class="col-lg-7">
        <div class="panel p-0"><div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($staffList as $s): ?>
                    <tr>
                        <td><?= e($s['full_name']) ?></td><td><?= e($s['username']) ?></td>
                        <td><span class="badge bg-light text-dark border"><?= e(ucfirst($s['role'] ?? 'staff')) ?></span></td>
                        <td><?= $s['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Deactivated</span>' ?></td>
                        <td class="text-end">
                            <?php if ((int)$s['id'] !== (int)$me['id']): ?>
                            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_staff"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                <button class="btn btn-sm btn-outline-secondary"><?= $s['is_active'] ? 'Deactivate' : 'Activate' ?></button></form>
                            <?php else: ?><span class="small text-muted">You</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div></div>
    </div>
    <div class="col-lg-5">
        <div class="panel">
            <h2 class="h5 mb-3">Add OSAS Account</h2>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="action" value="add_staff">
                <div class="mb-3"><label class="form-label" for="full_name">Full Name</label><input class="form-control" id="full_name" name="full_name" required maxlength="120" value="<?= e($old['full_name']) ?>"></div>
                <div class="mb-3"><label class="form-label" for="username">Username</label><input class="form-control" id="username" name="username" required maxlength="50" value="<?= e($old['username']) ?>"></div>
                <div class="mb-3">
                    <label class="form-label" for="role">Role</label>
                    <select class="form-select" id="role" name="role">
                        <option value="staff">Staff</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                <div class="mb-3"><label class="form-label" for="password">Temporary Password</label><input class="form-control" type="password" id="password" name="password" required autocomplete="new-password"><div class="form-text">The user must change it at first login.</div></div>
                <button class="btn btn-pup">Create Account</button>
            </form>
        </div>
    </div>
</div>

<?php else: ?>
<form class="panel mb-3" method="get">
    <input type="hidden" name="tab" value="students">
    <div class="row g-2">
        <div class="col-md-3"><input class="form-control" name="q" placeholder="Search student name or email" value="<?= e($q) ?>"></div>
        <div class="col-md-3"><select class="form-select" name="program"><option value="">All programs</option><?php foreach ($programOptions as $po): ?><option value="<?= e($po) ?>" <?= $programFilter === $po ? 'selected' : '' ?>><?= e($po) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><select class="form-select" name="year"><option value="">All years</option><?php foreach ($yearOptions as $yo): ?><option value="<?= e($yo) ?>" <?= $yearFilter === $yo ? 'selected' : '' ?>><?= e($yo) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><select class="form-select" name="scholarship"><option value="">Scholarship status</option><option value="yes" <?= $scholarFilter==='yes'?'selected':'' ?>>Has scholarship</option><option value="no" <?= $scholarFilter==='no'?'selected':'' ?>>No scholarship</option></select></div>
        <div class="col-md-2"><button class="btn btn-pup w-100">Filter</button></div></div>
</form>
<div class="panel p-0"><div class="table-responsive">
    <table class="table align-middle mb-0">
        <thead><tr><th>No.</th><th>Student</th><th>Program</th><th>Year and Section</th><th>Scholarship</th><th>Registered (<?= $studentTotal ?>)</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($students as $index => $s): ?>
            <tr>
                <td><?= $index + 1 ?></td>
                <td><div class="fw-semibold"><?= e($s['full_name']) ?></div><small class="text-muted"><?= e($s['email']) ?></small></td>
                <td><?= e($s['program']) ?></td><td><?= e($s['year_section']) ?></td><td><?= !empty($s['has_existing_scholarship']) ? 'Yes' : 'No' ?></td><td class="small"><?= fmt_date($s['created_at']) ?></td>
                <td class="text-end">
                    <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="reset_student"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="q" value="<?= e($q) ?>">
                        <button class="btn btn-sm btn-outline-secondary" data-confirm="Generate a temporary password for this student?">Reset Password</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$students): ?><tr><td colspan="7" class="text-center text-muted py-4">No students found.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div></div>
<p class="small text-muted mt-2">Showing up to 50 most recent matches.</p>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>