<?php
declare(strict_types=1);

/**
 * The platform mail client's log lands outside the served docroot (TIER2 L150, 2026-12-01).
 *
 * includes/platform_mail.php wrote platform_email.jsonl to includes/../logs, which on the server is public_html/logs,
 * the folder only Cloudflare's edge refused until the logs rule (od9 8e1085f). It now writes to the account's
 * logs/ through od9_platform_email_log_file().
 *
 * 1. The path: /home/<account>/logs/platform_email.jsonl on the server, outside public_html; the checkout's logs/
 *    here (as before).
 * 2. Source: od9_platform_email_log() writes through od9_platform_email_log_file() and builds no logs/ path of its own.
 *
 * Run: php tests/test_platform_mail_log.php (exit 0 = every check passed). The deploy runs it among the "site provers".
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

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok: $name\n";
    } else {
        $failed++;
        echo "  FAIL: $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}

$root = str_replace('\\', '/', dirname(__DIR__));
require $root . '/includes/platform_mail.php';   // defines functions only; its command-line branch runs only when executed

$server = od9_platform_email_log_file('/home/offda9/public_html/includes');
check("on the server the log is the account's logs/platform_email.jsonl, outside public_html",
    $server === '/home/offda9/logs/platform_email.jsonl' && !str_starts_with($server, '/home/offda9/public_html/'), $server);
$local = od9_platform_email_log_file();
check("here it is the checkout's logs/ (git-ignored, never deployed, refused by .htaccess)",
    $local === $root . '/logs/platform_email.jsonl', $local);

$src = (string) file_get_contents($root . '/includes/platform_mail.php');
$code = preg_replace('~/\*.*?\*/|(?<![:"\'])//[^\n]*~s', '', $src);   // judge the code, not its comments
$start = strpos($code, 'function od9_platform_email_log(');
$body = $start === false ? '' : substr($code, $start, (int) strpos($code, "\n    }\n", $start) - $start);
check('the logger writes through od9_platform_email_log_file()', str_contains($body, 'od9_platform_email_log_file()'), $body);
check('the logger builds no logs/ path of its own', $body !== '' && !preg_match('~[\'"][^\'"]*/logs~', $body), $body);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
