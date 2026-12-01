<?php
declare(strict_types=1);

/**
 * The founder's hold on od9's marketing mail (2026-11-30): includes/email_hold.php, which api/drip/sender.php,
 * api/drip/event_processor.php and api/drip/weekly_lovelogic_sender.php call before they load the database.
 *
 * 1. The pin: the hold is ON. He set it ("why don't you hold off on sending emails? ... we have to completely
 *    revamp the manifesto itself"); lifting it is his word, so the commit that lifts it changes this pin and
 *    quotes him.
 * 2. Source: each job requires the include and calls od9_email_hold('<job>') once, before config/database.php;
 *    the drip jobs after their lock, LoveLogic only when the run is not --dry-run.
 * 3. Laid out as on the server (a scratch home holding public_html/api/drip/<the real scripts>, the real
 *    includes/email_hold.php and includes/drip_run_lock.php, a stand-in config/database.php that prints
 *    REACHED-DATABASE and exits 3, a stand-in includes/chapter_macros.php, and the account's tmp/):
 *      held      -> each job exits 0 with its held line and never reaches the database;
 *      dry run   -> LoveLogic --dry-run (it sends nothing) passes the hold and reaches the database;
 *      hold off  -> with the include's OD9_EMAIL_HOLD set to false, each job reaches the database, so the
 *                   held result above is the hold's doing and not the layout's.
 *
 * Run: php tests/test_email_hold.php (exit 0 = every check passed). The deploy runs it among the "site provers".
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

const JOBS = [
    'drip_sender'     => 'api/drip/sender.php',
    'event_processor' => 'api/drip/event_processor.php',
    'broadcast'       => 'api/drip/weekly_lovelogic_sender.php',
];
const HOLD_LIB = 'includes/email_hold.php';
const LOCK_LIB = 'includes/drip_run_lock.php';
const REACHED = 'REACHED-DATABASE';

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

/** Runs a PHP file in a child with arguments: [exit code, stdout, stderr]. */
function runChild(string $file, array $args = []): array
{
    $proc = proc_open(array_merge([PHP_BINARY, '-d', 'display_errors=stderr', $file], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($file));
    if (!is_resource($proc)) {
        return [-1, '', 'proc_open failed'];
    }
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

/** Removes a scratch tree, waiting out Windows' delete-pending window; false when it outlives the deadline. */
function removeTree(string $dir): bool
{
    $deadline = microtime(true) + 15;
    while (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
        if (!is_dir($dir)) {
            return true;
        }
        if (microtime(true) > $deadline) {
            return false;
        }
        usleep(100000);
    }
    return true;
}

$root = dirname(__DIR__);

// ---- 1. the pin: the hold is on until he lifts it ----
require_once "$root/" . HOLD_LIB;
check("the founder's hold is on (lifting it is his word: change this pin in the same commit, quoting him)",
    OD9_EMAIL_HOLD === true);

// ---- 2. the source: the hold comes before the database, once ----
foreach (JOBS as $job => $rel) {
    $src = (string) file_get_contents("$root/$rel");
    $incl = strpos($src, "require_once __DIR__ . '/../../" . HOLD_LIB . "';");
    $call = strpos($src, "od9_email_hold('$job');");
    $db = strpos($src, 'config/database.php');
    check("$rel requires " . HOLD_LIB . " and calls od9_email_hold('$job') before the database",
        $incl !== false && $call !== false && $db !== false && $incl < $call && $call < $db,
        'require ' . var_export($incl, true) . ', call ' . var_export($call, true) . ', database ' . var_export($db, true));
    check("$rel calls the hold once", substr_count($src, 'od9_email_hold(') === 1);
    if ($job !== 'broadcast') {
        $lock = strpos($src, "od9_drip_run_lock(");
        check("$rel takes its run lock before the hold", $lock !== false && $call !== false && $lock < $call);
    }
}
$ll = (string) file_get_contents("$root/" . JOBS['broadcast']);
$macros = strpos($ll, 'chapter_macros.php');
$holdCall = strpos($ll, "od9_email_hold('broadcast');");
check('LoveLogic is held before it loads the manifesto map or the database',
    $macros !== false && $holdCall !== false && $holdCall < $macros);
check('LoveLogic exempts only --dry-run from the hold',
    str_contains($ll, "if (!in_array('--dry-run', array_slice(\$argv, 1), true)) {\n    od9_email_hold('broadcast');"));

// ---- 3. laid out as on the server ----
$home = sys_get_temp_dir() . '/od9-email-hold-' . bin2hex(random_bytes(4));
$site = "$home/public_html";
foreach (['api/drip', 'includes', 'config'] as $d) {
    mkdir("$site/$d", 0777, true);
}
mkdir("$home/tmp");
copy("$root/" . LOCK_LIB, "$site/" . LOCK_LIB);
// Every drip script pins its PHP error log first (includes/drip_error_log.php, TIER2 L216): the real one, with the
// session store it takes od9_account_home() from.
foreach (['includes/drip_error_log.php', 'includes/session_store.php'] as $lib) {
    copy("$root/$lib", "$site/$lib");
}
file_put_contents("$site/config/database.php", "<?php\necho '" . REACHED . "', \"\\n\";\nexit(3);\n");
file_put_contents("$site/includes/chapter_macros.php", "<?php\n");
foreach (JOBS as $rel) {
    copy("$root/$rel", "$site/$rel");
}
$holdSrc = (string) file_get_contents("$root/" . HOLD_LIB);

// held: the real include
file_put_contents("$site/" . HOLD_LIB, $holdSrc);
foreach (JOBS as $job => $rel) {
    [$rc, $out, $err] = runChild("$site/$rel");
    check("$job, hold on: exit 0, its held line, and it never reaches the database",
        $rc === 0 && str_contains($out, "[$job] held:") && !str_contains($out, REACHED),
        "exit $rc, out " . trim($out) . ', err ' . trim($err));
}
[$rc, $out, $err] = runChild("$site/" . JOBS['broadcast'], ['--dry-run']);
check('broadcast --dry-run, hold on: it sends nothing, so it passes the hold and reaches the database',
    $rc === 3 && str_contains($out, REACHED) && !str_contains($out, 'held:'),
    "exit $rc, out " . trim($out) . ', err ' . trim($err));

// hold off: the same include with the switch flipped, so the held result above cannot be the layout's
$off = str_replace('const OD9_EMAIL_HOLD = true;', 'const OD9_EMAIL_HOLD = false;', $holdSrc, $n);
check('the hold-off copy of the include flips exactly one switch', $n === 1);
file_put_contents("$site/" . HOLD_LIB, $off);
foreach (JOBS as $job => $rel) {
    [$rc, $out, $err] = runChild("$site/$rel");
    check("$job, hold off: it reaches the database", $rc === 3 && str_contains($out, REACHED) && !str_contains($out, 'held:'),
        "exit $rc, out " . trim($out) . ', err ' . trim($err));
}

check('the scratch tree is removed', removeTree($home), $home);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
