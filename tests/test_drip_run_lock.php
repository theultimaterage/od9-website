<?php
declare(strict_types=1);

/**
 * od9's drip jobs run one at a time (TIER2 L207, 2026-11-30): includes/drip_run_lock.php, which
 * api/drip/sender.php and api/drip/event_processor.php call before they load the database.
 *
 * 1. Source: each script requires the include and calls od9_drip_run_lock('<job>') after its secret-filter block
 *    and BEFORE it requires config/database.php, so a run that finds the lock held never touches the database.
 * 2. Laid out as on the server (a scratch home holding public_html/api/drip/<the real script>, the real
 *    public_html/includes/drip_run_lock.php, a stand-in public_html/config/database.php that prints
 *    REACHED-DATABASE and exits 3, and the account's tmp/), for each script:
 *      free    -> it takes the lock in the account's tmp/ and goes on to the database (exit 3);
 *      held    -> while this test holds the lock it prints one line, exits 0 and never reaches the database;
 *      stuck   -> held with the lock file two hours old it exits 1 saying it looks stuck, without the database;
 *      freed   -> once this test lets go it reaches the database again;
 *      two     -> two runs at once (the two crontabs' case): while the first sits inside its database stage,
 *                 holding the lock it took itself, the second exits 0 without reaching the database;
 *      no tmp  -> with the account's tmp/ gone it says so on stderr and still takes a lock (the system temp).
 *
 * Run: php tests/test_drip_run_lock.php (exit 0 = every check passed). The deploy runs it among the "site provers".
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

const JOBS = ['sender' => 'api/drip/sender.php', 'event_processor' => 'api/drip/event_processor.php'];
const LOCK_LIB = 'includes/drip_run_lock.php';
const FILTER_BLOCK_END = '})();';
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

/** Starts a PHP file in a child: [process, pipes], or [null, []] when it cannot start. */
function startChild(string $file, array $extraEnv = []): array
{
    $env = $extraEnv ? array_merge(getenv(), $extraEnv) : null;
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $file],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($file), $env);
    if (!is_resource($proc)) {
        return [null, []];
    }
    fclose($pipes[0]);
    return [$proc, $pipes];
}

/** Runs a PHP file in a child: [exit code, stdout, stderr]. */
function runChild(string $file, array $extraEnv = []): array
{
    return finishChild(startChild($file, $extraEnv));
}

/** Waits for a started child: [exit code, stdout, stderr]. */
function finishChild(array $started): array
{
    [$proc, $pipes] = $started;
    if ($proc === null) {
        return [-1, '', 'proc_open failed'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $out, $err];
}

/** Takes the lock the way the include does; the handle holds it until released. */
function hold(string $path)
{
    $fh = fopen($path, 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        return null;
    }
    return $fh;
}

function release($fh): void
{
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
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

// ---- 1. the source: the lock comes after the filter block and before the database ----
foreach (JOBS as $job => $rel) {
    $src = (string) file_get_contents("$root/$rel");
    $blockEnd = strpos($src, FILTER_BLOCK_END);
    $incl = strpos($src, "require_once __DIR__ . '/../../" . LOCK_LIB . "';");
    $call = strpos($src, "od9_drip_run_lock('$job');");
    $db = strpos($src, "config/database.php");
    check("$rel requires " . LOCK_LIB . " and calls od9_drip_run_lock('$job') after its filter block and before the database",
        $blockEnd !== false && $incl !== false && $call !== false && $db !== false
            && $blockEnd < $incl && $incl < $call && $call < $db,
        'filter end ' . var_export($blockEnd, true) . ', require ' . var_export($incl, true) . ', call '
            . var_export($call, true) . ', database ' . var_export($db, true));
    check("$rel calls the lock once", substr_count($src, 'od9_drip_run_lock(') === 1);
}

// ---- 2. laid out as on the server ----
$home = sys_get_temp_dir() . '/od9-drip-lock-' . bin2hex(random_bytes(4));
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
// The founder's mail hold (includes/email_hold.php) is off in this layout: this test is about the lock, and
// tests/test_email_hold.php proves the hold.
file_put_contents("$site/includes/email_hold.php", "<?php\nfunction od9_email_hold(string \$job): void {}\n");
// The stand-in database stage. With OD9_TEST_HOLD set it marks that it got there (<hold>.ready) and waits for
// <hold>.go, so a second run can be started while the first is inside, still holding its lock.
file_put_contents("$site/config/database.php", <<<'PHP'
<?php
echo 'REACHED-DATABASE', "\n";
$hold = getenv('OD9_TEST_HOLD');
if ($hold) {
    touch("$hold.ready");
    $deadline = microtime(true) + 20;
    while (!is_file("$hold.go") && microtime(true) < $deadline) {
        usleep(50000);
    }
}
exit(3);
PHP);

foreach (JOBS as $job => $rel) {
    copy("$root/$rel", "$site/$rel");
    $script = "$site/$rel";
    $lock = "$home/tmp/od9-drip-$job.lock";

    [$rc, $out, $err] = runChild($script);
    check("$job, lock free: it takes the lock in the account's tmp/ and goes on to the database",
        $rc === 3 && str_contains($out, REACHED) && is_file($lock), "exit $rc, out " . trim($out) . ', err ' . trim($err));

    $fh = hold($lock);
    check("$job: this test can hold the lock file the script uses", $fh !== null);
    [$rc, $out, $err] = runChild($script);
    check("$job, lock held: one line, exit 0, and it never reaches the database",
        $rc === 0 && str_contains($out, 'another run holds the lock') && !str_contains($out, REACHED),
        "exit $rc, out " . trim($out) . ', err ' . trim($err));

    release($fh);
    touch($lock, time() - 7200);
    $fh = hold($lock);
    [$rc, $out, $err] = runChild($script);
    check("$job, lock held for two hours: exit 1, it says the holder looks stuck, no database",
        $rc === 1 && str_contains($out, 'looks stuck') && !str_contains($out, REACHED),
        "exit $rc, out " . trim($out) . ', err ' . trim($err));

    release($fh);
    [$rc, $out, $err] = runChild($script);
    check("$job, lock let go: it reaches the database again", $rc === 3 && str_contains($out, REACHED),
        "exit $rc, out " . trim($out) . ', err ' . trim($err));

    // Two runs at once, the case the two crontabs made: the first is inside its database stage, holding the
    // lock it took itself, when the second starts.
    $holdMark = "$home/hold-$job";
    $first = startChild($script, ['OD9_TEST_HOLD' => $holdMark]);
    $deadline = microtime(true) + 15;
    while (!is_file("$holdMark.ready") && microtime(true) < $deadline) {
        usleep(50000);
    }
    $inside = is_file("$holdMark.ready");
    [$rc2, $out2, $err2] = runChild($script);
    touch("$holdMark.go");
    [$rc1, $out1, $err1] = finishChild($first);
    check("$job, two runs at once: while the first is inside, the second exits 0 without reaching the database",
        $inside && $rc2 === 0 && str_contains($out2, 'another run holds the lock') && !str_contains($out2, REACHED)
            && $rc1 === 3 && str_contains($out1, REACHED),
        'first inside ' . var_export($inside, true) . ", second exit $rc2 out " . trim($out2) . ', err ' . trim($err2)
            . "; first exit $rc1 out " . trim($out1) . ', err ' . trim($err1));
}

// The account's tmp/ gone: the run says so and still locks (in the system temp), rather than running unlocked.
removeTree("$home/tmp");
[$rc, $out, $err] = runChild("$site/" . JOBS['sender']);
check("no account tmp/: it says so on stderr, locks in the system temp and goes on",
    $rc === 3 && str_contains($err, 'is missing') && str_contains($out, REACHED)
        && is_file(rtrim(sys_get_temp_dir(), '/\\') . '/od9-drip-sender.lock'),
    "exit $rc, out " . trim($out) . ', err ' . trim($err));

check('the scratch tree is removed', removeTree($home), $home);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
