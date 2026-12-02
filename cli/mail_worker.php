<?php
// Hastra: delivers queued email (core/mail_queue.php) in the background.
//
// Started by docker/entrypoint.sh as www-data and restarted whenever it
// exits. It checks a wake-up file every quarter second (touched by the web
// request that queued a message, so delivery starts almost at once, with no
// database traffic while idle) and the queue itself once a minute, for
// retries and for messages queued by another instance. It exits on its own
// after about 15 minutes so a long-lived process never accumulates state.
//
//   php cli/mail_worker.php           run the loop
//   php cli/mail_worker.php --once    deliver what is due now and exit
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(); }

require __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../PHPMailer/SMTP.php';
require_once __DIR__ . '/../PHPMailer/Exception.php';
require_once __DIR__ . '/../core/mail_queue.php';
if (is_file(__DIR__ . '/../core/telemetry.php')) require_once __DIR__ . '/../core/telemetry.php';

if (!astra_mail_queue_ready($conn)) { fwrite(STDERR, "mail worker: mail_queue table missing\n"); sleep(30); exit(1); }

if (in_array('--once', $argv, true)) { echo astra_mail_process_due($conn), " handled\n"; exit(0); }

fwrite(STDERR, 'mail worker: started, SMTP ' . MAIL_HOST . ':' . MAIL_PORT . ' (' . (MAIL_SECURE ?: 'plain') . ', auth ' . (MAIL_AUTH ? 'on' : 'off') . ")\n");
$stop_at   = time() + 900;
$next_poll = 0;
$seen_wake = (string) @file_get_contents(ASTRA_MAIL_WAKE_FILE);
while (time() < $stop_at) {
    $wake = (string) @file_get_contents(ASTRA_MAIL_WAKE_FILE);
    if ($wake !== $seen_wake || time() >= $next_poll) {
        $seen_wake = $wake;
        try {
            if (!mysqli_ping($conn)) { fwrite(STDERR, "mail worker: lost the database\n"); exit(1); }
            while (astra_mail_process_due($conn) > 0) { /* drain */ }
        } catch (Throwable $e) {
            fwrite(STDERR, 'mail worker: ' . $e->getMessage() . "\n");
            exit(1);
        }
        $next_poll = time() + 60;
    }
    usleep(250000);
}
