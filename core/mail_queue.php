<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) { http_response_code(404); exit(); }
require_once __DIR__ . '/schema_cache.php';
// Hastra: outgoing email queue.
//
// Talking to the SMTP provider (connect, TLS, authenticate, deliver) takes one
// to several seconds, and it used to happen inside the request: signing in,
// signing up or resetting a password waited for it before the next page could
// load. When HASTRA_MAIL_QUEUE=1 (set in the Docker image), astra_mail_send()
// instead builds the finished message, stores it here encrypted, and returns
// at once; cli/mail_worker.php, started by docker/entrypoint.sh, delivers it a
// moment later.
//
// The queued row holds the complete MIME message exactly as PHPMailer would
// have sent it, encrypted with the app's database key (it can contain a
// one-time code and personal data), plus the envelope sender and recipients.
// A row is deleted as soon as it is delivered. Failures are retried with
// back-off and, after the last attempt, dropped and recorded in app_errors.
//
// Anything going wrong while queueing (no table yet, encryption failure, the
// variable unset, local XAMPP, the test suite) falls back to sending inside
// the request exactly as before, so mail is never lost to the queue itself.

const ASTRA_MAIL_MAX_ATTEMPTS = 6;
const ASTRA_MAIL_WAKE_FILE    = '/tmp/hastra-mail-wake';

function astra_mail_queue_enabled(): bool {
    return in_array(strtolower((string) getenv('HASTRA_MAIL_QUEUE')), ['1', 'true', 'yes', 'on'], true);
}

function astra_mail_queue_ready($conn): bool {
    return astra_schema_fact('table:mail_queue', function () use ($conn) {
        $r = mysqli_query($conn, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mail_queue'");
        return $r && mysqli_num_rows($r) > 0;
    });
}

// Builds the message and stores it for the worker. True when queued; false
// means the caller should send it directly instead.
function astra_mail_enqueue($conn, $mail): bool {
    if (!$conn || !astra_mail_queue_enabled() || !function_exists('astra_db_encrypt')) return false;
    try {
        if (!astra_mail_queue_ready($conn)) return false;
        if (!$mail->preSend()) return false;
        $mime       = $mail->getSentMIMEMessage();
        $sender     = $mail->Sender !== '' ? $mail->Sender : $mail->From;
        $recipients = array_keys($mail->getAllRecipientAddresses());
        if ($mime === '' || $sender === '' || !$recipients) return false;

        $payload = astra_db_encrypt(json_encode(['from' => $sender, 'to' => $recipients, 'mime' => $mime]));
        if (!is_string($payload) || $payload === '') return false;

        $stmt = mysqli_prepare($conn,
            "INSERT INTO mail_queue (payload, attempts, next_try_at, created_at) VALUES (?, 0, NOW(), NOW())");
        if (!$stmt) return false;
        mysqli_stmt_bind_param($stmt, 's', $payload);
        $ok = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if ($ok) @file_put_contents(ASTRA_MAIL_WAKE_FILE, uniqid('', true)); // wake the worker now instead of at its next poll
        return (bool) $ok;
    } catch (Throwable $e) {
        return false;
    }
}

// Delivers one decrypted queue entry over SMTP with the app's mail settings,
// the same way PHPMailer's own SMTP transport would. Throws on failure.
function astra_mail_deliver(array $entry): void {
    $smtp = new PHPMailer\PHPMailer\SMTP();
    $smtp->Timeout = 20;
    $secure = strtolower((string) MAIL_SECURE);
    $host   = ($secure === 'ssl' ? 'ssl://' : '') . MAIL_HOST;
    $helo   = parse_url(APP_URL, PHP_URL_HOST) ?: 'localhost';
    try {
        if (!$smtp->connect($host, MAIL_PORT, 20)) {
            $err = $smtp->getError();
            throw new RuntimeException('connect failed: ' . trim(($err['error'] ?? '') . ' ' . ($err['detail'] ?? '')));
        }
        if (!$smtp->hello($helo)) throw new RuntimeException('EHLO failed');
        if ($secure === 'tls') {
            if (!$smtp->startTLS()) throw new RuntimeException('STARTTLS failed');
            if (!$smtp->hello($helo)) throw new RuntimeException('EHLO after STARTTLS failed');
        }
        if (MAIL_AUTH && !$smtp->authenticate(MAIL_USER, MAIL_PASS)) {
            // Include the server's reply (e.g. "535 5.7.8 ..." or an account
            // or IP restriction notice); it never contains the password.
            $err = $smtp->getError();
            throw new RuntimeException('authentication failed for user ' . MAIL_USER
                . ' (password ' . strlen((string) MAIL_PASS) . ' chars, '
                . (str_starts_with((string) MAIL_PASS, 'xsmtpsib-') ? 'SMTP key format' : 'not an xsmtpsib- SMTP key') . '): '
                . trim(($err['smtp_code'] ?? '') . ' ' . ($err['error'] ?? '') . ' ' . ($err['detail'] ?? '')));
        }
        if (!$smtp->mail($entry['from'])) throw new RuntimeException('MAIL FROM rejected');
        $accepted = 0;
        foreach ($entry['to'] as $rcpt) if ($smtp->recipient($rcpt)) $accepted++;
        if ($accepted === 0) throw new RuntimeException('every recipient was rejected');
        if (!$smtp->data($entry['mime'])) throw new RuntimeException('DATA rejected');
        $smtp->quit();
    } finally {
        $smtp->close();
    }
}

// Delivers whatever is due. Returns how many rows it handled.
function astra_mail_process_due($conn, int $limit = 20): int {
    $sel = mysqli_prepare($conn, "SELECT id, payload, attempts FROM mail_queue
                                  WHERE next_try_at <= NOW() ORDER BY id LIMIT ?");
    if (!$sel) return 0;
    $limit = max(1, $limit);
    mysqli_stmt_bind_param($sel, "i", $limit);
    if (!mysqli_stmt_execute($sel)) return 0;
    $res = mysqli_stmt_get_result($sel);
    if (!$res) return 0;
    $rows = mysqli_fetch_all($res, MYSQLI_ASSOC);
    $done = 0;
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        // Claim the row by pushing its next try out first, so a second worker
        // (another instance) that read the same row skips it.
        $claim = mysqli_prepare($conn, "UPDATE mail_queue SET next_try_at = NOW() + INTERVAL 10 MINUTE
                                        WHERE id = ? AND next_try_at <= NOW()");
        mysqli_stmt_bind_param($claim, 'i', $id);
        mysqli_stmt_execute($claim);
        $mine = mysqli_stmt_affected_rows($claim) === 1;
        mysqli_stmt_close($claim);
        if (!$mine) continue;

        $plain = astra_db_decrypt($row['payload']);
        $entry = is_string($plain) ? json_decode($plain, true) : null;
        try {
            if (!is_array($entry) || empty($entry['from']) || empty($entry['to']) || empty($entry['mime'])) {
                throw new RuntimeException('unreadable queue entry');
            }
            astra_mail_deliver($entry);
            $del = mysqli_prepare($conn, "DELETE FROM mail_queue WHERE id = ?");
            mysqli_stmt_bind_param($del, 'i', $id);
            mysqli_stmt_execute($del);
            mysqli_stmt_close($del);
        } catch (Throwable $e) {
            $attempts = (int) $row['attempts'] + 1;
            // Visible in the host's logs (Render), not only in mail_queue.last_error.
            if (defined('STDERR')) {
                fwrite(STDERR, 'mail worker: delivery failed (queue id ' . $id . ', attempt ' . $attempts . ', '
                    . MAIL_HOST . ':' . MAIL_PORT . '): ' . $e->getMessage() . "\n");
            }
            if ($attempts >= ASTRA_MAIL_MAX_ATTEMPTS || !is_array($entry)) {
                $del = mysqli_prepare($conn, "DELETE FROM mail_queue WHERE id = ?");
                mysqli_stmt_bind_param($del, 'i', $id);
                mysqli_stmt_execute($del);
                mysqli_stmt_close($del);
                if (function_exists('astra_log_app_error')) {
                    astra_log_app_error($conn, 'server', 'Email could not be delivered after ' . $attempts . ' attempts: ' . $e->getMessage(), 'cli/mail_worker.php');
                }
            } else {
                $wait = min(1800, 30 * (2 ** ($attempts - 1))); // 30 s, 1, 2, 4, 8 min...
                $err  = substr($e->getMessage(), 0, 250);
                $upd  = mysqli_prepare($conn, "UPDATE mail_queue SET attempts = ?, last_error = ?,
                                               next_try_at = NOW() + INTERVAL ? SECOND WHERE id = ?");
                mysqli_stmt_bind_param($upd, 'isii', $attempts, $err, $wait, $id);
                mysqli_stmt_execute($upd);
                mysqli_stmt_close($upd);
            }
        }
        $done++;
    }
    return $done;
}
