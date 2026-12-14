<?php
require_once __DIR__ . '/../../config/config.php';
$me = require_student();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'clear_all') {
        db()->prepare('DELETE FROM notifications WHERE student_id = ?')->execute([(int)$me['id']]);
    } else {
        db()->prepare('UPDATE notifications SET is_read = 1 WHERE student_id = ? AND is_read = 0')
            ->execute([(int)$me['id']]);
    }
}
redirect('student/applications/my_applications.php');