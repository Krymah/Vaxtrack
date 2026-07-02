<?php
/**
 * CLI mailer test: php test_mailer.php [recipient@email.com]
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/mailer.php';

$to = $argv[1] ?? MAIL_USERNAME;

echo "VaxTrack mailer test\n";
echo "Host: " . MAIL_HOST . ':' . MAIL_PORT . ' (' . MAIL_ENCRYPTION . ")\n";
echo "User: " . MAIL_USERNAME . "\n";
echo "To:   {$to}\n\n";

$result = sendOtpEmail($to, 'Test Patient', '482916');

if ($result) {
    echo "SUCCESS — check inbox and spam folder.\n";
    exit(0);
}

echo "FAILED: " . mailerLastError() . "\n";
echo "\nIf you see SMTP 535, regenerate a Gmail App Password and save it in includes/mail.local.php\n";
exit(1);
