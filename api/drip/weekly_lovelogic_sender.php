<?php
/**
 * LoveLogic Weekly Broadcast Email Sender
 *
 * Sends the week-N email from /email-templates/lovelogic-weekly/ to all
 * verified, opted-in subscribers in email_signups. Idempotent per
 * (recipient, week_N) via the email_log.campaign column.
 *
 * Cron (Mondays 9 AM CT == 14:00 UTC), run as offda9 so it can read the
 * mode-600 mail secrets:
 *   0 14 * * 1 sudo -u offda9 /opt/cpanel/ea-php82/root/usr/bin/php /home/offda9/public_html/api/drip/weekly_lovelogic_sender.php >> ... 2>&1
 *
 * CLI flags:
 *   --week=N           Override calculated week number (1..33)
 *   --dry-run          Print plan, don't send
 *   --test-email=ADDR  Send only to ADDR (skips subscriber list, skips idempotency log)
 *   --preview=PATH     With --dry-run: write the rendered HTML to PATH and exit.
 *                      Lets a template change be inspected as the SUBSCRIBER will
 *                      receive it — through the real mdToHtml() + layout — instead
 *                      of being eyeballed as markdown. Combine with --test-email to
 *                      render with no database:
 *                        php weekly_lovelogic_sender.php --dry-run \
 *                            --test-email=preview@invalid --week=1 --preview=/tmp/w1.html
 *
 * The body renders through od9_email_layout() — the same branded shell the drip
 * sender uses — and ships via the unified od9_send_mail() (SMTP+DKIM on prod,
 * Mailtrap capture on local). One design source; no per-sender chrome.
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

// The founder's hold on od9's marketing mail (2026-11-30, until the manifesto is rewritten): while it is on, a run
// that could send ends here, before the database. --dry-run sends nothing and still runs (includes/email_hold.php).
require_once __DIR__ . '/../../includes/email_hold.php';
if (!in_array('--dry-run', array_slice($argv, 1), true)) {
    od9_email_hold('broadcast');
}

// Chapter macros ({{ch:ID}}) resolve from data/manifesto-map.json at send time.
require_once __DIR__ . '/../../includes/chapter_macros.php';

// ---- Config ----
const LAUNCH_DATE = '2026-06-01';   // First Monday send date (reset 2026-05-25)
const TOTAL_WEEKS = 33;
const FROM_EMAIL = 'noreply@offda9.com';
const FROM_NAME  = 'The OD9 Movement';
const REPLY_TO   = 'contact@offda9.com';
// Prod docroot path; anywhere else (local XAMPP, a checkout) the templates
// live at the repo root, two levels above this script: this file is
// api/drip/weekly_lovelogic_sender.php and the templates are
// email-templates/lovelogic-weekly/. The fallback is what makes
// --dry-run --test-email --preview work locally. Until 2026-11-08 it pointed
// beside this script, a path from the retired sync-local mirror, so every
// local preview said "No template found".
$_tplDir = '/home/offda9/public_html/email-templates/lovelogic-weekly/';
if (!is_dir($_tplDir)) $_tplDir = dirname(__DIR__, 2) . '/email-templates/lovelogic-weekly/';
define('TEMPLATE_DIR', $_tplDir);

// Shared DB config (defines DB_HOST, DB_NAME, DB_USER, DB_PASS, DB_PORT constants).
// getenv() doesn't see the shell's env vars under cron — use the canonical config.
// Path fallback: prod deploys this script to api/drip/ (../../config) but local
// XAMPP keeps it at htdocs root (./config).
$_dbConfig = __DIR__ . '/../../config/database.php';
if (!file_exists($_dbConfig)) $_dbConfig = __DIR__ . '/config/database.php';
require_once $_dbConfig;

// Unified mailer (od9_send_mail): Mailtrap on local-XAMPP, SMTP+DKIM on prod.
$_mailHelper = __DIR__ . '/../../includes/mail.php';
if (!file_exists($_mailHelper)) $_mailHelper = __DIR__ . '/includes/mail.php';
require_once $_mailHelper;

// Shared branded email shell (od9_email_layout) — the one design source.
$_layoutLib = __DIR__ . '/../../includes/email_layout.php';
if (!file_exists($_layoutLib)) $_layoutLib = __DIR__ . '/includes/email_layout.php';
require_once $_layoutLib;
// The signed unsubscribe link and its List-Unsubscribe header (TIER2 L149): the only builder of the link.
require_once dirname($_layoutLib) . '/unsubscribe_link.php';
// od9_drip_leftover_tokens(): a mail with a token left in it is refused, as the drip sender refuses one.
require_once dirname($_layoutLib) . '/drip_welcome.php';

// ---- CLI args ----
$opts = getopt('', ['week::', 'dry-run', 'test-email::', 'preview::']);
$forceWeek = isset($opts['week']) && $opts['week'] !== false ? (int)$opts['week'] : null;
$dryRun    = isset($opts['dry-run']);
$testEmail = $opts['test-email'] ?? null;
$preview   = ($opts['preview'] ?? null) ?: null;   // --preview with no value = ignore
if ($preview !== null && !$dryRun) {
    fwrite(STDERR, "[broadcast] --preview requires --dry-run; refusing to run.\n");
    exit(2);
}

// ---- Compute current week ----
$launch = new DateTime(LAUNCH_DATE);
$now    = new DateTime('now');
$daysSinceLaunch = (int)$launch->diff($now)->days * ($launch <= $now ? 1 : -1);
// No clamp (2026-07-11): min(TOTAL_WEEKS, ...) made every post-calendar Monday
// re-send week 33 forever. Past the calendar, $autoWeek exceeds TOTAL_WEEKS and
// the range check below exits cleanly (heartbeat still written by the cron
// wrapper); --week can still force a re-send of any past week.
$autoWeek = ($daysSinceLaunch >= 0)
    ? (int)floor($daysSinceLaunch / 7) + 1
    : 0;
$week = $forceWeek ?? $autoWeek;
if ($week < 1 || $week > TOTAL_WEEKS) {
    if ($forceWeek !== null) {  // operator typo on --week: loud failure
        fwrite(STDERR, "[broadcast] Forced week $week is out of range [1, " . TOTAL_WEEKS . "]\n");
        exit(1);
    }
    fwrite(STDERR, "[broadcast] Week $week is outside the calendar — complete or pre-launch; nothing to send.\n");
    exit(0);
}

// ---- Locate template ----
$pattern = sprintf('email-week-%02d-*.md', $week);
$matches = glob(TEMPLATE_DIR . $pattern);
if (empty($matches)) {
    fwrite(STDERR, "[broadcast] No template found for week $week (pattern: $pattern)\n");
    exit(2);
}
// Taking $matches[0] silently picks a winner when a week has more than one
// template, and glob() sorts by byte value — so a stale duplicate whose name
// sorts earlier wins forever, invisibly. Prod had exactly that: an April copy
// of week 27 named ...optional-'answer-this-like-a-brief'-prompts.md sorting
// ahead of the current one, so edits to the real template would never have
// reached a subscriber. Refuse instead of guessing.
if (count($matches) > 1) {
    fwrite(STDERR, "[broadcast] AMBIGUOUS: " . count($matches) . " templates match $pattern:\n");
    foreach ($matches as $m) {
        fwrite(STDERR, "  - " . basename($m) . "\n");
    }
    fwrite(STDERR, "[broadcast] Refusing to guess which one subscribers get. Remove the stale file.\n");
    exit(2);
}
$templateFile = $matches[0];
echo "[broadcast] week=$week template=" . basename($templateFile) . "\n";

// ---- Parse + render ----
$raw = file_get_contents($templateFile);
[$meta, $body] = parseTemplate($raw);
$subject = $meta['Subject'] ?? "OD9 Weekly: Week $week";
// Chapter citations are macros ({{ch:ch4}} -> "Ch.3") resolved from the registry
// at send time, so a renumber of the book is a registry sync, not an edit to 33
// templates (2026-11-08). A macro that names no chapter must never reach a
// subscriber: refuse the whole run rather than mail "{{ch:ch99}}".
$_unknownIds = [];
$body = od9_resolve_chapter_macros($body, $_unknownIds);
if ($_unknownIds) {
    fwrite(STDERR, "[broadcast] REFUSING: template cites unknown chapter id(s): "
        . implode(', ', array_unique($_unknownIds)) . "\n");
    exit(2);
}
// Render the markdown body into the shared branded shell. The layout footer's
// unsubscribe link is the {{unsubscribe_url}} token, resolved per recipient by
// personalize() to that address's signed link (TIER2 L149).
$html = od9_email_layout(mdToHtml($body), [
    'title'        => $subject,
    'transmission' => sprintf('%02d / %d', $week, TOTAL_WEEKS),
]);

// ---- Recipients ----
$pdo = null;
if ($testEmail) {
    $recipients = [['id' => 0, 'email' => $testEmail, 'first_name' => null, 'name' => null]];
    echo "[broadcast] TEST MODE - sending only to $testEmail (skipping db log)\n";
} else {
    $pdo = getDatabaseConnection();   // canonical connection (same as the drip sender)
    ensureCampaignColumn($pdo);
    $stmt = $pdo->query(
        "SELECT id, email, first_name, name FROM email_signups
         WHERE status = 'active' AND email_opt_in = 1 AND is_verified = 1"
    );
    $recipients = $stmt->fetchAll();
    echo "[broadcast] " . count($recipients) . " confirmed subscribers eligible\n";
}

if ($dryRun) {
    echo "[broadcast] DRY-RUN: subject={$subject}\n";
    echo "[broadcast] DRY-RUN: html_chars=" . strlen($html) . "\n";
    echo "[broadcast] DRY-RUN: recipients=" . count($recipients) . "\n";
    if ($preview !== null) {
        if (file_put_contents($preview, $html) === false) {
            fwrite(STDERR, "[broadcast] DRY-RUN: could not write preview to {$preview}\n");
            exit(1);
        }
        echo "[broadcast] DRY-RUN: preview written to {$preview}\n";
    }
    exit(0);
}

$campaign = sprintf('lovelogic_week_%02d', $week);
$sent = 0; $failed = 0; $skipped = 0;

foreach ($recipients as $r) {
    if (!$testEmail && wasAlreadySent($pdo, $r['email'], $campaign)) {
        $skipped++;
        continue;
    }
    $personalized = personalize($html, $r);
    // A token left in the mail is never sent (TIER2 L149 fix round): the layout's footer link is the
    // {{unsubscribe_url}} token, and a mail whose personalize() missed it would carry no working way out. The
    // same refusal as the drip sender's (od9_drip_leftover_tokens, includes/drip_welcome.php).
    $left = od9_drip_leftover_tokens($personalized);
    if ($left) {
        $failed++;
        $why = 'unresolved token(s): {{' . implode('}}, {{', $left) . '}}';
        fwrite(STDERR, "[broadcast] REFUSED one send: {$why}\n");
        if (!$testEmail) logSend($pdo, $r['email'], $subject, $campaign, 'failed', $why);
        continue;
    }
    // od9_send_mail supplies List-Unsubscribe-Post, X-Mailer, and Message-ID
    // itself, and handles SMTP+DKIM (prod) / Mailtrap capture (local).
    $unsub = od9_unsubscribe_header($r['email']);
    $ok = od9_send_mail($r['email'], $subject, $personalized, [
        'from_email'       => FROM_EMAIL,
        'from_name'        => FROM_NAME,
        'reply_to'         => REPLY_TO,
        'list_unsubscribe' => $unsub,
    ]);
    if ($ok) {
        $sent++;
        if (!$testEmail) logSend($pdo, $r['email'], $subject, $campaign, 'sent', null);
    } else {
        $failed++;
        if (!$testEmail) logSend($pdo, $r['email'], $subject, $campaign, 'failed', error_get_last()['message'] ?? 'unknown');
    }
}

echo "[broadcast] sent=$sent failed=$failed skipped=$skipped (campaign=$campaign)\n";

// ============================================================
// Helpers
// ============================================================

function parseTemplate(string $raw): array {
    $meta = [];
    if (preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $raw, $m)) {
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^\*\*([\w\s]+):\*\*\s*(.+)$/', $line, $kv)) {
                $meta[trim($kv[1])] = trim($kv[2]);
            }
        }
        $body = preg_replace('/^---\s*\n.*?\n---\s*\n/s', '', $raw, 1);
    } else {
        $body = $raw;
    }
    return [$meta, ltrim($body)];
}

/**
 * Tiny markdown -> HTML. Handles headings, bold, italic, code, links, lists,
 * paragraphs, hr. Sufficient for the LoveLogic emails which use simple MD.
 */
function mdToHtml(string $md): string {
    $md = str_replace("\r\n", "\n", $md);
    // Escape HTML first so we don't accidentally render user MD as HTML
    $h = htmlspecialchars($md, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Horizontal rules
    $h = preg_replace('/^---\s*$/m', '<hr>', $h);
    // Headings (longest first)
    $h = preg_replace('/^####\s+(.+)$/m', '<h4>$1</h4>', $h);
    $h = preg_replace('/^###\s+(.+)$/m',  '<h3>$1</h3>', $h);
    $h = preg_replace('/^##\s+(.+)$/m',   '<h2>$1</h2>', $h);
    $h = preg_replace('/^#\s+(.+)$/m',    '<h1>$1</h1>', $h);
    // Bold + italic (bold first - both use *)
    $h = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $h);
    $h = preg_replace('/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/s', '<em>$1</em>', $h);
    // Inline code
    $h = preg_replace('/`(.+?)`/', '<code>$1</code>', $h);
    // Links: [label](url)
    $h = preg_replace_callback('/\[(.+?)\]\(([^)]+)\)/', function ($m) {
        $label = $m[1];
        $url = $m[2];
        // Allow http/https/mailto only
        if (!preg_match('#^(https?:|mailto:)#i', $url)) {
            return $m[0];
        }
        return '<a href="' . $url . '">' . $label . '</a>';
    }, $h);
    // Bullet lists
    $h = preg_replace('/^[\-\*]\s+(.+)$/m', '<li>$1</li>', $h);
    $h = preg_replace('/(<li>.+<\/li>)(?:\n(<li>.+<\/li>))+/s', "<ul>\n$0\n</ul>", $h);
    // Blockquotes - lines starting with "> " (works on the escaped &gt; that
    // htmlspecialchars produced earlier in this function)
    $h = preg_replace('/^&gt;\s?(.*)$/m', '<blockquote>$1</blockquote>', $h);
    // Coalesce consecutive blockquote lines
    $h = preg_replace('/<\/blockquote>\n<blockquote>/', "\n", $h);
    // Paragraphs - wrap blocks separated by blank lines
    $blocks = preg_split('/\n{2,}/', $h);
    $blocks = array_map(function ($b) {
        $b = trim($b);
        if ($b === '') return '';
        if (preg_match('/^<(h\d|ul|ol|li|blockquote|hr|pre|table|div)/i', $b)) return $b;
        return '<p>' . str_replace("\n", '<br>', $b) . '</p>';
    }, $blocks);
    return implode("\n\n", array_filter($blocks));
}

function personalize(string $html, array $r): string {
    $name = $r['first_name'] ?? $r['name'] ?? 'Friend';
    return str_replace(
        ['{{NAME}}', '{{FIRST_NAME}}', '{{EMAIL}}', '{{unsubscribe_url}}'],
        [
            htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            urlencode($r['email']),
            htmlspecialchars(od9_unsubscribe_url($r['email']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ],
        $html
    );
}

function ensureCampaignColumn(PDO $pdo): void {
    // Add a campaign column to email_log if missing - used for idempotent
    // per-campaign-per-recipient delivery checking.
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM email_log LIKE 'campaign'")->fetchAll();
        if (empty($cols)) {
            $pdo->exec("ALTER TABLE email_log
                ADD COLUMN campaign VARCHAR(100) DEFAULT NULL,
                ADD INDEX idx_campaign_recipient (campaign, recipient)");
        }
    } catch (Exception $e) {
        fwrite(STDERR, "[broadcast] WARN: could not ensure campaign column: " . $e->getMessage() . "\n");
    }
}

function wasAlreadySent(PDO $pdo, string $email, string $campaign): bool {
    $stmt = $pdo->prepare(
        "SELECT 1 FROM email_log
         WHERE recipient = ? AND campaign = ? AND status = 'sent' LIMIT 1"
    );
    $stmt->execute([$email, $campaign]);
    return (bool)$stmt->fetchColumn();
}

function logSend(PDO $pdo, string $email, string $subject, string $campaign, string $status, ?string $err): void {
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO email_log (recipient, subject, status, sent_at, error_message, campaign)
             VALUES (?, ?, ?, NOW(), ?, ?)"
        );
        $stmt->execute([$email, $subject, $status, $err, $campaign]);
    } catch (Exception $e) {
        fwrite(STDERR, "[broadcast] WARN: log insert failed: " . $e->getMessage() . "\n");
    }
}
