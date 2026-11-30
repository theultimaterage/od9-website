<?php
declare(strict_types=1);

/**
 * od9's welcome drip (TIER2 L211, 2026-11-30): includes/drip_welcome.php, the 8 welcome mails, and their wiring in
 * api/drip/event_processor.php and api/drip/sender.php.
 *
 * 1. Helpers: a template's leading subject and preheader comments; the leftover-token finder; the unsubscribe rule.
 * 2. The 8 welcome mails (the welcome steps' template names, read from od9_drip_steps on the box 2026-11-30): each
 *    has a subject (at most 60 characters, a statement) and a preheader; carries nothing from the manifesto (the
 *    founder, 2026-11-30: the drips "have to be modified considering the fact that they're based on a manifesto made
 *    largely from hallucinated garbage"), and no [VERIFY] placeholder; renders through the real layout and the real
 *    personalize() with no token left, the first name, the address's unsubscribe link and the preheader; links only to
 *    allowed hosts over https, and every offda9.com link names a page the repo serves.
 * 3. Enrolment, against the local MySQL in TEMPORARY tables that shadow the real ones for this connection only
 *    (shapes as read on the box 2026-11-30, discord_user_id NOT NULL and unique with the sequence): only confirmed,
 *    opted-in, active signups whose address has no welcome enrolment are enrolled, keyed signup:<id>, due after step
 *    0's delay; a second run enrols nothing; no active step 0 enrols nothing and says why.
 * 4. Wiring: event_processor.php enrols before its early exit and exits with the enrolment's code; sender.php selects
 *    the signup's state, closes an unsubscribed address's enrolment, takes the template's subject and refuses a
 *    leftover token, all before it sends.
 *
 * Run: php tests/test_drip_welcome.php (exit 0 = every check passed). The deploy runs it among the "site provers".
 */

// No script prints a secret (founder, 2026-11-29): what this test prints passes through the filter too. tests/
// never deploys, so here the walk falls back to the master under ~/.claude.
if (!debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)) (function () {
    for ($d = __DIR__, $p = null; $d !== $p; $p = $d, $d = dirname($d)) {
        if (is_file($f = $d . '/tools/secret_filter.php')) { require_once $f; return secret_filter_install(); }
    }
    $h = getenv('HOME') ?: getenv('USERPROFILE');
    if ($h && is_file($f = $h . '/.claude/skills/tools/secret_filter.php')) { require_once $f; return secret_filter_install(); }
    fwrite(STDERR, "secret_filter.php not found: this script's output is not filtered\n");
})();

$root = dirname(__DIR__);
require_once $root . '/includes/drip_welcome.php';
require_once $root . '/includes/email_layout.php';
require_once $root . '/includes/chapter_macros.php';

const WELCOME_TEMPLATES = ['welcome-day0', 'welcome-day1', 'welcome-day3', 'welcome-day5', 'welcome-day7',
                           'welcome-day10', 'welcome-day12', 'welcome-day14'];
const MANIFESTO_MARKS = ['manifesto', 'framework.php', '{{ch:', '{{chapter:', 'creed', 'great filter', 'coordination',
                         '[verify'];
const LINK_HOSTS = ['offda9.com', 'discord.gg', 'www.youtube.com', 'www.patreon.com'];

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS $name\n";
    } else {
        $failed++;
        echo "FAIL $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}

/** True when the repo serves this offda9.com path: a file, a folder's index.php, or an .htaccess rewrite of it. */
function siteServes(string $root, string $path): bool
{
    $path = trim($path, '/');
    if ($path === '') {
        return is_file("$root/index.php");
    }
    if (is_file("$root/$path") || is_file("$root/$path/index.php") || is_file("$root/$path.php")) {
        return true;
    }
    $ht = is_file("$root/.htaccess") ? file_get_contents("$root/.htaccess") : false;
    return is_string($ht) && preg_match('/^\s*RewriteRule\s+\^' . preg_quote($path, '/') . '\/?\$/m', $ht) === 1;
}

// 1. Helpers -------------------------------------------------------------------------------------------------------
$p = od9_drip_template_parts("<!-- subject: Hello there -->\n<!-- preheader: The line under it -->\n<p>Body</p>\n");
check('parts: the subject is read', $p['subject'] === 'Hello there', var_export($p['subject'], true));
check('parts: the preheader is read', $p['preheader'] === 'The line under it', var_export($p['preheader'], true));
check('parts: the body keeps no comment', $p['body'] === "<p>Body</p>\n", var_export($p['body'], true));
$p = od9_drip_template_parts('<p>No comments</p>');
check('parts: no comments, no subject, the body untouched',
    $p['subject'] === null && $p['preheader'] === null && $p['body'] === '<p>No comments</p>');
$p = od9_drip_template_parts("<p>x</p>\n<!-- subject: late -->");
check('parts: a comment after the body is not a subject', $p['subject'] === null);

check('tokens: finds {{chapter:ch1}}', od9_drip_leftover_tokens('a {{chapter:ch1}} b') === ['chapter:ch1']);
check('tokens: finds a spaced token', od9_drip_leftover_tokens('{{ username }}') === ['username']);
check('tokens: none in plain HTML with CSS braces', od9_drip_leftover_tokens('<p style="a{b:c}">x</p>') === []);

check('blocks: no signup row is not a block', od9_drip_signup_blocks(['signup_id' => null]) === false);
check('blocks: active and opted in may be mailed',
    od9_drip_signup_blocks(['signup_id' => 5, 'signup_status' => 'active', 'signup_opt_in' => 1]) === false);
check('blocks: PDO strings, active and opted in may be mailed',
    od9_drip_signup_blocks(['signup_id' => '5', 'signup_status' => 'active', 'signup_opt_in' => '1']) === false);
check('blocks: unsubscribed is a block',
    od9_drip_signup_blocks(['signup_id' => 5, 'signup_status' => 'unsubscribed', 'signup_opt_in' => 0]) === true);
check('blocks: active but opted out is a block',
    od9_drip_signup_blocks(['signup_id' => 5, 'signup_status' => 'active', 'signup_opt_in' => 0]) === true);

// 2. The 8 welcome mails -------------------------------------------------------------------------------------------
foreach (WELCOME_TEMPLATES as $t) {
    $path = "$root/email-templates/$t.html";
    $raw = is_file($path) ? file_get_contents($path) : false;
    check("$t: exists", is_string($raw));
    if (!is_string($raw)) {
        continue;
    }
    $parts = od9_drip_template_parts($raw);
    $subject = (string) $parts['subject'];
    check("$t: a subject of at most 60 characters, a statement",
        $subject !== '' && mb_strlen($subject) <= 60 && strpos($subject, '?') === false, $subject);
    check("$t: a preheader", (string) $parts['preheader'] !== '');
    $lower = strtolower($raw);
    $marks = array_values(array_filter(MANIFESTO_MARKS, static fn (string $m): bool => strpos($lower, $m) !== false));
    check("$t: nothing from the manifesto and no [VERIFY] (the founder, 2026-11-30)", $marks === [], implode(', ', $marks));
    $unknown = [];
    $body = od9_resolve_chapter_macros($parts['body'], $unknown);
    check("$t: no chapter macro", $unknown === [] && $body === $parts['body']);
    $html = od9_drip_render($body, $subject, $parts['preheader'], ['first_name' => 'Sam', 'email' => 'sam+od9@example.com']);
    $left = od9_drip_leftover_tokens($html);
    check("$t: renders with no token left", $left === [], implode(', ', $left));
    check("$t: greets by the first name", strpos($html, 'Sam') !== false);
    check("$t: its unsubscribe link carries the address encoded, '+' included",
        strpos($html, 'unsubscribe.php?email=sam%2Bod9%40example.com') !== false
        && strpos($html, 'unsubscribe.php?email=sam+od9@') === false);
    check("$t: carries the preheader",
        strpos($html, htmlspecialchars((string) $parts['preheader'], ENT_QUOTES, 'UTF-8')) !== false);
    preg_match_all('/href="([^"]+)"/', $parts['body'], $m);
    check("$t: links somewhere", count($m[1]) > 0);
    foreach ($m[1] as $url) {
        $host = (string) parse_url($url, PHP_URL_HOST);
        check("$t: $url is https on an allowed host", in_array($host, LINK_HOSTS, true) && str_starts_with($url, 'https://'));
        if ($host === 'offda9.com') {
            check("$t: the repo serves $url", siteServes($root, (string) parse_url($url, PHP_URL_PATH)));
        }
    }
}

// 3. Enrolment, in temporary tables over the local MySQL ------------------------------------------------------------
require_once $root . '/config/database.php';
$pdo = null;
$why = '';
try {
    $pdo = getDatabaseConnection();
} catch (Throwable $e) {
    $why = $e->getMessage();
}
check('db: the local database answers', $pdo instanceof PDO, $why);
if ($pdo instanceof PDO) {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TEMPORARY TABLE email_signups (id INT PRIMARY KEY, email VARCHAR(255) NOT NULL,
        first_name VARCHAR(100) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
        is_verified TINYINT(1) NOT NULL DEFAULT 0, email_opt_in TINYINT(1) NOT NULL DEFAULT 0,
        discord_user_id VARCHAR(50) NULL)");
    $pdo->exec("CREATE TEMPORARY TABLE od9_drip_sequences (sequence_id INT PRIMARY KEY, sequence_name VARCHAR(100) NOT NULL,
        trigger_type VARCHAR(50) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TEMPORARY TABLE od9_drip_steps (step_id INT AUTO_INCREMENT PRIMARY KEY, sequence_id INT NOT NULL,
        step_number INT NOT NULL, template_name VARCHAR(100) NOT NULL, subject VARCHAR(255) NOT NULL,
        delay_hours INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TEMPORARY TABLE od9_drip_enrollments (enrollment_id INT AUTO_INCREMENT PRIMARY KEY,
        discord_user_id VARCHAR(50) NOT NULL, email VARCHAR(255) NOT NULL, sequence_name VARCHAR(100) NOT NULL DEFAULT 'welcome',
        current_step INT NOT NULL DEFAULT 0, enrolled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_sent_at DATETIME NULL, next_send_at DATETIME NULL,
        status ENUM('active','paused','completed','unsubscribed') NOT NULL DEFAULT 'active', source VARCHAR(50) NULL,
        metadata LONGTEXT NULL, UNIQUE KEY unique_user_sequence (discord_user_id, sequence_name))");
    $pdo->exec("INSERT INTO od9_drip_sequences VALUES (1, 'welcome', 'signup', 1), (2, 'achievement_first', 'achievement', 1)");
    $pdo->exec("INSERT INTO od9_drip_steps (sequence_id, step_number, template_name, subject, delay_hours)
        VALUES (1, 0, 'welcome-day0', 's0', 0), (1, 1, 'welcome-day1', 's1', 24), (2, 0, 'achievement-first', 'a0', 0)");
    // 1 enrol; 2 opted in at the form, never confirmed; 3 unsubscribed; 4 confirmed, opted out; 5 its address already
    // has a welcome; 6 enrol
    $pdo->exec("INSERT INTO email_signups (id, email, first_name, status, is_verified, email_opt_in) VALUES
        (1, 'a@example.com', 'A', 'active', 1, 1), (2, 'b@example.com', 'B', 'active', 0, 1),
        (3, 'c@example.com', 'C', 'unsubscribed', 1, 0), (4, 'd@example.com', 'D', 'active', 1, 0),
        (5, 'e@example.com', 'E', 'active', 1, 1), (6, 'f@example.com', 'F', 'active', 1, 1)");
    $pdo->exec("INSERT INTO od9_drip_enrollments (discord_user_id, email, sequence_name, status)
        VALUES ('123456789012345678', 'e@example.com', 'welcome', 'completed'),
               ('223456789012345678', 'f@example.com', 'achievement_first', 'active')");

    $r1 = od9_drip_enroll_confirmed_signups($pdo);
    check('enrol: exactly the confirmed, opted-in, active signups with no welcome', $r1['enrolled'] === [1, 6],
        json_encode($r1));
    $rows = $pdo->query("SELECT discord_user_id, email, current_step, status, source, metadata,
            next_send_at <= NOW() + INTERVAL 5 SECOND AS due_now
        FROM od9_drip_enrollments WHERE sequence_name = 'welcome' AND source = 'signup' ORDER BY enrollment_id")
        ->fetchAll(PDO::FETCH_ASSOC);
    check('enrol: keyed signup:<id>, on the welcome, at step 0, active and due now (step 0 waits 0 h)',
        count($rows) === 2
        && $rows[0]['discord_user_id'] === 'signup:1' && $rows[0]['email'] === 'a@example.com'
        && $rows[1]['discord_user_id'] === 'signup:6' && $rows[1]['email'] === 'f@example.com'
        && (int) $rows[0]['current_step'] === 0 && $rows[0]['status'] === 'active' && (int) $rows[0]['due_now'] === 1
        && (json_decode((string) $rows[0]['metadata'], true)['email_signup_id'] ?? null) === 1,
        json_encode($rows));
    $r2 = od9_drip_enroll_confirmed_signups($pdo);
    $n = (int) $pdo->query('SELECT COUNT(*) FROM od9_drip_enrollments')->fetchColumn();
    check('enrol: a second run enrols nothing', $r2['enrolled'] === [] && $n === 4, json_encode($r2) . " rows=$n");

    $pdo->exec('UPDATE od9_drip_steps SET delay_hours = 2 WHERE sequence_id = 1 AND step_number = 0');
    $pdo->exec("INSERT INTO email_signups (id, email, first_name, status, is_verified, email_opt_in)
        VALUES (7, 'g@example.com', 'G', 'active', 1, 1)");
    $r3 = od9_drip_enroll_confirmed_signups($pdo);
    $minutes = (int) $pdo->query("SELECT TIMESTAMPDIFF(MINUTE, NOW(), next_send_at) FROM od9_drip_enrollments
        WHERE discord_user_id = 'signup:7'")->fetchColumn();
    check("enrol: the first send waits step 0's delay", $r3['enrolled'] === [7] && $minutes >= 115 && $minutes <= 120,
        json_encode($r3) . " minutes=$minutes");

    $pdo->exec('UPDATE od9_drip_steps SET is_active = 0 WHERE sequence_id = 1 AND step_number = 0');
    $pdo->exec("INSERT INTO email_signups (id, email, first_name, status, is_verified, email_opt_in)
        VALUES (8, 'h@example.com', 'H', 'active', 1, 1)");
    $r4 = od9_drip_enroll_confirmed_signups($pdo);
    check('enrol: no active step 0 enrols nobody and says why', $r4['enrolled'] === [] && is_string($r4['note']),
        json_encode($r4));
}

// 4. Wiring --------------------------------------------------------------------------------------------------------
$proc = (string) file_get_contents("$root/api/drip/event_processor.php");
$at = static fn (string $src, string $needle): int => ($i = strpos($src, $needle)) === false ? -1 : $i;
check('processor: requires the include after the database',
    $at($proc, "require_once __DIR__ . '/../../includes/drip_welcome.php';") > $at($proc, "/../../config/database.php';")
    && $at($proc, "/../../config/database.php';") > 0);
check('processor: enrols the confirmed signups before its early exit',
    $at($proc, 'od9_drip_enroll_confirmed_signups($pdo)') > 0
    && $at($proc, 'od9_drip_enroll_confirmed_signups($pdo)') < $at($proc, 'no unprocessed webhook rows'));
check('processor: its exits carry the enrolment\'s code',
    substr_count($proc, 'exit($exitCode);') === 2 && strpos($proc, 'exit(0);') === false);

$send = (string) file_get_contents("$root/api/drip/sender.php");
$mail = $at($send, 'od9_send_mail(');
check('sender: requires the include', $at($send, "require_once __DIR__ . '/../../includes/drip_welcome.php';") > 0);
check("sender: selects the signup's state",
    strpos($send, 'es.id AS signup_id') !== false && strpos($send, 'es.status AS signup_status') !== false
    && strpos($send, 'es.email_opt_in AS signup_opt_in') !== false);
check('sender: closes an unsubscribed address before it sends',
    $at($send, 'od9_drip_signup_blocks($en)') > 0 && $at($send, 'od9_drip_signup_blocks($en)') < $mail
    && strpos($send, "SET status = 'unsubscribed', next_send_at = NULL") !== false);
check("sender: takes the template's subject before it sends",
    $at($send, 'od9_drip_template_parts(') > 0 && $at($send, 'od9_drip_template_parts(') < $mail
    && strpos($send, "\$step['subject'] = \$parts['subject'] ?? \$step['subject'];") !== false);
check('sender: refuses a leftover token before it sends',
    $at($send, 'od9_drip_leftover_tokens($html)') > 0 && $at($send, 'od9_drip_leftover_tokens($html)') < $mail);
check('sender: renders through od9_drip_render() before it sends, and keeps no copy of the old personalize()',
    $at($send, 'od9_drip_render(') > 0 && $at($send, 'od9_drip_render(') < $mail
    && preg_match('/function\s+personalize\s*\(/', $send) !== 1);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
