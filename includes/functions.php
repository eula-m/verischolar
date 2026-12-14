<?php
declare(strict_types=1);

/**
 * VeriScholar shared bootstrap.
 * Keep this facade at includes/functions.php because config/config.php loads it.
 * Implementations are grouped by responsibility in the subfolders below.
 */
require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/helpers.php';
require_once __DIR__ . '/core/auth.php';
require_once __DIR__ . '/core/uploads.php';
require_once __DIR__ . '/core/notifications.php';
