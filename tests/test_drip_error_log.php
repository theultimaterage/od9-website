<?php
declare(strict_types=1);

/**
 * The drip's PHP errors land outside the served docroot (TIER2 L216, 2026-12-01): includes/drip_error_log.php,
 * required by every script in api/drip/.
 *
 * Why: PHP on the box has error_log = error_log, a RELATIVE name (the command-line ini and ea-php85's php.ini, read
 * on the box 2026-12-01), so an error is written into a file named error_log in whatever folder the process stands
 * in; public_html/api/drip/error_log held 13 lines of 2026-09-01 that way.
 *
 * 1. The path: on the server /home/<account>/logs/od9-drip.error.log, outside public_html; here the checkout's logs/.
 * 2. The pin: requiring the include sets error_log to that path (this test puts its own setting back at once).
 * 3. Live, laid out as on the box: a child PHP standing in a scratch api/drip/ folder, with the box's relative
 *    error_log = error_log, logs a probe line. Without the include (the control) the line lands in api/drip/error_log,
 *    so the layout reproduces the box; with a copy of the include it lands in the scratch logs/, and no error_log
 *    appears in api/drip/.
 * 4. Source: every script in api/drip/ (but *.config.php) requires the include before any other require or include
 *    (the secret filter's own walk aside) and before its first error_log() call, and none sets error_log again; the
 *    four known scripts must be among those seen, and the scan is first run against fixtures it must judge right.
 *
 * Run: php tests/test_drip_error_log.php (exit 0 = every check passed). The deploy runs it among the "site provers".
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

const PIN = 'includes/drip_error_log.php';
const KNOWN = ['api/drip/event_processor.php', 'api/drip/sender.php', 'api/drip/weekly_lovelogic_sender.php',
               'api/drip/webhook.php'];
const PROBE = 'drip-error-log-probe';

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

/** [exit code, stdout, stderr] of a child PHP with the box's relative error_log, standing in $cwd. No php.ini. */
function runChild(string $script, string $arg, string $cwd): array
{
    $cmd = [PHP_BINARY, '-n', '-d', 'error_log=error_log', '-d', 'log_errors=1', '-d', 'display_errors=0', $script, $arg];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($p)) {
        return [-1, '', 'proc_open failed'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}

/** Remove a scratch tree; retries the window in which Windows keeps a just-deleted file's entry. */
function removeTree(string $dir): bool
{
    for ($try = 0; $try < 20 && file_exists($dir); $try++) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        if (file_exists($dir)) {
            usleep(100000);
        }
    }
    return !file_exists($dir);
}

/** The next token index after $i that is not whitespace or a comment, or null. */
function nextCode(array $t, int $i): ?int
{
    for ($j = $i + 1, $n = count($t); $j < $n; $j++) {
        if (!is_array($t[$j]) || !in_array($t[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $j;
        }
    }
    return null;
}

/** The previous such token index before $i, or null. */
function prevCode(array $t, int $i): ?int
{
    for ($j = $i - 1; $j >= 0; $j--) {
        if (!is_array($t[$j]) || !in_array($t[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            return $j;
        }
    }
    return null;
}

/**
 * Where a script pins its log, read from PHP's own tokens (comments never count):
 * ['pin' => token index of the require naming drip_error_log.php, 'other' => the first other require or include
 * (the secret filter's `require_once $f` aside), 'log' => the first error_log() call, 'resets' => ini_set calls
 * whose first argument is 'error_log'].
 */
function pinOrder(string $code): array
{
    $t = token_get_all($code);
    $n = count($t);
    $r = ['pin' => null, 'other' => null, 'log' => null, 'resets' => 0];
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i])) {
            continue;
        }
        [$id, $text] = $t[$i];
        if (in_array($id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
            $stmt = '';
            for ($j = $i + 1; $j < $n && $t[$j] !== ';'; $j++) {
                $stmt .= is_array($t[$j]) ? $t[$j][1] : $t[$j];
            }
            $stmt = trim($stmt);
            if ($stmt === '$f') {
                continue;
            }
            if (str_contains($stmt, 'drip_error_log.php')) {
                $r['pin'] ??= $i;
            } else {
                $r['other'] ??= $i;
            }
            continue;
        }
        $name = strtolower(ltrim($text, '\\'));
        if (!in_array($id, [T_STRING, T_NAME_FULLY_QUALIFIED], true) || !in_array($name, ['error_log', 'ini_set'], true)) {
            continue;
        }
        $open = nextCode($t, $i);
        $prev = prevCode($t, $i);
        $member = $prev !== null && is_array($t[$prev])
            && in_array($t[$prev][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
        if ($open === null || $t[$open] !== '(' || $member) {
            continue;
        }
        if ($name === 'error_log') {
            $r['log'] ??= $i;
        } else {
            $arg = nextCode($t, $open);
            if ($arg !== null && is_array($t[$arg]) && $t[$arg][0] === T_CONSTANT_ENCAPSED_STRING
                && strtolower(trim($t[$arg][1], '\'"')) === 'error_log') {
                $r['resets']++;
            }
        }
    }
    return $r;
}

/** The findings for one script's pinOrder(). Pure. */
function pinFindings(string $name, array $r): array
{
    $out = [];
    if ($r['pin'] === null) {
        $out[] = "$name does not require " . PIN;
    } else {
        if ($r['other'] !== null && $r['other'] < $r['pin']) {
            $out[] = "$name loads another file before " . PIN;
        }
        if ($r['log'] !== null && $r['log'] < $r['pin']) {
            $out[] = "$name calls error_log() before " . PIN;
        }
    }
    if ($r['resets'] > 0) {
        $out[] = "$name sets error_log again after the pin";
    }
    return $out;
}

$root = str_replace('\\', '/', dirname(__DIR__));

echo "1-2. The path and the pin\n";
$before = ini_get('error_log');
require $root . '/' . PIN;
$pinned = ini_get('error_log');
ini_set('error_log', $before === false ? '' : $before);   // this test's own errors stay where they were
$server = od9_drip_error_log_path('/home/offda9/public_html/includes');
check("on the server the log is the account's logs/od9-drip.error.log, outside public_html",
    $server === '/home/offda9/logs/od9-drip.error.log' && !str_starts_with($server, '/home/offda9/public_html/'), $server);
$local = od9_drip_error_log_path();
check("here the log is the checkout's logs/ (git-ignored, never deployed, refused by .htaccess)",
    $local === $root . '/logs/od9-drip.error.log', $local);
check('requiring the include sets error_log to that path', $pinned === $local, var_export($pinned, true));

echo "3. Live, laid out as on the box\n";
$scratch = str_replace('\\', '/', sys_get_temp_dir()) . '/drip-error-log-' . bin2hex(random_bytes(4));
$site = "$scratch/site";
foreach (["$site/api/drip", "$site/includes", "$site/logs"] as $d) {
    mkdir($d, 0777, true);
}
copy($root . '/' . PIN, "$site/" . PIN);
copy($root . '/includes/session_store.php', "$site/includes/session_store.php");
$child = "$scratch/child.php";
file_put_contents($child, '<?php if (($argv[1] ?? "") !== "") { require $argv[1]; } error_log("' . PROBE . '"); echo "ran";');
$dropping = "$site/api/drip/error_log";
$moved = "$site/logs/od9-drip.error.log";

[$rc, $out, $err] = runChild($child, '', "$site/api/drip");
check('control, no include: the probe lands in api/drip/error_log (the layout reproduces the box)',
    $rc === 0 && is_file($dropping) && str_contains((string) file_get_contents($dropping), PROBE),
    "exit $rc, out $out, err " . trim($err));
@unlink($dropping);

[$rc, $out, $err] = runChild($child, "$site/" . PIN, "$site/api/drip");
check('with the include: the probe lands in the logs/ folder beside the site, not in the docroot',
    $rc === 0 && is_file($moved) && str_contains((string) file_get_contents($moved), PROBE),
    "exit $rc, out $out, err " . trim($err));
check('with the include: no error_log appears in api/drip/', !file_exists($dropping));
check('the scratch tree is removed', removeTree($scratch), $scratch);

echo "4. Source\n";
$filterWalk = 'if (1) (function () { foreach ([1] as $f) { require_once $f; } })();';
$fixtures = [
    'pinned first' => ["<?php $filterWalk\n// require 'x.php'; error_log('in a comment');\n"
        . "require_once __DIR__ . '/../../includes/drip_error_log.php';\nrequire_once 'x.php';\nerror_log('a');\n", []],
    'no pin' => ["<?php require_once 'x.php'; error_log('a');", ['does not require']],
    'another file first' => ["<?php require_once 'x.php'; require_once 'includes/drip_error_log.php';", ['loads another file']],
    'a log call first' => ["<?php \\error_log('a'); require_once 'includes/drip_error_log.php';", ['calls error_log()']],
    'set again' => ["<?php require_once 'includes/drip_error_log.php'; ini_set('error_log', 'error_log');", ['sets error_log again']],
    'a method of that name' => ["<?php \$x->error_log('a'); Foo::error_log('b'); require_once 'includes/drip_error_log.php';", []],
];
foreach ($fixtures as $label => [$code, $want]) {
    $got = pinFindings('fixture', pinOrder($code));
    $match = count($got) === count($want);
    foreach ($want as $i => $w) {
        $match = $match && str_contains($got[$i] ?? '', $w);
    }
    check("the scan judges a fixture right: $label", $match, implode('; ', $got));
}
$seen = [];
foreach (glob($root . '/api/drip/*.php') ?: [] as $path) {
    if (str_ends_with($path, '.config.php')) {
        continue;
    }
    $rel = substr(str_replace('\\', '/', $path), strlen($root) + 1);
    $seen[] = $rel;
    $found = pinFindings($rel, pinOrder((string) file_get_contents($path)));
    check("$rel pins its log before anything else loads or logs", $found === [], implode('; ', $found));
}
check('the four known drip scripts are among those scanned', array_diff(KNOWN, $seen) === [],
    'missing: ' . implode(', ', array_diff(KNOWN, $seen)));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
