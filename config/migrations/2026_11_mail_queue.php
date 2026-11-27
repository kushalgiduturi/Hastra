<?php
// Outgoing email queue (Nov 2026): see core/mail_queue.php.
//
// Run it either way (idempotent, safe to repeat):
//   • php tools/run_migrations.php (also runs on every container start)
//   • php config/migrations/2026_11_mail_queue.php

$__astra_mailq_cli = PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__;
if (!$__astra_mailq_cli && !defined('ASTRA_MIGRATION_INCLUDE')) { http_response_code(404); exit(); }

function astra_migrate_mail_queue($conn, callable $out): void {
    $out("== mail queue");
    // payload: the envelope and the full MIME message, encrypted with the
    // database key. next_try_at drives delivery and retry back-off.
    $ok = mysqli_query($conn, "CREATE TABLE IF NOT EXISTS mail_queue (
        id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        payload      MEDIUMTEXT      NOT NULL,
        attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
        last_error   VARCHAR(255)    NULL,
        next_try_at  DATETIME        NOT NULL,
        created_at   DATETIME        NOT NULL,
        KEY idx_mail_queue_due (next_try_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $out($ok ? "  ok   mail_queue" : "  !!   mail_queue: " . mysqli_error($conn));
    if (!$ok) throw new RuntimeException('mail_queue table could not be created');
}

if ($__astra_mailq_cli) {
    define('ASTRA_MIGRATION_INCLUDE', true);
    require __DIR__ . '/../../core/db.php';
    astra_migrate_mail_queue($conn, function ($l) { echo $l, "\n"; });
}
