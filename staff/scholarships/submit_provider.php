<?php
/**
 * Emails the applicant record (XLSX, with every document as pictures) to the scholarship provider,
 * then marks exactly those applicants as forwarded, records when it happened, and notifies the students.
 *
 * Never sent: applicants with a document that Needs Correction, and applicants that were already forwarded.
 * Forwarding is NOT an approval: nothing here marks a student as qualified or selected.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/applicants/record.php';
require_once __DIR__ . '/../../includes/services/mailer.php';
$staff = require_staff();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('staff/monitoring/monitor.php');
}
csrf_check();

$sid  = (int)($_POST['id'] ?? 0);
$sch  = find_or_404('scholarships', $sid, 'staff/monitoring/monitor.php', 'Scholarship not found.');
$back = 'staff/applicants/applicants.php?id=' . $sid;

$to    = trim((string)($_POST['email'] ?? ''));
$note  = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 2000);
$title = trim((string)preg_replace('/[\r\n]+/', ' ', (string)$sch['title']));

if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    flash('danger', 'Please enter a valid provider email address.');
    redirect($back);
}
if (!status_workflow_installed()) {
    flash('danger', 'Nothing was sent. Please run sql/update_status_workflow.sql on the database first.');
    redirect($back);
}

@set_time_limit(600);
@ini_set('memory_limit', '512M');

// Only one submission per scholarship at a time (a double click or a second tab must not send twice)
$lock = db()->prepare('SELECT pg_try_advisory_lock(?, ?)');
$lock->execute([7001, $sid]);
if (!$lock->fetchColumn()) {
    flash('warning', 'A submission for this scholarship is already in progress. Please wait for it to finish.');
    redirect($back);
}
register_shutdown_function(static function () use ($sid): void {
    try { db()->prepare('SELECT pg_advisory_unlock(?, ?)')->execute([7001, $sid]); } catch (Throwable $e) { /* released when the connection closes */ }
});

// Read AFTER the lock, so a submission that just finished is already visible
$all       = applicant_records($sid);
$held      = array_values(array_filter($all, fn($a) => !applicant_has_complete_requirements($a, $sid) && $a['status'] !== 'Forwarded to Providers'));
$eligible  = array_values(array_filter($all, fn($a) => applicant_has_complete_requirements($a, $sid) && $a['status'] !== 'Forwarded to Providers' && empty($a['forwarded_at'])));
if (!$eligible) {
    flash('warning', !$all
        ? 'Nothing was sent: this scholarship has no applicants yet.'
        : ($held
            ? 'Nothing was sent: the remaining applicants have incomplete or unverified requirements.'
            : 'Nothing was sent: every applicant was already forwarded to the provider.'));
    redirect($back);
}

// Gmail allows about 25 MB per message (attachments grow by about a third), so large lists are split
$parts = [[]];
$size  = 0;
foreach ($eligible as $a) {
    $w = record_weight($a);
    if ($size + $w > 15 * 1024 * 1024 && $parts[array_key_last($parts)]) {
        $parts[] = [];
        $size    = 0;
    }
    $parts[array_key_last($parts)][] = $a;
    $size += $w;
}

$columns   = record_columns($sid, $eligible);
$count     = count($parts);
$forwarded = 0;
$sent      = 0;
$failure   = '';

foreach ($parts as $i => $group) {
    $suffix = $count > 1 ? '_part' . ($i + 1) . 'of' . $count : '';
    $partNo = $count > 1 ? ' (Part ' . ($i + 1) . ' of ' . $count . ')' : '';
    $tmp    = tempnam(sys_get_temp_dir(), 'vsx');
    try {
        build_applicant_record($tmp, $sch, $group, $columns);

        $lines = [
            'Dear Scholarship Provider,',
            'Good day.',
            'The Office of Student Affairs and Services (OSAS) of the Polytechnic University of the Philippines – Sto. Tomas Campus '
                . 'respectfully forwards the applicant record for "' . $title . '"' . $partNo . '. The attached Excel file lists '
                . count($group) . ' applicant(s) together with their submitted requirements.',
        ];
        if ($note !== '') {
            $lines[] = "Note from OSAS:\n" . $note;
        }
        $lines[] = 'The attachment contains personal information. Please use it only for evaluating this scholarship, '
            . 'in line with the Data Privacy Act of 2012 (Republic Act No. 10173).';
        $lines[] = 'Thank you.';
        $lines[] = "Respectfully yours,\n" . $staff['full_name'] . "\nOffice of Student Affairs and Services\nPUP – Sto. Tomas Campus";

        $html = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:600px;color:#222">';
        foreach ($lines as $l) {
            $html .= '<p>' . nl2br(e($l)) . '</p>';
        }

        $mail          = create_mailer();
        $mail->Timeout = 120;
        $mail->addAddress($to);
        $mail->Subject = $title . $partNo;
        $mail->Body    = $html . '</div>';
        $mail->AltBody = implode("\n\n", $lines);
        $mail->addAttachment($tmp, record_filename($title, $suffix), 'base64', XLSX_MIME);
        $mail->send();
        $sent++;
    } catch (Throwable $ex) {
        error_log('VeriScholar provider submission failed: ' . $ex->getMessage());
        $failure = 'the email could not be sent. Check the address, the mail settings and the internet connection.';
        break;
    } finally {
        @unlink($tmp);
    }

    // Reached only after a successful send. The conditions are checked again in case something changed meanwhile.
    try {
        $pdo = db();
        $pdo->beginTransaction();
        $subIns = $pdo->prepare(
            'INSERT INTO provider_submissions (scholarship_id, submitted_by, provider_email, note, applicant_count) VALUES (?,?,?,?,?) RETURNING id, submitted_at'
        );
        $subIns->execute([$sid, (int)$staff['id'], $to, $note !== '' ? $note : null, count($group)]);
        $sub = $subIns->fetch();

        $upd = $pdo->prepare(
            "UPDATE applications SET status = 'Forwarded to Providers', forwarded_at = ?, forwarded_by = ?
             WHERE id = ? AND status <> 'Forwarded to Providers'
               AND NOT EXISTS (SELECT 1 FROM application_documents d WHERE d.application_id = applications.id AND d.status = 'Needs Correction')"
        );
        $item  = $pdo->prepare('INSERT INTO provider_submission_items (submission_id, application_id) VALUES (?,?)');
        $newly = [];
        foreach ($group as $a) {
            $upd->execute([$sub['submitted_at'], (int)$staff['id'], (int)$a['id']]);
            if ($upd->rowCount() === 1) {
                $item->execute([(int)$sub['id'], (int)$a['id']]);
                log_activity((int)$a['id'], 'staff', (int)$staff['id'], 'forwarded',
                    'OSAS forwarded this application to the scholarship provider on ' . date('M d, Y g:i A', strtotime($sub['submitted_at'])) . '.');
                $newly[] = $a;
            }
        }
        $pdo->prepare('UPDATE provider_submissions SET applicant_count = ? WHERE id = ?')->execute([count($newly), (int)$sub['id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('VeriScholar could not record a provider submission: ' . $ex->getMessage());
        $failure = 'the email was sent but the system could not mark the applicants as forwarded. Do not send again; contact the system administrator.';
        break;
    }

    // In the system and by email, only to the students that were really forwarded
    foreach ($newly as $a) {
        $forwarded++;
        try {
            notify((int)$a['student_id'], (int)$a['id'], 'forwarded', forwarded_message($title), 'Your documents have been forwarded: ' . $title);
        } catch (Throwable $ex) {
            error_log('VeriScholar forwarded notification failed: ' . $ex->getMessage());
        }
    }
}

$skipped = count($held);
$when    = date('M d, Y g:i A');
if ($failure !== '') {
    flash('danger', ($sent ? "Only $sent of $count emails were sent ($forwarded applicant(s) marked as forwarded): " : 'Nothing was sent and no status changed: ') . $failure);
} else {
    if ($forwarded > 0) {
        // Provider submission completes OSAS processing for this scholarship category.
        db()->prepare("UPDATE scholarships SET status='closed', reopened=0 WHERE id=?")->execute([$sid]);
    }
    flash('success', "Submitted $forwarded application(s) to $to on $when" . ($count > 1 ? " in $count emails" : '')
        . '. The students were notified.'
        . ($forwarded < count($eligible) ? ' ' . (count($eligible) - $forwarded) . ' changed meanwhile and were not marked as forwarded.' : '')
        . ($skipped ? " $skipped application(s) with a document needing correction were not included." : ''));
}
redirect($back);
