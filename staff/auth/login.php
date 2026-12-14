<?php
require_once __DIR__ . '/../../config/config.php';

if (current_staff()) {
    redirect('staff/scholarships/home.php');
}

$error = '';
$agreed = ($_POST['privacy_ack'] ?? '') === '1';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $pwd      = (string)($_POST['password'] ?? '');

    if (!$agreed) {
        $error = 'Please read the Data Privacy and Confidentiality Notice and confirm it before logging in.';
    } elseif (login_locked('staff', $username)) {
        $error = 'Too many failed attempts. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes and try again.';
    } else {
        $st = db()->prepare('SELECT * FROM staff WHERE username = ? AND is_active = 1');
        $st->execute([$username]);
        $u = $st->fetch();
        if ($u && password_verify($pwd, $u['password_hash'])) {
            clear_failed_logins('staff', $username);
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['staff_id']   = (int)$u['id'];
            $_SESSION['staff_name'] = $u['full_name'];
            redirect('staff/scholarships/home.php');
        }
        record_failed_login('staff', $username);
        $error = 'Incorrect username or password.';
    }
}

$pageTitle = 'OSAS Staff Log In';
$area = 'staff';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
/* Parehong style ng student page */
.auth-card { max-width:460px; margin:2rem auto 0; padding:2rem; }
.auth-card .logo { display:block; width:72px; height:72px; margin:0 auto .75rem; object-fit:contain; }
.auth-card .form-label { margin-bottom:.35rem; font-size:.9rem; font-weight:600; color:#3D3A34; }
.auth-card .form-control, .auth-card .form-select { min-height:44px; }
.auth-card .form-control:focus, .auth-card .form-select:focus { border-color:#E0A030; box-shadow:0 0 0 .2rem rgba(224,160,48,.25); }
.auth-card .btn-pup { min-height:44px; }
.auth-card a { color:#7A1313; }
.auth-card + p a { color:#7A1313; }
.auth-card .page-title { margin:0 0 .25rem; padding:0; border:0; font-size:1.5rem; color:#6B1A1A; }
.auth-head { text-align:center; margin-bottom:1.5rem; }
.auth-title { font-size:1.5rem; margin:0 0 .25rem; padding:0; border:0; color:#6B1A1A; }
.auth-sub { margin:0; font-size:.9rem; color:#5B5547; }
.auth-group { padding-bottom:.5rem; border-bottom:1px solid #E6E0D3; font-size:.8rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#7A1313; }
.auth-switch { margin-top:1.25rem; text-align:center; font-size:.9rem; }
#existing-scholarship-fields { margin-left:0; margin-right:0; padding:0; }

/* Data Privacy Notice */
.privacy-consent { border:1px solid #E6E0D3; border-radius:10px; padding:1.25rem; background:#fff; }
.privacy-consent-heading { display:flex; align-items:center; gap:.75rem; margin-bottom:1rem; }
.privacy-icon { flex:0 0 40px; height:40px; display:flex; align-items:center; justify-content:center; border-radius:50%; background:#FBF0D2; color:#7A1313; }
.privacy-consent-heading h2 { margin:0 0 .15rem; font-size:1.05rem; line-height:1.3; color:#6B1A1A; }
.privacy-consent-heading p { margin:0; font-size:.85rem; color:#5B5547; }
.privacy-scroll-box { height:260px; overflow-y:auto; padding:1rem 1.25rem; background:#FAF8F3; border:1px solid #E6E0D3; border-radius:8px; text-align:left; }
.privacy-scroll-box:focus { outline:2px solid #E0A030; outline-offset:1px; }
.privacy-scroll-box h3 { margin:1rem 0 .35rem; font-size:.95rem; line-height:1.4; color:#6B1A1A; }
.privacy-scroll-box h3:first-child { margin-top:0; }
.privacy-scroll-box p { margin:0 0 .5rem; font-size:.875rem; line-height:1.6; color:#3D3A34; }
.privacy-scroll-box .privacy-law-note { margin-top:1rem; font-style:italic; color:#5B5547; }
.privacy-end-marker { margin-top:.75rem; padding-top:.75rem; border-top:1px solid #E6E0D3; text-align:center; font-size:.85rem; font-weight:600; color:#256B3E; }
.privacy-scroll-hint { display:flex; gap:.5rem; margin:.75rem 0; font-size:.85rem; line-height:1.5; color:#8A5A00; }
.privacy-scroll-hint.is-complete { color:#256B3E; }
.privacy-check-row { display:flex; align-items:flex-start; gap:.65rem; margin:0; font-size:.875rem; line-height:1.55; cursor:pointer; }
.privacy-check-row input { flex:0 0 18px; width:18px; height:18px; margin:.15rem 0 0; accent-color:#7A1313; }

@media (max-width:576px) { .auth-card { padding:1.25rem; margin-top:1rem; } .privacy-consent { padding:1rem; } }
/* Compact na notice (pareho sa student at staff) */
.auth-card { padding:1.5rem; }
.privacy-consent { padding:.875rem; }
.privacy-consent-heading { gap:.6rem; margin-bottom:.6rem; }
.privacy-icon { flex-basis:30px; height:30px; font-size:.85rem; }
.privacy-consent-heading h2 { font-size:.92rem; }
.privacy-consent-heading p { font-size:.76rem; }
.privacy-scroll-box { height:140px; padding:.7rem .85rem; }
.privacy-scroll-box h3 { margin:.7rem 0 .2rem; font-size:.8rem; }
.privacy-scroll-box p { margin:0 0 .35rem; font-size:.76rem; line-height:1.5; }
.privacy-end-marker { margin-top:.5rem; padding-top:.5rem; font-size:.76rem; }
.privacy-scroll-hint { margin:.5rem 0; font-size:.76rem; }
.privacy-check-row { gap:.5rem; font-size:.78rem; line-height:1.45; }
.privacy-check-row input { flex-basis:15px; width:15px; height:15px; }
@media (max-width:576px) { .auth-card { padding:1.1rem; } }
</style>
<div class="panel auth-card">
    <div class="text-center mb-4">
        <img class="logo" src="<?= url('images/PUPLogo.png') ?>" alt="PUP Logo" onerror="this.style.display='none'">
        <h1 class="h4 page-title">OSAS Staff Log In</h1>
        <p class="text-muted small mb-0">Authorized personnel only</p>
    </div>
    <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="username">Username</label>
            <input class="form-control" id="username" name="username" required autofocus autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="mb-4">
            <label class="form-label" for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <section class="privacy-consent mt-4" aria-labelledby="privacy-title">
            <div class="privacy-consent-heading">
                <span class="privacy-icon"><i class="bi bi-shield-lock-fill"></i></span>
                <div><h2 id="privacy-title">Data Privacy &amp; Confidentiality Notice</h2><p>Please review this notice in full before logging in.</p></div>
            </div>
            <div class="privacy-scroll-box" id="privacyScrollBox" tabindex="0" role="region" aria-label="Data Privacy and Confidentiality Notice">
                <h3>1. Personal information you can access</h3>
                <p>As authorized OSAS personnel, you may view students’ names, birthdays, addresses, email addresses, academic details, scholarship records, and submitted documents.</p>
                <h3>2. Permitted use</h3>
                <p>Use this information only to perform your official duties, such as reviewing applications, verifying requirements, communicating with students, and forwarding complete applications to scholarship providers.</p>
                <h3>3. Confidentiality</h3>
                <p>Do not disclose, copy, photograph, download, or share student information with any unauthorized person. Share records with scholarship providers only through the official process.</p>
                <h3>4. Account security</h3>
                <p>Keep your username and password private, do not share your account, and log out when leaving your computer, especially on shared devices.</p>
                <h3>5. Reporting incidents</h3>
                <p>Report any suspected unauthorized access, loss, or disclosure of student information to the OSAS head or the University Data Protection Officer as soon as possible.</p>
                <h3>6. Continuing obligation</h3>
                <p>Your duty of confidentiality continues even after your assignment or employment ends, subject to University policy and the Data Privacy Act of 2012 (Republic Act No. 10173).</p>
                <div class="privacy-end-marker"><i class="bi bi-check2-circle"></i> End of Data Privacy &amp; Confidentiality Notice</div>
            </div>
            <div class="privacy-scroll-hint<?= $agreed ? ' is-complete' : '' ?>" id="privacyHint" aria-live="polite"><i class="bi <?= $agreed ? 'bi-check-circle-fill' : 'bi-info-circle' ?>"></i> <span id="privacyStatus"><?= $agreed ? 'Notice reviewed.' : 'Kindly read the entire notice to proceed.' ?></span></div>
            <label class="privacy-check-row" for="privacy_ack">
                <input type="checkbox" id="privacy_ack" name="privacy_ack" value="1" required <?= $agreed ? 'checked' : 'disabled' ?>>
                <span>I confirm that I have read and understood this Data Privacy and Confidentiality Notice, and I agree to protect the personal information of students.</span>
            </label>
        </section>
        <button class="btn btn-pup w-100 mt-4" id="loginBtn" <?= $agreed ? '' : 'disabled' ?>>Log In</button>
    </form>
    <p class="text-center small mt-3 mb-0"><a href="<?= url('index.php') ?>">&larr; Back to start</a></p>
</div>
<script>
(function () {
    var box = document.getElementById('privacyScrollBox');
    var check = document.getElementById('privacy_ack');
    var hint = document.getElementById('privacyHint');
    var btn = document.getElementById('loginBtn');
    box.addEventListener('scroll', function () {
        if (check.disabled && box.scrollTop + box.clientHeight >= box.scrollHeight - 12) {
            check.disabled = false;
            hint.classList.add('is-complete');
            hint.querySelector('i').className = 'bi bi-check-circle-fill';
            document.getElementById('privacyStatus').textContent = 'Notice reviewed. Please tick the box below to give your consent.';
        }
    });
    check.addEventListener('change', function () { btn.disabled = !check.checked; });
})();
</script>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>