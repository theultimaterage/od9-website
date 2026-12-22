<?php
// output-filter: library (a standalone test; prints PASS/FAIL lines and repo-relative paths, no secret)
// progress: none; it tokenizes od9's tracked PHP files, a second or two
/**
 * TIER2 L554 (2026-12-21): PHP 8.5 deprecated curl_close(), which has done nothing since PHP 8.0 (a cURL
 * handle is an object, freed when its last reference goes). After offda9.com moved to ea-php86 on
 * 2026-12-21, every call wrote "Function curl_close() is deprecated since 8.5, as it has no effect since
 * PHP 8.0" to the site's error log: 78 lines by the first read after the switch, all from
 * includes/od9_read.php, where ea-php82 had logged none that day. The ten calls were deleted. Deleting a call that does nothing
 * changes no behaviour, and no site read its handle after the call (includes/platform_mail.php had already
 * moved to unset($ch)). A one-time sweep the same night, with the list PHP 8.6.1 itself marks deprecated
 * (48 functions, 58 constants, 31 methods), found nothing else deprecated in od9.
 *
 * This refuses a call coming back. It reads every tracked PHP file with PHP's own tokenizer, so a mention
 * in a comment or a string is not a call, and it first proves that reader on planted code: it must find
 * the plain, the @-silenced and the fully qualified call, and must not count a comment, a string, a method
 * or a static method of the same name. A reader that finds nothing cannot pass, and neither can a file
 * list that git did not produce.
 * Standalone:
 *
 *   php tests/test_no_curl_close_l554.php        (exit 0 = all pass)
 */
declare(strict_types=1);
chdir(dirname(__DIR__));

$pass = 0;
$fail = 0;
function ok(bool $cond, string $what): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS {$what}\n"; } else { $fail++; echo "FAIL {$what}\n"; }
}

/** Line numbers of every call to the global curl_close() in $src: not a method, a static method or a declaration. */
function curl_close_calls(string $src): array
{
    $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $notCall = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST];
    $tokens = token_get_all($src);
    $n = count($tokens);
    $lines = [];
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
            || strtolower(ltrim($t[1], '\\')) !== 'curl_close') {
            continue;
        }
        $p = $i - 1;
        while ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], $skip, true)) { $p--; }
        if ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], $notCall, true)) { continue; }
        $q = $i + 1;
        while ($q < $n && is_array($tokens[$q]) && in_array($tokens[$q][0], $skip, true)) { $q++; }
        if ($q < $n && $tokens[$q] === '(') { $lines[] = $t[2]; }
    }
    return $lines;
}

$planted = <<<'PHP'
<?php
$ch = curl_init('https://example.org/');
curl_close($ch);
@curl_close($ch);
\curl_close($ch);
PHP;
ok(curl_close_calls($planted) === [3, 4, 5],
   'the reader finds a plain, an @-silenced and a fully qualified call (planted on lines 3, 4 and 5)');

$quiet = <<<'PHP'
<?php
// curl_close($ch) in a line comment
/* curl_close($ch) in a block comment */
$s = 'curl_close($ch)';
$o->curl_close($ch);
Pool::curl_close($ch);
unset($ch); // curl_close() deprecated on PHP 8.5 (no-op since 8.0)
PHP;
ok(curl_close_calls($quiet) === [], 'the reader counts no comment, string, method or static method as a call');

$proc = proc_open(['git', 'ls-files', '-z', '--', '*.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$list = '';
$rc = -1;
if (is_resource($proc)) {
    $list = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
}
$files = array_values(array_filter(explode("\0", $list), static fn (string $f): bool => $f !== ''));
ok($rc === 0, "git listed the tracked PHP files (exit {$rc})");
ok(count($files) >= 50 && in_array('index.php', $files, true),
   'the list is the whole site (' . count($files) . ' files, index.php among them)');

$found = [];
foreach ($files as $f) {
    $src = file_get_contents($f);
    if ($src === false) {
        $found[] = "{$f}: unreadable";
        continue;
    }
    foreach (curl_close_calls($src) as $line) {
        $found[] = "{$f}:{$line}";
    }
}
ok($found === [], 'no tracked PHP file calls curl_close()' . ($found === [] ? '' : ': ' . implode(', ', $found)));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 && $pass > 0 ? 0 : 1);
