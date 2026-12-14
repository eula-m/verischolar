<?php
/**
 * Gmail SMTP settings for sending Sign Up OTP verification emails.
 *
 * SETUP (already filled in):
 * Open config/config.php and add this one line near the top,
 * after its other require/define lines:
 *
 *   require_once __DIR__ . '/mail_config.php';
 *
 * This file is matched by the .htaccess rule that blocks .ini/.sql/.md/.log,
 * but it is still PHP source, so never commit your real App Password to a
 * public repository - keep this file local / out of version control.
 */

define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_ENCRYPTION', 'tls');                           // STARTTLS on port 587
define('MAIL_USERNAME', 'pupstc.verischolar@gmail.com');    // Gmail address
define('MAIL_PASSWORD', 'vvbxqbxwhkoddlri');                // 16-char Gmail App Password (spaces removed)
define('MAIL_FROM', 'pupstc.verischolar@gmail.com');
define('MAIL_FROM_NAME', 'VeriScholar - OSAS');

define('OTP_LENGTH', 6);
define('OTP_TTL_MINUTES', 10);
define('OTP_MAX_ATTEMPTS', 5);
define('OTP_RESEND_COOLDOWN_SECONDS', 60);
define('EMAIL_NOTIFICATIONS_ENABLED', true);   // false = website notifications lang
define('EMAIL_LOGO_URL', 'https://raw.githubusercontent.com/eula-m/verischolar-assets/main/PUPLogo.png');
define('APP_PUBLIC_URL', 'http://192.168.1.11:8083');