<?php
/**
 * OD9 Drip Email Sender (cron, every 5 min)
 *
 * Walks od9_drip_enrollments WHERE status='active' AND next_send_at <= NOW(),
 * sends the current step's template via local exim, logs to od9_drip_log,
 * and advances current_step (or marks the enrollment 'completed' if no
 * further steps exist in the sequence).
 *
 * Cron suggested:
 *   asterisks/5 * * * *  /opt/cpanel/ea-php82/root/usr/bin/php
 *      /home/offda9/public_html/api/drip/sender.php
 *      >> /home/ultimaterage/od9-discord-bot/logs/drip_sender.log 2>&1
 *
 * Templates live at /home/offda9/public_html/email-templates/<template_name>.html
 * (these are the per-event HTML files Orion drafted: tier-theorist.html,
 * achievement-first.html, streak-7day.html, patreon-welcome.html, welcome-day0..14.html).
 *
 * Idempotency: each od9_drip_log row records a single send attempt. We don't
 * re-send a step we already sent; advancement happens on send-success only.
 *
 * Uses mail() with -f noreply@offda9.com so envelope-from aligns with the
 * From: header domain - keeps DMARC happy. Same approach as the
 * weekly_lovelogic_sender.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("CLI only.\n");
}

// No script prints a secret (founder, 2026-11-29). From here on, what this script prints passes through the
// secret filter. The repo keeps its copy in private/tools/, and the deploy maps that folder to ~/tools/ on the
// server, outside the docroot, where this walk up from the script's folder finds it (here it falls back to the
// master under ~/.claude). Only the command-line guard above runs first, so a web request is still refused
// before anything loads. Required by another file, the block leaves that process alone.
if (!debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)) (function () {
    for ($d = __DIR__, $p = null; $d !== $p; $p = $d, $d = dirname($d)) {
        if (is_file($f = $d . '/tools/secret_filter.php')) { require_once $f; return secret_filter_install(); }
    }
    $h = getenv('HOME') ?: getenv('USERPROFILE');
    if ($h && is_file($f = $h . '/.claude/skills/tools/secret_filter.php')) { require_once $f; return secret_filter_install(); }
    fwrite(STDERR, "secret_filter.php not found: this script's output is not filtered\n");
})();

// The drip's PHP errors go outside the docroot (TIER2 L216): error_log on the box is a relative name, so an error
// would land in a file named error_log in whatever folder the run stands in (includes/drip_error_log.php says why).
require_once __DIR__ . '/../../includes/drip_error_log.php';

// One run at a time (TIER2 L207): two runs that overlap select the same due step and mail it twice. Taken
// before the database loads; a run that finds it held exits here (includes/drip_run_lock.php says how).
require_once __DIR__ . '/../../includes/drip_run_lock.php';
od9_drip_run_lock('sender');

// The founder's hold on od9's marketing mail (2026-11-30, until the manifesto is rewritten): while it is on, this
// run ends here, before the database (includes/email_hold.php says why and how it is lifted).
require_once __DIR__ . '/../../includes/email_hold.php';
od9_email_hold('drip_sender');

require_once __DIR__ . '/../../config/database.php';

// Unified mailer — Brevo SMTP (port 2525) on prod, Mailtrap sandbox locally.
// Replaces the old raw mail()/exim path so drip mail is Brevo-DKIM-signed.
$_mailLib = __DIR__ . '/../../includes/mail.php';
if (!file_exists($_mailLib)) $_mailLib = __DIR__ . '/../../../includes/mail.php';
require_once $_mailLib;

// Shared branded email chrome — wraps each drip template fragment.
$_layoutLib = __DIR__ . '/../../includes/email_layout.php';
if (!file_exists($_layoutLib)) $_layoutLib = __DIR__ . '/../../../includes/email_layout.php';
require_once $_layoutLib;
// Chapter macros ({{ch:ID}} -> "Ch.3") resolve from data/manifesto-map.json at send
// time, so a renumber of the book is a registry sync, not an edit to the fragments.
require_once dirname($_layoutLib) . '/chapter_macros.php';
// Who may still be mailed, a template's own subject and preheader, the refusal of a leftover {{token}}, and
// personalize() (TIER2 L211; includes/drip_welcome.php says why).
require_once __DIR__ . '/../../includes/drip_welcome.php';
// The signed unsubscribe link and its List-Unsubscribe header (TIER2 L149): the only builder of the link.
require_once dirname($_layoutLib) . '/unsubscribe_link.php';

const FROM_EMAIL = 'noreply@offda9.com';
const FROM_NAME  = 'The OD9 Movement';
const REPLY_TO   = 'contact@offda9.com';
const TEMPLATE_DIR = '/home/offda9/public_html/email-templates/';
const MAX_PER_RUN = 50;

$pdo = getDatabaseConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$rows = $pdo->query(
    "SELECT en.enrollment_id, en.discord_user_id, en.email, en.sequence_name, en.current_step,
            es.first_name, es.id AS signup_id, es.status AS signup_status, es.email_opt_in AS signup_opt_in
     FROM od9_drip_enrollments en
     LEFT JOIN email_signups es ON es.email = en.email
     WHERE en.status = 'active'
       AND en.next_send_at IS NOT NULL
       AND en.next_send_at <= NOW()
     ORDER BY en.next_send_at ASC
     LIMIT " . MAX_PER_RUN
)->fetchAll(PDO::FETCH_ASSOC);

if (!$rows) {
    echo "[drip_sender] nothing due\n";
    exit(0);
}

echo "[drip_sender] processing " . count($rows) . " due enrollment(s)\n";
$sent = 0; $failed = 0; $completed = 0;

foreach ($rows as $en) {
    $enrId = (int)$en['enrollment_id'];
    try {
        // An address that unsubscribed gets nothing more, and its enrolment closes: unsubscribe.php marks only the
        // signup (TIER2 L211).
        if (od9_drip_signup_blocks($en)) {
            $u = $pdo->prepare("UPDATE od9_drip_enrollments SET status = 'unsubscribed', next_send_at = NULL WHERE enrollment_id = ?");
            $u->execute([$enrId]);
            echo "  enrollment $enrId: closed, its address has unsubscribed; nothing sent\n";
            continue;
        }

        // Look up the current step
        $st = $pdo->prepare(
            "SELECT st.step_id, st.template_name, st.subject, st.delay_hours,
                    s.sequence_id,
                    (SELECT COUNT(*) FROM od9_drip_steps WHERE sequence_id = s.sequence_id AND is_active = 1) AS total_steps,
                    (SELECT delay_hours FROM od9_drip_steps
                     WHERE sequence_id = s.sequence_id AND step_number = ? + 1 AND is_active = 1) AS next_delay
             FROM od9_drip_sequences s
             JOIN od9_drip_steps st ON st.sequence_id = s.sequence_id AND st.step_number = ?
             WHERE s.sequence_name = ? AND s.is_active = 1 AND st.is_active = 1
             LIMIT 1"
        );
        $st->execute([(int)$en['current_step'], (int)$en['current_step'], $en['sequence_name']]);
        $step = $st->fetch(PDO::FETCH_ASSOC);

        if (!$step) {
            // No step at this position - mark enrollment completed
            $u = $pdo->prepare("UPDATE od9_drip_enrollments SET status = 'completed', next_send_at = NULL WHERE enrollment_id = ?");
            $u->execute([$enrId]);
            $completed++;
            echo "  enrollment $enrId: marked completed (no step at position {$en['current_step']})\n";
            continue;
        }

        // Render template
        $templatePath = TEMPLATE_DIR . $step['template_name'] . '.html';
        if (!file_exists($templatePath)) {
            logSendAttempt($pdo, $en, $step, 'failed', "template not found: {$step['template_name']}.html");
            $failed++;
            echo "  enrollment $enrId: FAIL - template not found ({$step['template_name']}.html)\n";
            continue;
        }
        // Each template is now an inner-content fragment; the shared layout
        // supplies the head/logo/footer. personalize() then resolves tokens in
        // both the fragment and the layout footer ({{username}}, {{EMAIL}}, ...).
        $raw = file_get_contents($templatePath);
        if ($raw === false) {
            logSendAttempt($pdo, $en, $step, 'failed', "template unreadable: {$step['template_name']}.html");
            $failed++;
            echo "  enrollment $enrId: FAIL - template unreadable ({$step['template_name']}.html)\n";
            continue;
        }
        // A template may carry its own subject and preheader in its leading comments (TIER2 L211): the words a
        // subscriber sees ship with the deploy. The step's subject in the database is the fallback, and the log
        // records the subject actually sent.
        $parts = od9_drip_template_parts($raw);
        $fragment = $parts['body'];
        $step['subject'] = $parts['subject'] ?? $step['subject'];
        // A chapter macro naming no chapter must never reach a subscriber: this
        // send fails and is logged like a missing template; the enrollment waits.
        $unknownIds = [];
        $fragment = od9_resolve_chapter_macros($fragment, $unknownIds);
        if ($unknownIds) {
            $why = "unknown chapter id(s) in {$step['template_name']}.html: " . implode(', ', array_unique($unknownIds));
            logSendAttempt($pdo, $en, $step, 'failed', $why);
            $failed++;
            echo "  enrollment $enrId: FAIL - $why\n";
            continue;
        }
        $html = od9_drip_render($fragment, $step['subject'], $parts['preheader'], $en);
        // A token left in the mail is never sent (welcome-day3 once carried {{chapter:ch1}}, which nothing
        // resolves): the send fails and is logged like a missing template; the enrolment waits.
        $left = od9_drip_leftover_tokens($html);
        if ($left) {
            $why = "unresolved token(s) in {$step['template_name']}.html: {{" . implode('}}, {{', $left) . '}}';
            logSendAttempt($pdo, $en, $step, 'failed', $why);
            $failed++;
            echo "  enrollment $enrId: FAIL - $why\n";
            continue;
        }

        // Send via the unified Brevo-signed mailer.
        $unsub = od9_unsubscribe_header($en['email']);
        $ok = od9_send_mail($en['email'], $step['subject'], $html, [
            'from_email'       => FROM_EMAIL,
            'from_name'        => FROM_NAME,
            'reply_to'         => REPLY_TO,
            'list_unsubscribe' => $unsub,
        ]);

        if ($ok) {
            logSendAttempt($pdo, $en, $step, 'sent', null);
            // Advance: if a next step exists set next_send_at, else mark completed
            if ($step['next_delay'] !== null) {
                $u = $pdo->prepare(
                    "UPDATE od9_drip_enrollments
                     SET current_step = current_step + 1,
                         last_sent_at = NOW(),
                         next_send_at = DATE_ADD(NOW(), INTERVAL ? HOUR)
                     WHERE enrollment_id = ?"
                );
                $u->execute([(int)$step['next_delay'], $enrId]);
            } else {
                $u = $pdo->prepare(
                    "UPDATE od9_drip_enrollments
                     SET current_step = current_step + 1,
                         last_sent_at = NOW(),
                         next_send_at = NULL,
                         status = 'completed'
                     WHERE enrollment_id = ?"
                );
                $u->execute([$enrId]);
                $completed++;
            }
            $sent++;
            echo "  enrollment $enrId: sent {$step['template_name']} to {$en['email']}\n";
        } else {
            logSendAttempt($pdo, $en, $step, 'failed', error_get_last()['message'] ?? 'mail() returned false');
            $failed++;
            echo "  enrollment $enrId: FAIL - mail() returned false\n";
        }
    } catch (Exception $e) {
        echo "  enrollment $enrId: EXCEPTION " . $e->getMessage() . "\n";
        $failed++;
    }
}

echo "[drip_sender] done: sent=$sent failed=$failed completed=$completed\n";

// ============================================================
// Helpers
// ============================================================

// personalize() moved to includes/drip_welcome.php as od9_drip_personalize() (TIER2 L211), unchanged.

function logSendAttempt(PDO $pdo, array $en, array $step, string $status, ?string $err): void {
    try {
        $s = $pdo->prepare(
            "INSERT INTO od9_drip_log
                (enrollment_id, discord_user_id, email, sequence_name, step_number,
                 template_name, subject, status, sent_at, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)"
        );
        $s->execute([
            (int)$en['enrollment_id'],
            $en['discord_user_id'],
            $en['email'],
            $en['sequence_name'],
            (int)$en['current_step'],
            $step['template_name'],
            $step['subject'],
            $status,
            $err,
        ]);
    } catch (Exception $e) {
        fwrite(STDERR, "[drip_sender] WARN: log insert failed: " . $e->getMessage() . "\n");
    }
}
