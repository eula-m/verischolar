<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/services/mailer.php';

$errors = [];
$notice = '';
$step = isset($_SESSION['pw_reset_otp_id']) ? 'verify' : 'email';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'send_code') {
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        } else {
            $q = db()->prepare('SELECT id, full_name, email FROM students WHERE LOWER(email)=? LIMIT 1');
            $q->execute([$email]);
            $student = $q->fetch();
            // Do not reveal whether an email is registered.
            $notice = 'If the email is registered, a password reset code has been sent.';
            if ($student) {
                $recent = db()->prepare("SELECT EXTRACT(EPOCH FROM (NOW()-last_sent_at)) FROM signup_otps WHERE LOWER(email)=LOWER(?) ORDER BY last_sent_at DESC LIMIT 1");
                $recent->execute([$email]);
                $elapsed = $recent->fetchColumn();
                if ($elapsed !== false && (float)$elapsed < OTP_RESEND_COOLDOWN_SECONDS) {
                    $errors[] = 'Please wait before requesting another reset code.';
                    $notice = '';
                    $step = 'email';
                } else {
                $otp = generate_otp();
                $payload = json_encode(['purpose'=>'password_reset','student_id'=>(int)$student['id'],'email'=>$student['email']], JSON_UNESCAPED_UNICODE);
                db()->prepare('DELETE FROM signup_otps WHERE LOWER(email)=LOWER(?)')->execute([$email]);
                $ins = db()->prepare('INSERT INTO signup_otps (email,otp_hash,payload,expires_at,last_sent_at) VALUES (?,?,?,?,NOW()) RETURNING id');
                $ins->execute([$email,password_hash($otp,PASSWORD_DEFAULT),$payload,date('Y-m-d H:i:s',time()+OTP_TTL_MINUTES*60)]);
                $id = (int)$ins->fetchColumn();
                try {
                    $mail = create_mailer();
                    $mail->addAddress($student['email'], $student['full_name']);
                    $mail->Subject = 'VeriScholar password reset code';
                    $mail->Body = '<p>Use this code to reset your VeriScholar password:</p><h2 style="letter-spacing:6px">'.e($otp).'</h2><p>This code expires in '.OTP_TTL_MINUTES.' minutes. If you did not request this, ignore this email.</p>';
                    $mail->AltBody = 'Your VeriScholar password reset code is '.$otp.'. It expires in '.OTP_TTL_MINUTES.' minutes.';
                    $mail->send();
                    $_SESSION['pw_reset_otp_id'] = $id;
                    $step = 'verify';
                } catch (Throwable $ex) {
                    db()->prepare('DELETE FROM signup_otps WHERE id=?')->execute([$id]);
                    error_log('VeriScholar password reset email failed: '.$ex->getMessage());
                    $errors[] = 'The reset email could not be sent right now. Please try again later.';
                    $notice = '';
                }
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'reset_password') {
        $id = (int)($_SESSION['pw_reset_otp_id'] ?? 0);
        $q = db()->prepare('SELECT * FROM signup_otps WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        $code = trim((string)($_POST['otp'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $password2 = (string)($_POST['password2'] ?? '');
        if (!$row || strtotime($row['expires_at']) < time()) {
            $errors[] = 'The reset code expired. Please request a new one.';
            unset($_SESSION['pw_reset_otp_id']);
            $step = 'email';
        } elseif ((int)$row['attempts'] >= OTP_MAX_ATTEMPTS) {
            db()->prepare('DELETE FROM signup_otps WHERE id=?')->execute([$id]);
            unset($_SESSION['pw_reset_otp_id']);
            $errors[] = 'Too many incorrect attempts. Request a new code.';
            $step = 'email';
        } elseif (!password_verify($code, $row['otp_hash'])) {
            db()->prepare('UPDATE signup_otps SET attempts=attempts+1 WHERE id=?')->execute([$id]);
            $errors[] = 'Incorrect reset code.';
            $step = 'verify';
        } else {
            array_push($errors, ...password_errors($password));
            if ($password !== $password2) { $errors[] = 'Passwords do not match.'; }
            if (!$errors) {
                $data = json_decode($row['payload'], true);
                db()->prepare('UPDATE students SET password_hash=?, must_change_password=0 WHERE id=?')
                    ->execute([password_hash($password,PASSWORD_DEFAULT),(int)$data['student_id']]);
                db()->prepare('DELETE FROM signup_otps WHERE id=?')->execute([$id]);
                unset($_SESSION['pw_reset_otp_id']);
                flash('success','Your password has been reset. You can now log in.');
                redirect('student/account/auth.php?tab=login');
            }
            $step = 'verify';
        }
    }
}
$pageTitle = 'Forgot Password';
$area = 'student';
$nav = 'login';
require __DIR__ . '/../../includes/layout/header.php';
?>
<div class="panel auth-card">
    <h1 class="h4 page-title">Forgot Password</h1>
    <p class="text-muted small">Reset your VeriScholar student account password.</p>
    <?php if ($notice): ?><div class="alert alert-info"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if ($step === 'email'): ?>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="send_code">
        <label class="form-label" for="email">Registered Email Address</label>
        <input class="form-control mb-3" type="email" id="email" name="email" required>
        <button class="btn btn-pup w-100">Send Reset Code</button>
    </form>
    <?php else: ?>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="reset_password">
        <label class="form-label" for="otp">Email Reset Code</label>
        <input class="form-control mb-3" id="otp" name="otp" inputmode="numeric" maxlength="<?= OTP_LENGTH ?>" required>
        <label class="form-label" for="password">New Password</label>
        <input class="form-control mb-3" type="password" id="password" name="password" required>
        <label class="form-label" for="password2">Confirm New Password</label>
        <input class="form-control mb-3" type="password" id="password2" name="password2" required>
        <button class="btn btn-pup w-100">Reset Password</button>
    </form>
    <?php endif; ?>
    <div class="auth-switch"><a href="<?= url('student/account/auth.php?tab=login') ?>">Back to Log In</a></div>
</div>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>
