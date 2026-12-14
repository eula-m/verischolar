<?php
require_once __DIR__ . '/../../config/config.php';
$me  = require_student();
$sid = (int)$me['id'];
$id  = (int)($_GET['id'] ?? 0);
$sch = find_or_404('scholarships', $id, 'student/applications/home.php', 'Scholarship not found.');

// Already applied? Go to the existing application.
$ex = db()->prepare('SELECT id FROM applications WHERE student_id = ? AND scholarship_id = ?');
$ex->execute([$sid, $id]);
if ($existing = $ex->fetchColumn()) {
    flash('info', 'You have already applied for this scholarship. You can track it here.');
    redirect('student/applications/application.php?id=' . $existing);
}
if (!scholarship_accepting($sch)) {
    flash('warning', 'This scholarship is no longer accepting applications.');
    redirect('student/applications/home.php');
}

$requirements = requirements_by_scholarship($id)[$id] ?? [];

$form = [
    'student_no'      => (string)($me['student_no'] ?? ''),
    'full_name'       => $me['full_name'],
    'birthday'        => $me['birthday'],
    'street'          => '',
    'barangay'        => '',
    'city'            => '',
    'province'        => '',
    'address'         => '',
    'program_section' => trim($me['program'] . ' ' . $me['year_section']),
    'applicant_type'  => $sch['applicant_type'] === 'Both' ? '' : $sch['applicant_type'],
];
$errors = [];

/** Fetch official PSGC location data for server-side address validation. */
function verischolar_psgc_json(string $path): ?array
{
    static $cache = [];
    if (array_key_exists($path, $cache)) { return $cache[$path]; }
    $url = 'https://psgc.gitlab.io/api' . $path;
    $context = stream_context_create(['http' => [
        'timeout' => 8,
        'ignore_errors' => true,
        'header' => "Accept: application/json\r\nUser-Agent: VeriScholar/1.0\r\n",
    ]]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false) { return $cache[$path] = null; }
    $data = json_decode($body, true);
    return $cache[$path] = (is_array($data) ? $data : null);
}

function verischolar_location_key(string $value): string
{
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

/** Return an error if the typed locations are not a valid PSGC province > city > barangay chain. */
function verischolar_validate_address_locations(string $provinceName, string $cityName, string $barangayName): ?string
{
    $provinceRows = verischolar_psgc_json('/provinces.json');
    if ($provinceRows === null) {
        return 'The official Philippine location list is temporarily unavailable. Please try again before submitting.';
    }
    $province = null;
    foreach ($provinceRows as $row) {
        if (verischolar_location_key((string)($row['name'] ?? '')) === verischolar_location_key($provinceName)) {
            $province = $row;
            break;
        }
    }
    $isNcr = verischolar_location_key($provinceName) === 'metro manila';
    if (!$province && !$isNcr) {
        return 'Please enter a valid province from the suggested Philippine locations.';
    }

    $cityPath = $isNcr
        ? '/regions/130000000/cities-municipalities.json'
        : '/provinces/' . rawurlencode((string)$province['code']) . '/cities-municipalities.json';
    $cityRows = verischolar_psgc_json($cityPath);
    if ($cityRows === null) {
        return 'The official city/municipality list is temporarily unavailable. Please try again.';
    }
    $city = null;
    foreach ($cityRows as $row) {
        if (verischolar_location_key((string)($row['name'] ?? '')) === verischolar_location_key($cityName)) {
            $city = $row;
            break;
        }
    }
    if (!$city) {
        return 'Please enter a city or municipality that belongs to the selected province.';
    }

    $barangayRows = verischolar_psgc_json('/cities-municipalities/' . rawurlencode((string)$city['code']) . '/barangays.json');
    if ($barangayRows === null) {
        return 'The official barangay list is temporarily unavailable. Please try again.';
    }
    foreach ($barangayRows as $row) {
        if (verischolar_location_key((string)($row['name'] ?? '')) === verischolar_location_key($barangayName)) {
            return null;
        }
    }
    return 'Please enter a barangay that belongs to the selected city or municipality.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (['full_name', 'street', 'barangay', 'city', 'province', 'program_section', 'birthday'] as $k) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
        $form[$k] = preg_replace('/\s+/u', ' ', $form[$k]) ?? $form[$k];   // collapse double spaces
    }
    // Once saved, the student number stays as registered
    $form['student_no'] = trim((string)($me['student_no'] ?? '')) ?: trim((string)($_POST['student_no'] ?? ''));
    // The four address fields are stored together as one line: Street, Barangay, City/Municipality, Province
    $form['address'] = implode(', ', array_filter(
        [$form['street'], $form['barangay'], $form['city'], $form['province']],
        fn($v) => $v !== ''
    ));
    if ($sch['applicant_type'] === 'Both') {
        $form['applicant_type'] = (string)($_POST['applicant_type'] ?? '');
    }

    // Re-check the deadline at the moment of submission
    if (!scholarship_accepting($sch)) {
        flash('warning', 'The deadline has passed or applications were closed. Your application was not submitted.');
        redirect('student/applications/home.php');
    }

    // 1. Student information
    if ($form['full_name'] === '' || mb_strlen($form['full_name']) > 150) { $errors[] = 'Please enter your full name.'; }
    if (!preg_match('/^[A-Za-z0-9-]{4,30}$/', $form['student_no'])) {
        $errors[] = 'Please enter your student number (letters, numbers and dashes only).';
    } else {
        $dup = db()->prepare('SELECT 1 FROM students WHERE LOWER(student_no) = LOWER(?) AND id <> ?');
        $dup->execute([$form['student_no'], $sid]);
        if ($dup->fetchColumn()) { $errors[] = 'That student number is already used by another account. Please contact OSAS.'; }
    }
    // Age on today's date (Asia/Manila), from the complete birthdate: 18th birthday reached = may apply
    $age = age_on($form['birthday']);
    if ($age === null || $form['birthday'] < '1900-01-01') {
        $errors[] = 'Please enter a valid birthday (it cannot be a future date).';
    } elseif ($age < MIN_APPLICANT_AGE) {
        $errors[] = 'Only applicants who are ' . MIN_APPLICANT_AGE . ' years old and above can apply. Based on your birthday you are '
            . $age . ' years old today.';
    }
    foreach (['province' => 'province', 'city' => 'city / municipality', 'barangay' => 'barangay', 'street' => 'street (house no. and street name)'] as $k => $label) {
        if ($form[$k] === '') { $errors[] = "Please enter your $label."; }
    }
    if ($form['province'] !== '' && $form['city'] !== '' && $form['barangay'] !== '') {
        $addressLocationError = verischolar_validate_address_locations($form['province'], $form['city'], $form['barangay']);
        if ($addressLocationError !== null) { $errors[] = $addressLocationError; }
    }
    if (mb_strlen($form['address']) > 255) { $errors[] = 'Your address is too long. Please shorten it.'; }
    $ps = split_program_section($form['program_section']);
    if ($ps === null) { $errors[] = 'Please enter your program, year and section (example: BSIT 3-2).'; }
    if (!in_array($form['applicant_type'], ['New', 'Existing'], true)) { $errors[] = 'Please choose whether you are a new applicant or an existing scholar.'; }

    // 2. Documents - every requirement must have a valid file in the format OSAS configured
    $saved = [];
    foreach ($requirements as $r) {
        try {
            $saved[(int)$r['id']] = store_upload(uploaded_entry($_FILES['doc'] ?? null, $r['id']), $r['name'], $r['file_type']);
            // Rename automatically, e.g. "cor.png" -> "Dela Cruz_Certificate of Registration.png"
            $saved[(int)$r['id']]['original'] = renamed_upload_name($form['full_name'], $r['name'], $saved[(int)$r['id']]['original']);
        } catch (RuntimeException $ex2) {
            $errors[] = $ex2->getMessage();
        }
    }

    if (!$errors && $requirements) {
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE students SET student_no = ? WHERE id = ?')->execute([$form['student_no'], $sid]);
            $docsPayload = [];
            foreach ($requirements as $r) {
                $f = $saved[(int)$r['id']];
                $docsPayload[] = [
                    'requirement_id'   => (int)$r['id'],
                    'requirement_name' => $r['name'],
                    'file_type'        => $r['file_type'],
                    'original_name'    => $f['original'],
                    'stored_name'      => $f['stored'],
                    'mime_type'        => $f['mime'],
                    'size_bytes'       => $f['size'],
                ];
            }
            $call = $pdo->prepare('CALL sp_create_application(?,?,?,?,?,?,?,?,?,NULL)');
            $call->execute([
                $sid, $id, $form['applicant_type'], $form['full_name'], $form['birthday'],
                $form['address'], $ps[0], $ps[1], json_encode($docsPayload, JSON_UNESCAPED_UNICODE),
            ]);
            $appId = (int)$call->fetchColumn();

            notify($sid, $appId, 'received', status_notification('Submitted', $sch['title'])[1]);
            $pdo->commit();

            flash('success', 'Your scholarship application has been successfully submitted. You can monitor its progress through your My Applications page.');
            redirect('student/applications/my_applications.php');
        } catch (PDOException $ex2) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $errors[] = 'Something went wrong while saving your application. Please try again.';
        }
    }
    // Validation or save failed: remove files that were stored during this attempt
    foreach ($saved as $f) { delete_upload($f['stored']); }
    if ($errors) { $errors[] = 'Please attach your files again before submitting.'; }
}

$extraScripts = '<script src="' . url('assets/js/suggest.js') . '?v=' . APP_ASSET_VERSION . '"></script>'
              . '<script src="' . url('assets/js/address.js') . '?v=' . APP_ASSET_VERSION . '-addr2"></script>'
              . '<script src="' . url('assets/js/age_check.js') . '?v=' . APP_ASSET_VERSION . '"></script>';
$pageTitle = 'Application Form';
$area = 'student';
$nav  = 'home';
require __DIR__ . '/../../includes/layout/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('student/applications/home.php') ?>">Home</a></li>
        <li class="breadcrumb-item active">Application Form</li>
    </ol>
</nav>

<div class="panel">
    <h1 class="h4 page-title mb-3">Application Form</h1>

    <div class="sch-summary mb-4">
        <div class="h5 mb-1"><?= e($sch['title']) ?></div>
        <?php if ($d = optional_text($sch['description'])): ?><p class="text-muted mb-2 pre-line"><?= e($d) ?></p><?php endif; ?>
        <div class="small"><i class="bi bi-calendar-event"></i> Application Deadline: <strong><?= fmt_date($sch['deadline'], 'F d, Y') ?></strong></div>
    </div>

    <?php if ($errors): ?>
        <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <?php if (!$requirements): ?>
        <div class="alert alert-warning">OSAS has not listed any requirements for this scholarship yet. Please check back later.</div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" id="applyForm" novalidate>
        <?= csrf_field() ?>

        <h2 class="h6 fw-bold text-uppercase text-muted">Student Information</h2>
        <div class="row g-3 mb-4">
            <div class="col-12">
                <label class="form-label" for="student_no">Student No.</label>
                <input class="form-control" id="student_no" name="student_no" required maxlength="30" value="<?= e($form['student_no']) ?>" <?= trim((string)($me['student_no'] ?? '')) !== '' ? 'readonly' : '' ?>>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="full_name">Full Name</label>
                <input class="form-control" id="full_name" name="full_name" required maxlength="150" value="<?= e($form['full_name']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="birthday">Birthday</label>
                <input class="form-control" type="date" id="birthday" name="birthday" required value="<?= e((string)$form['birthday']) ?>"
                       min="1900-01-01" max="<?= e(min_age_cutoff()) ?>" data-today="<?= e(date('Y-m-d')) ?>" data-min-age="<?= MIN_APPLICANT_AGE ?>"
                       aria-describedby="age-check">
                <div class="age-check" id="age-check" aria-live="polite"></div>
                <div class="form-text">Applicants must be at least <?= MIN_APPLICANT_AGE ?> years old (born on or before <?= fmt_date(min_age_cutoff(), 'F j, Y') ?>).</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="program_section">Program, Year and Section</label>
                <input class="form-control" id="program_section" name="program_section" required maxlength="140" value="<?= e($form['program_section']) ?>" placeholder="Example: BSIT 3-2">
            </div>
            <div class="col-12"><div class="form-label mb-0">Address <span class="text-muted small fw-normal">(start typing and pick a suggestion)</span></div></div>
            <div class="col-md-3">
                <label class="form-label small" for="province">Province</label>
                <input class="form-control" id="province" name="province" required maxlength="60" value="<?= e($form['province']) ?>" placeholder="e.g. Laguna" data-addr="province">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="city">City / Municipality</label>
                <input class="form-control" id="city" name="city" required maxlength="80" value="<?= e($form['city']) ?>" placeholder="e.g. Calamba" data-addr="city">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="barangay">Barangay</label>
                <input class="form-control" id="barangay" name="barangay" required maxlength="80" value="<?= e($form['barangay']) ?>" placeholder="e.g. Real" data-addr="barangay">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="street">Street / House No.</label>
                <input class="form-control" id="street" name="street" required maxlength="100" value="<?= e($form['street']) ?>" placeholder="e.g. 123 Rizal St." autocomplete="street-address">
            </div>
            <?php if ($sch['applicant_type'] === 'Both'): ?>
            <div class="col-12">
                <div class="form-label">I am applying as</div>
                <div class="d-flex flex-wrap gap-4">
                    <div class="form-check"><input class="form-check-input" type="radio" name="applicant_type" id="at_new" value="New" <?= $form['applicant_type'] === 'New' ? 'checked' : '' ?> required><label class="form-check-label" for="at_new">New scholarship applicant</label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="applicant_type" id="at_ex" value="Existing" <?= $form['applicant_type'] === 'Existing' ? 'checked' : '' ?>><label class="form-check-label" for="at_ex">Existing scholar</label></div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <h2 class="h6 fw-bold text-uppercase text-muted">Requirements</h2>
        <p class="small text-muted">Upload one file for each requirement, in the format shown. Maximum <?= (int)(MAX_UPLOAD_BYTES / 1048576) ?> MB per file. Make sure scans are clear and readable.</p>
        <div class="d-grid gap-3">
            <?php foreach ($requirements as $i => $r): $ft = FILE_TYPES[$r['file_type']]; ?>
            <div class="doc-row">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <div class="fw-semibold req-label"><?= ($i + 1) . '. ' . e($r['name']) ?></div>
                        <small class="text-muted">Accepted format: <strong><?= e($ft['label']) ?></strong></small>
                    </div>
                    <div class="text-end">
                        <input class="visually-hidden upload-input" type="file" id="doc<?= (int)$r['id'] ?>" name="doc[<?= (int)$r['id'] ?>]"
                               accept="<?= e($ft['accept']) ?>" data-max="<?= MAX_UPLOAD_BYTES ?>" data-ext="<?= e(implode(',', $ft['ext'])) ?>" data-label="<?= e($ft['label']) ?>">
                        <label class="btn btn-outline-pup btn-sm" for="doc<?= (int)$r['id'] ?>"><i class="bi bi-upload"></i> Upload</label>
                        <div class="file-name small text-muted mt-1">No file chosen</div>
                    </div>
                </div>
                <div class="file-error small text-danger mt-1 d-none"></div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-pup btn-lg px-5" id="applySubmit">SUBMIT</button>
            <a class="btn btn-outline-secondary btn-lg" href="<?= url('student/applications/home.php') ?>">Cancel</a>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>