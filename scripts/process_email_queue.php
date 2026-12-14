<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/services/mailer.php';

$totalSent = 0;
$totalFailed = 0;

try {
    for ($i = 0; $i < 10; $i++) {
        $res = process_email_queue(100);
        $totalSent   += $res['sent'];
        $totalFailed += $res['failed'];
        if ($res['sent'] === 0 && $res['failed'] === 0) {
            break;
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Email queue error: ' . $e->getMessage() . "\n");
    exit(1);
}

echo sprintf("Processed email queue: %d sent, %d failed.\n", $totalSent, $totalFailed);