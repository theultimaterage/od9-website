<?php
declare(strict_types=1);

/**
 * od9 decides local or production by where the checkout sits, never by the request (TIER2 L427, 2026-12-19).
 *
 * config/database.php and config/mail.php called themselves local when the server name was localhost or
 * 127.0.0.1, and a server name can be the request's own Host header. Local means ENVIRONMENT 'local',
 * DEBUG_MODE on (PHP errors to the visitor), XAMPP's root database settings, and every mail written to a file
 * instead of sent. L426 gave the band the path test alone; this pins od9's.
 *
 * For each file, a copy laid out as the repo has it (<scratch>/od9/config/<file>) in a folder whose path holds
 * no "xampp" is required by a child PHP under each forged request below and must read production; the same copy
 * under a folder named xampp must read local, the control without which a file that always says production
 * would pass. Each case is a fresh process, because a constant is defined once. Only the named constants are
 * read back; the copies have no mail.config.php beside them, so no secret is loaded.
 *
 * Run: php tests/test_environment_ignores_the_request.php (exit 0 = every check passed). The nightly runs it.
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
// progress: one child PHP per case (15 checks, each well under a second); a PASS or FAIL line per check

/** What each file must define: [the value when local, the value in production]. */
const EXPECT = [
    'config/database.php' => ['ENVIRONMENT' => ['local', 'production'], 'DEBUG_MODE' => [true, false]],
    'config/mail.php' => ['MAIL_ENVIRONMENT' => ['local', 'production'], 'MAIL_DRIVER' => ['file', 'mail_function']],
];
/** Requests that must never make a production checkout local. */
const FORGED = [
    'no request at all (the command line)' => [],
    'server name localhost' => ['SERVER_NAME' => 'localhost', 'HTTP_HOST' => 'localhost'],
    'server name 127.0.0.1' => ['SERVER_NAME' => '127.0.0.1', 'HTTP_HOST' => '127.0.0.1'],
    'server address 127.0.0.1' => ['SERVER_NAME' => 'offda9.com', 'SERVER_ADDR' => '127.0.0.1'],
    'a LAN server name' => ['SERVER_NAME' => '192.168.1.20', 'HTTP_HOST' => '192.168.1.20'],
    'a Host header of localhost alone' => ['HTTP_HOST' => 'localhost'],
];
const DRIVER = <<<'PHP'
<?php
foreach (json_decode($argv[1], true) as $k => $v) { $_SERVER[$k] = $v; }
require $argv[2];
$out = [];
foreach (json_decode($argv[3], true) as $c) { $out[$c] = defined($c) ? constant($c) : '(undefined)'; }
echo json_encode($out);
PHP;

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

/** Removes a scratch tree; Windows may hold a just-closed file for a moment, so it tries again. */
function removeTree(string $dir): void
{
    for ($try = 0; $try < 20 && is_dir($dir); $try++) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        if (is_dir($dir)) { usleep(100000); }
    }
}

/** Requires $file in a child PHP under the request $server and returns the named constants, or null. */
function readConstants(string $driver, string $file, array $server, array $names): ?array
{
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $driver, json_encode((object) $server), $file,
        json_encode($names)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $got = json_decode((string) $out, true);
    return $code === 0 && is_array($got) ? $got : null;
}

function show(?array $got): string
{
    return $got === null ? 'the child failed' : json_encode($got);
}

$scratch = sys_get_temp_dir() . '/od9-l427-' . getmypid() . '-' . bin2hex(random_bytes(3));
$prod = $scratch . '/home/offda9/public_html';      // laid out as the server has it
$local = $scratch . '/xampp/htdocs/od9';             // the control: a checkout under xampp
$driver = $scratch . '/driver.php';
register_shutdown_function('removeTree', $scratch);

check('the production copy sits where no "xampp" is in its path (else every case below proves nothing)',
    stripos($prod, 'xampp') === false, $prod);
@mkdir($scratch, 0700, true);
file_put_contents($driver, DRIVER);

$root = dirname(__DIR__);
foreach (EXPECT as $rel => $want) {
    foreach ([$prod, $local] as $base) {
        @mkdir(dirname($base . '/' . $rel), 0700, true);
        copy($root . '/' . $rel, $base . '/' . $rel);
    }
    $names = array_keys($want);
    $localWant = array_map(fn($pair) => $pair[0], $want);
    $prodWant = array_map(fn($pair) => $pair[1], $want);

    $got = readConstants($driver, $local . '/' . $rel, ['SERVER_NAME' => 'offda9.com', 'HTTP_HOST' => 'offda9.com'],
        $names);
    check("$rel under xampp reads local whatever the request says (the control)", $got === $localWant, show($got));

    foreach (FORGED as $what => $server) {
        $got = readConstants($driver, $prod . '/' . $rel, $server, $names);
        check("$rel outside xampp reads production with $what", $got === $prodWant, show($got));
    }
}

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 && $passed > 0 ? 0 : 1);
