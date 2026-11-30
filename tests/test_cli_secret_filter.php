<?php
declare(strict_types=1);

/**
 * Every command-line script od9's server runs loads the secret filter, and the deploy puts the filter where
 * that load finds it (TIER2 L197 phase 3, 2026-11-30; founder rule 2026-11-29: no script prints a secret).
 *
 * 1. Every deployable PHP file that refuses a web request with a command-line guard carries the block, once,
 *    with nothing but declare(strict_types=1) and that guard before it, so a web request is still refused
 *    before anything loads. includes/platform_mail.php, a library whose direct-run branch signs with the
 *    shared secret, carries it as that branch's first statement. Every block is api/drip/sender.php's code.
 *    A script added later without the block fails here; so does a scan that finds too few scripts.
 * 2. The deploy: a mapping sends private/tools/ whole to the folder beside the docroot (~/tools/ on the
 *    server, outside public_html/), the docroot mapping leaves private/tools/ out, the copy defines
 *    secret_filter_install(), and .gitattributes pins it -text.
 * 3. Laid out as on the server (a scratch home holding public_html/api/drip/ and the copy where the mapping
 *    puts it, HOME and USERPROFILE emptied so the master under ~/.claude cannot stand in): the real block
 *    masks a planted key on echo, fwrite(STDOUT) and fwrite(STDERR), keeps the exit code and installs one
 *    buffer; required by another file it installs nothing; with the copy gone it says so on stderr.
 *
 * The --selftest branches of includes/env.php, includes/tiers.php and dashboard/includes/rail-labels.php
 * are not scripts the server runs (they print labels and paths, locally) and carry no block.
 *
 * Run: php tests/test_cli_secret_filter.php (exit 0 = every check passed). The deploy runs it among the
 * "site provers".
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

const MARK = 'if (!debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)) (function () {';
const BLOCK_END = '})();';
const REFERENCE = 'api/drip/sender.php';
const COPY = 'private/tools/secret_filter.php';
const COPY_DIR = 'private/tools/';
const DEPLOY_CONFIG = 'tools/prod-deploy-config.v2.json';
// A guard that refuses a web request: the if, then an exit or die before its brace closes.
const REFUSAL_GUARD = '/^\s*if\s*\(\s*(?:php_sapi_name\(\)|PHP_SAPI)\s*!==\s*\'cli\'\s*\)\s*\{[^}]*\b(?:exit|die)\b/m';
// What may run before the block in such a script, comments and whitespace aside: strict types, then the guard.
const ALLOWED_BEFORE = '/^(?:declare\(strict_types=1\);)?if\((?:php_sapi_name\(\)|PHP_SAPI)!==\'cli\'\)\{[^{}$]*\}$/';
// Libraries whose direct-run branch opens with the block: that branch's opening line, as tokens.
const LIBRARIES = [
    'includes/platform_mail.php' => 'if(PHP_SAPI===\'cli\'&&isset($argv[0])&&realpath($argv[0])===realpath(__FILE__)){',
];
// 2026-11-30: three in api/drip/, two in api/soundcloud/, one in api/spotify/. Fewer means the scan broke.
const MIN_SCRIPTS = 6;
const PLANTED = 'ab12ab12ab12ab12';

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

/** The code before offset $pos, as tokens with whitespace and comments dropped. */
function codeBefore(string $src, int $pos): string
{
    $out = '';
    foreach (token_get_all(substr($src, 0, $pos)) as $t) {
        if (is_array($t)) {
            if (!in_array($t[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $out .= $t[1];
            }
        } else {
            $out .= $t;
        }
    }
    return $out;
}

/** The block's code from the mark to its closing line, each line trimmed; null when there is none. */
function blockOf(string $src): ?string
{
    $start = strpos($src, MARK);
    $end = $start === false ? false : strpos($src, BLOCK_END, $start);
    if ($end === false) {
        return null;
    }
    return implode("\n", array_map('trim', explode("\n", substr($src, $start, $end + strlen(BLOCK_END) - $start))));
}

/**
 * Whether rsync's excludes keep this repo path out of the docroot mapping. An unanchored pattern matches the
 * end of a path at any depth; a trailing slash limits it to folders.
 */
function excluded(string $rel, array $patterns): bool
{
    $parts = explode('/', $rel);
    $n = count($parts);
    foreach ($patterns as $pat) {
        $folderOnly = str_ends_with($pat, '/');
        $p = rtrim($pat, '/');
        for ($j = $n; $j >= 1; $j--) {
            if ($folderOnly && $j === $n) {
                continue;
            }
            for ($k = 0; $k < $j; $k++) {
                if (fnmatch($p, implode('/', array_slice($parts, $k, $j - $k)), FNM_PATHNAME)) {
                    return true;
                }
            }
        }
    }
    return false;
}

/** Runs a PHP file in a child with HOME and USERPROFILE emptied: [exit code, stdout, stderr]. */
function runChild(string $file, string $cwd): array
{
    $env = getenv();
    $env['HOME'] = '';
    $env['USERPROFILE'] = '';
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $file],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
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
    if (!is_dir($dir)) {
        return true;
    }
    $deadline = microtime(true) + 15;
    $files = [];
    $dirs = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if ($f->isDir()) {
            $dirs[] = $f->getPathname();
        } else {
            $files[] = $f->getPathname();
        }
    }
    $dirs[] = $dir;
    foreach ($files as $f) {
        if (is_file($f)) {
            unlink($f);
        }
    }
    foreach ($dirs as $d) {
        while (is_dir($d) && count((array) scandir($d)) > 2) {
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(100000);
        }
        if (is_dir($d)) {
            rmdir($d);
        }
    }
    return !is_dir($dir);
}

$root = dirname(__DIR__);
$cfg = json_decode((string) file_get_contents("$root/" . DEPLOY_CONFIG), true, 512, JSON_THROW_ON_ERROR);
$main = $cfg['mappings'][0];
$excludes = $main['exclude'] ?? [];

// 1. The scripts.
$scripts = [];
$libs = [];
$walk = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static fn(SplFileInfo $f): bool => !in_array($f->getFilename(), ['.git', 'vendor', 'node_modules'], true)));
foreach ($walk as $f) {
    if ($f->getExtension() !== 'php') {
        continue;
    }
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    if (excluded($rel, $excludes)) {
        continue;
    }
    $src = (string) file_get_contents($f->getPathname());
    if (isset(LIBRARIES[$rel])) {
        $libs[$rel] = $src;
    } elseif (preg_match(REFUSAL_GUARD, $src) === 1) {
        $scripts[$rel] = $src;
    }
}
ksort($scripts);
check('the scan finds the deployable command-line scripts (at least ' . MIN_SCRIPTS . ', ' . REFERENCE . ' among them)',
    count($scripts) >= MIN_SCRIPTS && isset($scripts[REFERENCE]), count($scripts) . ': ' . implode(', ', array_keys($scripts)));
$reference = isset($scripts[REFERENCE]) ? blockOf($scripts[REFERENCE]) : null;
check(REFERENCE . ' carries the block', $reference !== null);
foreach ($scripts as $rel => $src) {
    $pos = strpos($src, MARK);
    $before = $pos === false ? '' : codeBefore($src, $pos);
    check("$rel carries the block once, with only its command-line guard before it",
        $pos !== false && substr_count($src, MARK) === 1 && preg_match(ALLOWED_BEFORE, $before) === 1,
        $pos === false ? 'no block' : 'code before it: ' . substr($before, 0, 160));
    check("$rel: the block is " . REFERENCE . "'s", $reference !== null && blockOf($src) === $reference);
}
foreach (LIBRARIES as $rel => $opening) {
    $src = $libs[$rel] ?? null;
    $pos = $src === null ? false : strpos($src, MARK);
    check("$rel carries the block as the first statement of its direct-run branch",
        $pos !== false && substr_count($src, MARK) === 1 && str_ends_with(codeBefore($src, $pos), $opening),
        $src === null ? 'not among the deployable files' : '');
    check("$rel: the block is " . REFERENCE . "'s", $reference !== null && $src !== null && blockOf($src) === $reference);
}

// 2. The deploy.
$copyMap = null;
foreach ($cfg['mappings'] as $m) {
    if (($m['local'] ?? '') === COPY_DIR) {
        $copyMap = $m;
    }
}
$beside = ltrim(dirname(rtrim($main['remote'], '/')) . '/tools/', './');
check('a mapping sends ' . COPY_DIR . " whole to the folder beside the docroot ($beside)",
    $copyMap !== null && ($copyMap['remote'] ?? '') === $beside && empty($copyMap['exclude']),
    $copyMap === null ? 'no such mapping' : 'remote ' . ($copyMap['remote'] ?? '?'));
check('the docroot mapping leaves ' . COPY_DIR . ' out, so the copy never lands under public_html/private/',
    in_array(COPY_DIR, $excludes, true));
$copySrc = is_file("$root/" . COPY) ? (string) file_get_contents("$root/" . COPY) : '';
check('the copy exists and defines secret_filter_install()', str_contains($copySrc, 'function secret_filter_install('));
$attrs = is_file("$root/.gitattributes") ? (string) file_get_contents("$root/.gitattributes") : '';
check('.gitattributes pins the copy -text', preg_match('~^' . preg_quote(COPY, '~') . '[ \t]+-text[ \t]*$~m', $attrs) === 1);

// 3. Behaviour, laid out as on the server.
$scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'od9-cli-filter-' . bin2hex(random_bytes(4));
$drip = $scratch . '/home/' . rtrim($main['remote'], '/') . '/api/drip';
$tools = $scratch . '/home/' . rtrim($beside, '/');
try {
    mkdir($drip, 0777, true);
    mkdir($tools, 0777, true);
    copy("$root/" . COPY, "$tools/secret_filter.php");
    $key = '"BW_" . "SESSION=" . str_repeat("ab12", 8)';
    file_put_contents("$drip/probe.php", "<?php\n" . ($reference ?? '') . "\n"
        . "echo $key . \"\\n\";\n"
        . "fwrite(STDOUT, $key . \"\\n\");\n"
        . "fwrite(STDERR, $key . \"\\n\");\n"
        . "echo 'level=' . ob_get_level() . \"\\n\";\n"
        . "exit(3);\n");
    [$rc, $out, $err] = runChild("$drip/probe.php", $drip);
    check('laid out as on the server, the block masks echo and fwrite(STDOUT)',
        !str_contains($out, PLANTED) && substr_count($out, '<redacted:') === 2,
        substr_count($out, '<redacted:') . ' redactions on stdout');
    check('... and fwrite(STDERR)', !str_contains($err, PLANTED) && substr_count($err, '<redacted:') === 1,
        substr_count($err, '<redacted:') . ' redactions on stderr');
    check('... finds the copy, keeps the exit code and installs one buffer',
        $rc === 3 && str_contains($out, 'level=1') && !str_contains($err, 'not found'), "exit $rc");

    file_put_contents("$drip/lib.php", "<?php\n" . ($reference ?? '') . "\n");
    file_put_contents("$drip/caller.php", "<?php\nrequire __DIR__ . '/lib.php';\necho 'level=' . ob_get_level() . \"\\n\";\n");
    [$rc, $out, $err] = runChild("$drip/caller.php", $drip);
    check('required by another file, the block installs nothing',
        $rc === 0 && str_contains($out, 'level=0') && !str_contains($err, 'not found'), "exit $rc");

    unlink("$tools/secret_filter.php");
    [$rc, $out, $err] = runChild("$drip/probe.php", $drip);
    check('with the copy gone, the walk says so and the planted key shows (so the checks above can fail)',
        $rc === 3 && str_contains($err, 'secret_filter.php not found') && str_contains($out, PLANTED), "exit $rc");
} finally {
    check('the scratch tree is removed', removeTree($scratch), $scratch);
}

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
