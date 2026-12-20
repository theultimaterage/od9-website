<?php
/**
 * No row of email_signups changes without the address's own signed link, and no sender emits an unsigned one
 * (TIER2 L149, 2026-12-07). Standalone, no PHPUnit:
 *
 *   php tests/test_unsubscribe_needs_a_signed_link.php    (exit 0 = all pass; section 5 needs local XAMPP)
 *
 * Until 2026-12-07 unsubscribe.php took `email` alone by GET or POST and checked a token only when the signup row had
 * a verification_token, which verify.php clears on confirmation: every confirmed subscriber could be unsubscribed by
 * anyone who knew the address, a mail scanner did it on GET, and the page told a stranger whether an address was on
 * the list. includes/unsubscribe_link.php now builds, checks and acts on a signed link; this proves it:
 *
 *   1. the token: it accepts its own address (any case, any surrounding space) and refuses another address, an empty
 *      token, a truncated one, and any token when there is no key; the key loads from its file and a short one is no
 *      key; the link and the List-Unsubscribe header carry the token;
 *   2. the page's decisions (od9_unsubscribe_handle) against an SQLite email_signups: a GET with a valid token changes
 *      nothing and reads nothing; a POST with one unsubscribes and calls the platform mirror; a one-click POST works
 *      with no guard and no session; no token, an empty one, the row's old verification token, another address's
 *      token or a truncated one writes nothing; no key writes nothing; the link form's answer for a listed and an
 *      unlisted address is byte-equal and reads no row; the link mail goes only to a subscribed row, once per window,
 *      with a link that verifies; a refused guard or limit sends nothing;
 *   3. the link mail renders in the site's layout with the signed link and no token left;
 *   4. the page's wiring: the real mirror, the session skipped for a one-click POST, the old header gone; and the
 *      builder scan: no file this site ships but the helper builds `unsubscribe.php?email=`, every List-Unsubscribe
 *      and every unsubscribe_url comes from the helper (vacuity: the helper and the senders are found);
 *   5. the real page on local Apache: a bare link shows the form, a signed one the confirm button, a signed one-click
 *      POST with no cookie answers 200 and sets none, an unsigned one 400. It uses an address that is on no list.
 *
 * Nothing here sends mail: every send is a stub that records its arguments.
 */
declare(strict_types=1);
// progress: ends within seconds; prints one PASS or FAIL line per check and a count at the end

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

chdir(dirname(__DIR__));
$root = dirname(__DIR__);

$pass = 0;
$fail = 0;
function ok(bool $cond, string $what): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS {$what}\n"; } else { $fail++; echo "FAIL {$what}\n"; }
}

require_once $root . '/includes/unsubscribe_link.php';
require_once $root . '/includes/od9_form_guard.php';      // FormGuardRefused, od9_form_over_limit()
require_once $root . '/includes/email_layout.php';
require_once $root . '/includes/drip_welcome.php';

const TEST_KEY = 'test-key-for-l149-unsubscribe-0123456789abcdef';
const OTHER_KEY = 'another-test-key-for-l149-unsubscribe-zyxwvuts';

// ---- 1. the token ----------------------------------------------------------------------------------------------
$t = od9_unsubscribe_token('fan@example.com', TEST_KEY);
ok(preg_match('/^[0-9a-f]{64}$/', $t) === 1, 'token: 64 hex characters');
ok(od9_unsubscribe_verify('fan@example.com', $t, TEST_KEY), 'token: accepts its own address');
ok(od9_unsubscribe_verify('  FAN@Example.com ', $t, TEST_KEY), 'token: accepts its own address in another case and with spaces around it');
ok(!od9_unsubscribe_verify('other@example.com', $t, TEST_KEY), 'token: refuses another address');
ok(!od9_unsubscribe_verify('fan@example.com', '', TEST_KEY), 'token: refuses an empty token');
ok(!od9_unsubscribe_verify('fan@example.com', substr($t, 0, 63), TEST_KEY), 'token: refuses a truncated token');
ok(!od9_unsubscribe_verify('fan@example.com', substr($t, 0, 32), TEST_KEY), 'token: refuses half a token');
ok(!od9_unsubscribe_verify('fan@example.com', strtoupper($t), TEST_KEY), 'token: refuses the token in capitals (the link carries lower case)');
ok(!od9_unsubscribe_verify('fan@example.com', $t, OTHER_KEY), 'token: refuses a token made under another key');
ok(!od9_unsubscribe_verify('fan@example.com', $t, ''), 'token: refuses everything when there is no key');
ok(!od9_unsubscribe_verify('', od9_unsubscribe_token('', TEST_KEY), TEST_KEY), 'token: refuses an empty address, even with the empty address\'s own token');

$tmp = sys_get_temp_dir() . '/od9-l149-' . bin2hex(random_bytes(4));
mkdir($tmp);
$keyFile = $tmp . '/unsubscribe.config.php';
file_put_contents($keyFile, "<?php\nputenv('OD9_UNSUBSCRIBE_KEY=" . TEST_KEY . "');\n");
$shortFile = $tmp . '/short.config.php';
file_put_contents($shortFile, "<?php\nputenv('OD9_UNSUBSCRIBE_KEY=too-short-a-key');\n");
putenv('OD9_UNSUBSCRIBE_KEY');
ok(od9_unsubscribe_key($tmp . '/absent.config.php') === '', 'key: no environment value and no file is no key');
ok(od9_unsubscribe_key($keyFile) === TEST_KEY, 'key: loaded from its file when the environment has none');
putenv('OD9_UNSUBSCRIBE_KEY');
ok(od9_unsubscribe_key($shortFile) === '', 'key: one shorter than ' . OD9_UNSUBSCRIBE_KEY_MIN . ' characters is no key');
// The edge, pinned: 31 characters is no key, 32 is a key (secret.sh generate makes 64).
foreach ([31 => '', 32 => str_repeat('k', 32)] as $n => $want) {
    $f = $tmp . "/edge{$n}.config.php";
    file_put_contents($f, "<?php\nputenv('OD9_UNSUBSCRIBE_KEY=" . str_repeat('k', $n) . "');\n");
    putenv('OD9_UNSUBSCRIBE_KEY');
    ok(OD9_UNSUBSCRIBE_KEY_MIN === 32 && od9_unsubscribe_key($f) === $want, "key: {$n} characters " . ($want === '' ? 'is no key' : 'is a key'));
}
putenv('OD9_UNSUBSCRIBE_KEY=' . TEST_KEY);

$url = od9_unsubscribe_url('sam+od9@example.com', TEST_KEY);
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
ok(strncmp($url, 'https://offda9.com/unsubscribe.php?email=sam%2Bod9%40example.com&token=', 70) === 0,
   'link: the address URL-encoded (a + stays a +), then the token');
ok(($q['email'] ?? '') === 'sam+od9@example.com' && od9_unsubscribe_verify($q['email'], (string) ($q['token'] ?? ''), TEST_KEY),
   'link: what the page reads back from it verifies');
ok(od9_unsubscribe_url('sam@example.com', '') === 'https://offda9.com/unsubscribe.php?email=sam%40example.com',
   'link: with no key it is the bare link, which only opens the form');
ok(od9_unsubscribe_header('sam@example.com', TEST_KEY) === '<' . od9_unsubscribe_url('sam@example.com', TEST_KEY) . '>, <mailto:contact@offda9.com?subject=unsubscribe>',
   'header: the signed link, then the mailto');
ok(od9_unsubscribe_header('sam@example.com', '') === '<mailto:contact@offda9.com?subject=unsubscribe>',
   'header: with no key, the mailto alone (a bare link cannot unsubscribe)');
require_once $root . '/includes/mail.php';
$msgWith = _od9_build_message('a@example.com', 'S', '<p>x</p>', 'x', 'noreply@offda9.com', 'OD9', 'contact@offda9.com', od9_unsubscribe_header('a@example.com', TEST_KEY), []);
$msgMailto = _od9_build_message('a@example.com', 'S', '<p>x</p>', 'x', 'noreply@offda9.com', 'OD9', 'contact@offda9.com', od9_unsubscribe_header('a@example.com', ''), []);
ok(strpos($msgWith, "\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n") !== false
   && strpos($msgMailto, "\r\nList-Unsubscribe: <mailto:contact@offda9.com?subject=unsubscribe>\r\n") !== false
   && strpos($msgMailto, 'List-Unsubscribe-Post') === false,
   'mail headers: one-click is offered with the signed link, and not for a mailto-only header');

// ---- 2. the page's decisions -----------------------------------------------------------------------------------
/** A fresh email_signups, shaped as the columns the page reads and writes. */
function fixture_db(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // NOCASE: the real column is varchar(255) utf8mb4_unicode_ci, UNIQUE (read on the local MySQL, 2026-12-07)
    $pdo->exec('CREATE TABLE email_signups (id INTEGER PRIMARY KEY, email TEXT NOT NULL COLLATE NOCASE UNIQUE, status TEXT NOT NULL,
                email_opt_in INTEGER NOT NULL, verification_token TEXT)');
    $pdo->exec("INSERT INTO email_signups VALUES
        (1, 'fan@example.com', 'active', 1, NULL),
        (2, 'pending@example.com', 'active', 0, 'oldverificationtoken'),
        (3, 'gone@example.com', 'unsubscribed', 0, NULL)");
    return $pdo;
}

/** The rows as one string, to see whether anything changed. */
function rows_of(PDO $pdo): string
{
    return json_encode($pdo->query('SELECT id, status, email_opt_in FROM email_signups ORDER BY id')->fetchAll(PDO::FETCH_NUM));
}

/** Dependencies that record every call; $refuse names a step that refuses. */
final class Rig
{
    public PDO $pdo;
    public int $pdoCalls = 0;
    public array $mirrored = [];
    public array $sent = [];
    public int $admits = 0;
    public int $limits = 0;
    public string $rateFile;

    public function __construct(string $rateFile, public ?string $refuse = null, public bool $sendOk = true)
    {
        $this->pdo = fixture_db();
        $this->rateFile = $rateFile;
    }

    public function deps(string $key = TEST_KEY, ?int $now = null): array
    {
        return [
            'key'       => $key,
            'pdo'       => function (): PDO { $this->pdoCalls++; return $this->pdo; },
            'mirror'    => function (string $email): void { $this->mirrored[] = $email; },
            'admit'     => function (): void {
                $this->admits++;
                if ($this->refuse === 'guard') {
                    throw new FormGuardRefused(FormGuard::REFUSED, 'no_page');
                }
            },
            'limit'     => function (): void {
                $this->limits++;
                if ($this->refuse === 'limit') {
                    throw new FormGuardRefused(OD9_FORM_LIMITED, 'rate');
                }
            },
            'send'      => function (string $to, string $url): bool { $this->sent[] = [$to, $url]; return $this->sendOk; },
            'now'       => $now,
            'rate_file' => $this->rateFile,
        ];
    }
}

$rateN = 0;
$rig = static function (?string $refuse = null) use ($tmp, &$rateN): Rig {
    return new Rig($tmp . '/rate-' . (++$rateN) . '.json', $refuse);
};
$fanToken = od9_unsubscribe_token('fan@example.com', TEST_KEY);
$pendingToken = od9_unsubscribe_token('pending@example.com', TEST_KEY);

// A GET with a valid token: the confirm button, nothing read, nothing written.
$r = $rig();
$before = rows_of($r->pdo);
$res = od9_unsubscribe_handle(['method' => 'GET', 'query' => ['email' => 'fan@example.com', 'token' => $fanToken], 'post' => []], $r->deps());
ok($res['view'] === 'confirm' && $res['status'] === 200 && $res['email'] === 'fan@example.com' && $res['token'] === $fanToken,
   'GET, valid token: the confirm button, carrying the address and its token');
ok(rows_of($r->pdo) === $before && $r->pdoCalls === 0 && $r->mirrored === [], 'GET, valid token: nothing read, nothing written, no mirror (a mail scanner follows links)');
ok(strpos(od9_unsubscribe_card($res), '<form class="unsub-confirm" action="unsubscribe.php" method="POST">') !== false
   && strpos(od9_unsubscribe_card($res), 'name="token" value="' . $fanToken . '"') !== false,
   'GET, valid token: the card posts the address and the token back');

// The button's POST with a valid token: unsubscribed, and the mirror told.
$r = $rig();
$res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => $fanToken]], $r->deps());
$row = $r->pdo->query('SELECT status, email_opt_in FROM email_signups WHERE id = 1')->fetch(PDO::FETCH_NUM);
ok($res['view'] === 'done' && $res['status'] === 200 && $row === ['unsubscribed', 0], 'POST, valid token: the row is unsubscribed and opted out');
ok($r->mirrored === ['fan@example.com'], 'POST, valid token: the platform mirror is told, once');
ok($r->admits === 0 && $r->limits === 0 && $r->sent === [], 'POST, valid token: no guard asked, nothing mailed (the token is the authority)');
$again = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => $fanToken]], $r->deps());
ok($again['view'] === 'done' && $r->mirrored === ['fan@example.com', 'fan@example.com'],
   'POST, valid token, twice: the same answer, and the mirror is told again (a mirror that failed on the first press is repaired by the next)');
ok(rows_of($r->pdo) === json_encode([[1, 'unsubscribed', 0], [2, 'active', 0], [3, 'unsubscribed', 0]]), 'POST, valid token: no other row changes');

// The one-click POST (RFC 8058): the token in the URL, the body List-Unsubscribe=One-Click, no session, no guard.
$r = $rig('guard');   // a guard that refuses everything: the one-click path must never ask it
$res = od9_unsubscribe_handle(['method' => 'POST', 'query' => ['email' => 'pending@example.com', 'token' => $pendingToken],
    'post' => ['List-Unsubscribe' => 'One-Click']], $r->deps());
ok($res['view'] === 'oneclick' && $res['status'] === 200, 'one-click POST, valid token: answered 200');
ok($r->pdo->query('SELECT status FROM email_signups WHERE id = 2')->fetchColumn() === 'unsubscribed' && $r->mirrored === ['pending@example.com'],
   'one-click POST, valid token: a row that still has a verification token is unsubscribed and mirrored');
ok($r->admits === 0 && $r->limits === 0, 'one-click POST: the guard is never asked (a mail client carries no session)');

// No token, an empty one, the row's own verification token, another address's token, a truncated one: no write.
$refused = [
    'GET, no token'                          => ['method' => 'GET', 'query' => ['email' => 'fan@example.com'], 'post' => []],
    'POST, no token'                         => ['method' => 'POST', 'query' => ['email' => 'fan@example.com'], 'post' => []],
    'POST, an empty token (the row has none)' => ['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => '']],
    'POST, the row\'s verification token'    => ['method' => 'POST', 'query' => [], 'post' => ['email' => 'pending@example.com', 'token' => 'oldverificationtoken']],
    'POST, another address\'s token'         => ['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => $pendingToken]],
    'POST, a truncated token'                => ['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => substr($fanToken, 0, 40)]],
    'POST, a token under another key'        => ['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => od9_unsubscribe_token('fan@example.com', OTHER_KEY)]],
];
foreach ($refused as $what => $req) {
    $r = $rig();
    $before = rows_of($r->pdo);
    $res = od9_unsubscribe_handle($req, $r->deps());
    ok($res['view'] === 'form' && $res['after'] === null && rows_of($r->pdo) === $before && $r->pdoCalls === 0 && $r->mirrored === [] && $r->sent === [],
       "{$what}: the form, nothing read, nothing written, nothing mailed");
}
$res = od9_unsubscribe_handle(['method' => 'GET', 'query' => ['email' => 'fan@example.com', 'token' => 'abc'], 'post' => []], $rig()->deps());
ok($res['notice'] !== null && strpos((string) $res['notice'], 'not valid') !== false && $res['email'] === 'fan@example.com',
   'GET, a wrong token: the form says the link is not valid and keeps the address typed in');
foreach (['no token' => [], 'a wrong token' => ['token' => $pendingToken]] as $what => $extra) {
    $r = $rig();
    $before = rows_of($r->pdo);
    $res = od9_unsubscribe_handle(['method' => 'POST', 'query' => ['email' => 'fan@example.com'] + $extra, 'post' => ['List-Unsubscribe' => 'One-Click']], $r->deps());
    ok($res['status'] === 400 && $res['view'] === 'refused' && rows_of($r->pdo) === $before && $r->pdoCalls === 0,
       "one-click POST, {$what}: 400 and nothing written");
}

// No key on the server: nothing verifies, nothing is written, the page says how to unsubscribe by mail.
foreach (['GET' => [[], ''], 'POST' => [['email' => 'fan@example.com', 'token' => $fanToken], ''], 'one-click POST' => [['List-Unsubscribe' => 'One-Click'], 'oneclick']] as $what => [$post, $kind]) {
    $r = $rig();
    $before = rows_of($r->pdo);
    $res = od9_unsubscribe_handle(['method' => $what === 'GET' ? 'GET' : 'POST', 'query' => ['email' => 'fan@example.com', 'token' => $fanToken], 'post' => $post], $r->deps(''));
    ok($res['view'] === 'nokey' && $res['status'] === ($kind === 'oneclick' ? 503 : 200) && rows_of($r->pdo) === $before && $r->pdoCalls === 0,
       "no key, {$what} with a token made under the real key: nothing written, the mail-us page" . ($kind === 'oneclick' ? ' (503)' : ''));
}
ok(strpos(od9_unsubscribe_card(['status' => 200, 'view' => 'nokey', 'email' => '', 'token' => '', 'notice' => null]), 'mailto:contact@offda9.com?subject=unsubscribe') !== false,
   'no key: the page gives the mailto way out');

// The link form: the same answer for a listed and an unlisted address, decided before any row is read.
$answers = [];
foreach (['fan@example.com', 'stranger@example.com', 'gone@example.com'] as $address) {
    $r = $rig();
    $res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['action' => 'send_link', 'email' => $address]], $r->deps());
    $answers[$address] = [$res, $r];
    ok($res['view'] === 'sent' && $res['status'] === 200 && $res['after'] instanceof Closure && $r->pdoCalls === 0 && $r->sent === [],
       "link form, {$address}: answered 'sent' before any row is read or any mail sent");
    ok($r->admits === 1 && $r->limits === 1, "link form, {$address}: the guard, then the limit, each asked once");
}
$card = static fn(array $res): string => od9_unsubscribe_card($res);
$strip = static fn(array $res): array => array_diff_key($res, ['after' => true]);
ok($strip($answers['fan@example.com'][0]) === $strip($answers['stranger@example.com'][0])
   && $card($answers['fan@example.com'][0]) === $card($answers['stranger@example.com'][0])
   && $card($answers['fan@example.com'][0]) === $card($answers['gone@example.com'][0]),
   'link form: the answer for a listed, an unlisted and an unsubscribed address is byte-equal');
ok(strpos($card($answers['fan@example.com'][0]), 'fan@example.com') === false, 'link form: the answer names no address');

// ...and after the answer, the mail goes only to a subscribed row.
[$res, $r] = $answers['fan@example.com'];
$outcome = ($res['after'])();
ok($outcome === 'sent' && count($r->sent) === 1 && $r->sent[0][0] === 'fan@example.com', 'after the answer: a subscribed address is mailed its link, once');
parse_str((string) parse_url($r->sent[0][1] ?? '', PHP_URL_QUERY), $q);
ok(($q['email'] ?? '') === 'fan@example.com' && od9_unsubscribe_verify('fan@example.com', (string) ($q['token'] ?? ''), TEST_KEY),
   'after the answer: the mailed link is that address\'s own signed link');
foreach (['stranger@example.com' => 'an unlisted', 'gone@example.com' => 'an unsubscribed'] as $address => $what) {
    [$res, $r] = $answers[$address];
    ok(($res['after'])() === 'not_listed' && $r->sent === [], "after the answer: {$what} address is mailed nothing");
}

// Once per address per window, whatever the case of the address typed.
$r = $rig();
$now = 1_800_000_000;
$ask = static function (string $address, int $at) use ($r): string {
    $res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['action' => 'send_link', 'email' => $address]], $r->deps(TEST_KEY, $at));
    return ($res['after'])();
};
ok($ask('fan@example.com', $now) === 'sent', 'window: the first ask is mailed');
ok($ask('fan@example.com', $now + 60) === 'window' && $ask('FAN@example.com', $now + 120) === 'window' && count($r->sent) === 1,
   'window: a second and a third ask inside the window (any case) send nothing');
ok($ask('fan@example.com', $now + OD9_UNSUBSCRIBE_LINK_WINDOW_SECONDS + 1) === 'sent' && count($r->sent) === 2, 'window: after it, one more is mailed');
$rateText = (string) @file_get_contents($r->rateFile);
ok($rateText !== '' && stripos($rateText, 'fan@example.com') === false, 'window: the count is kept by a hash, never the address');

// The window in its real place, beside the hourly limit's file: an hour of other form posts must not shorten it.
$logDir = $tmp . '/guard-logs';
mkdir($logDir);
putenv('FORM_GUARD_LOGDIR=' . $logDir);
$r = $rig();
$r->rateFile = '';
$deps = static fn(int $at): array => ['rate_file' => null] + $r->deps(TEST_KEY, $at);
$askReal = static function (int $at) use ($deps): string {
    $res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['action' => 'send_link', 'email' => 'fan@example.com']], $deps($at));
    return ($res['after'])();
};
ok(dirname(od9_unsubscribe_window_file()) === dirname(od9_form_rate_file()) && od9_unsubscribe_window_file() !== od9_form_rate_file(),
   'window file: its own, in the hourly limit\'s folder');
ok($askReal($now) === 'sent', 'window, real files: the first ask is mailed');
od9_form_over_limit('contact', '203.0.113.9', OD9_FORM_SENDS_PER_HOUR, 3600, $now + 3700);   // the hourly limit, an hour later
ok($askReal($now + 3800) === 'window' && count($r->sent) === 1, 'window, real files: an hourly-limit post an hour later does not cut the day-long window');
putenv('FORM_GUARD_LOGDIR');
foreach (glob($logDir . '/*') ?: [] as $f) {
    unlink($f);
}
rmdir($logDir);

// The window fails CLOSED: a window file that cannot be opened sends nothing (the answer was already the same page).
$r = $rig();
file_put_contents($tmp . '/not-a-folder', 'x');
$r->rateFile = $tmp . '/not-a-folder/unsubscribe-link-window.json';   // its folder is a file: it cannot be made
$prevLog = ini_set('error_log', $tmp . '/php-errors.log');
$res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['action' => 'send_link', 'email' => 'fan@example.com']], $r->deps());
$outcome = ($res['after'])();
ini_set('error_log', (string) $prevLog);
ok($res['view'] === 'sent' && $outcome === 'window' && $r->sent === [], 'window, its file cannot be opened: the same answer, and NO mail (fails closed)');
ok(strpos((string) @file_get_contents($tmp . '/php-errors.log'), 'fails closed') !== false, 'window, its file cannot be opened: the error log says so');
$prevLog = ini_set('error_log', $tmp . '/php-errors.log');
ok(od9_form_over_limit('contact', '203.0.113.9', 5, 3600, $now, $r->rateFile) === false,
   'the hourly limit\'s other callers still fail open (a broken counter must not silence the contact form)');
ini_set('error_log', (string) $prevLog);

// A refused guard, a refused limit, a bad address: nothing is mailed, and nothing is looked up.
foreach (['guard' => 'the guard refuses', 'limit' => 'the limit refuses'] as $step => $what) {
    $r = $rig($step);
    $res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['action' => 'send_link', 'email' => 'fan@example.com']], $r->deps());
    ok($res['view'] === 'form' && $res['after'] === null && $r->sent === [] && $r->pdoCalls === 0 && $res['notice'] !== null,
       "link form, {$what}: the form with its words, nothing looked up, nothing mailed");
    ok($step === 'guard' ? $r->limits === 0 : $r->admits === 1, "link form, {$what}: " . ($step === 'guard' ? 'the limit is not counted' : 'the guard came first'));
}
$r = $rig();
$res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['action' => 'send_link', 'email' => 'not an address']], $r->deps());
ok($res['view'] === 'form' && $res['after'] === null && $r->limits === 0 && $r->sent === [], 'link form, a bad address: the form, the limit not counted, nothing mailed');

// A database fault on the write is an error page, never "done".
$r = $rig();
$r->pdo->exec('DROP TABLE email_signups');
$prevLog = ini_set('error_log', $tmp . '/php-errors.log');
$res = od9_unsubscribe_handle(['method' => 'POST', 'query' => [], 'post' => ['email' => 'fan@example.com', 'token' => $fanToken]], $r->deps());
ini_set('error_log', (string) $prevLog);
ok($res['view'] === 'error' && $res['status'] === 500 && $r->mirrored === [], 'POST, valid token, the database fails: an error page (500), no mirror');
$prevLog = ini_set('error_log', $tmp . '/php-errors.log');
$res = od9_unsubscribe_handle(['method' => 'POST', 'query' => ['email' => 'fan@example.com', 'token' => $fanToken], 'post' => ['List-Unsubscribe' => 'One-Click']], $r->deps());
ini_set('error_log', (string) $prevLog);
ok($res['status'] >= 500 && $r->mirrored === [], 'one-click POST, valid token, the database fails: a 5xx, so the mail client never shows "unsubscribed" for a write that did not happen');

// ---- 3. the link mail ------------------------------------------------------------------------------------------
$link = od9_unsubscribe_url('fan@example.com', TEST_KEY);
[$subject, $html] = od9_unsubscribe_link_mail($link);
$escaped = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
ok($subject === 'Your OD9 unsubscribe link', 'link mail: its subject');
ok(substr_count($html, 'href="' . $escaped . '"') >= 2, 'link mail: the button and the footer both carry the signed link');
ok(strpos($html, '{{') === false && strpos($html, 'offda9.com/images/email/') !== false, 'link mail: the site\'s layout, no token left');
ok(preg_match('/unsubscribe\.php\?email=[^"&]*"/', $html) !== 1, 'link mail: no bare unsubscribe link anywhere in it');
$drip = od9_drip_render('<p>Hello {{first_name}}</p>', 'Subject', null, ['email' => 'sam+od9@example.com', 'first_name' => 'Sam']);
ok(strpos($drip, 'unsubscribe.php?email=sam%2Bod9%40example.com&amp;token=' . od9_unsubscribe_token('sam+od9@example.com', TEST_KEY) . '"') !== false,
   'drip mail: the footer carries the address\'s signed link (od9_drip_personalize)');
ok(strpos(od9_email_layout('<p>x</p>'), 'href="{{unsubscribe_url}}"') !== false, 'layout: with no link handed in, the footer is the {{unsubscribe_url}} token, never a bare link');

// ---- 4. the page's wiring and the builder scan ------------------------------------------------------------------
/** PHP with its comments removed; any other text as it is. */
function code_of(string $path): string
{
    $src = (string) file_get_contents($path);
    if (substr($path, -4) !== '.php') {
        return $src;
    }
    $code = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok)) {
            if ($tok[0] !== T_COMMENT && $tok[0] !== T_DOC_COMMENT) {
                $code .= $tok[1];
            }
        } else {
            $code .= $tok;
        }
    }
    return $code;
}

$page = code_of('unsubscribe.php');
$pageSrc = (string) file_get_contents('unsubscribe.php');
ok(strpos($pageSrc, 'otherwise we accept the') === false && strpos($pageSrc, '$_REQUEST') === false,
   'page: the old header ("otherwise we accept the" email alone) and $_REQUEST are gone');
ok(strpos($page, "require_once __DIR__ . '/includes/unsubscribe_link.php'") !== false && strpos($page, 'od9_unsubscribe_handle(') !== false
   && strpos($page, "'key'    => od9_unsubscribe_key()") !== false,
   'page: hands every decision to od9_unsubscribe_handle() with the key from its file');
ok(preg_match("/'mirror'\s*=>\s*static function \(string \\\$email\): void \{[^}]*od9_sp_audience_sync\(\\\$email, null, null, 'unsubscribed'\)/s", $page) === 1,
   'page: the mirror it hands in is the real one (od9_sp_audience_sync, \'unsubscribed\')');
$skip = strpos($page, 'if (!$od9_one_click) {');
$session = strpos($page, 'od9_form_guard_session();');
ok($skip !== false && $session !== false && $skip < $session && preg_match('/if \(!\$od9_one_click\) \{\s*od9_form_guard_session\(\);/', $page) === 1,
   'page: a one-click POST starts no session (RFC 8058: no cookie, no context)');
ok(preg_match('/\bUPDATE\b|\bINSERT\b|\bDELETE\b/i', $page) !== 1, 'page: writes nothing itself; the only write is od9_unsubscribe_apply()');
$helper = code_of('includes/unsubscribe_link.php');
ok(substr_count($helper, 'od9_send_mail(') === 0 && substr_count($page, 'od9_send_mail(') === 1,
   'page: the one mail it sends is the link mail, from the send step it hands in (after the guard and the limit)');

/** Where a shipped file builds a bare unsubscribe link, or hands a link or header in that is not the helper's. */
function builder_findings(string $path, string $code): array
{
    if ($path === 'includes/unsubscribe_link.php') {
        return [];   // the builder itself
    }
    $out = [];
    if (preg_match('/unsubscribe\.php\?email=/', $code) === 1) {
        $out[] = "{$path}: builds `unsubscribe.php?email=` itself";
    }
    // Asking the helper with an empty key is asking it for the bare link (or a mailto-only header).
    if (preg_match('/od9_unsubscribe_(?:url|header)\s*\((?:[^()]|\([^()]*\))*,\s*(?:\'\'|"")\s*\)/', $code) === 1) {
        $out[] = "{$path}: asks the helper for a link with an empty key (an unsigned link)";
    }
    // A value handed in is the helper's call, or a variable this file set from the helper's call; or, in the
    // mail transport (od9_send_mail, od9_send_via_platform), the caller's own option passed on unchanged:
    // $opts['<key>'] or a variable set from it. That is a forward, not a build, and it is safe because every
    // caller that sets the option is scanned here itself (TIER2 L322, 2026-12-20).
    $fromHelper = static function (string $rhs, string $helper, string $key = '') use ($code): bool {
        if (strpos($rhs, $helper . '(') !== false) {
            return true;
        }
        $opt = '\$opts\[[\'"]' . preg_quote($key, '/') . '[\'"]';
        if ($key !== '' && preg_match('/^\s*(?:\(string\)\s*)?' . $opt . '\s*$/', $rhs) === 1) {
            return true;
        }
        if (preg_match('/^\s*(\$\w+)\s*,?\s*$/', $rhs, $v) !== 1) {
            return false;
        }
        $var = preg_quote($v[1], '/');
        return preg_match('/' . $var . '\s*=\s*' . preg_quote($helper, '/') . '\(/', $code) === 1
            || ($key !== '' && preg_match('/' . $var . '\s*=\s*' . $opt . '\]/', $code) === 1);
    };
    if (preg_match_all('/[\'"]list_unsubscribe[\'"]\s*(?:=>|\]\s*=(?!=))([^;\]]*)/s', $code, $m)) {
        foreach ($m[1] as $rhs) {
            if (!$fromHelper($rhs, 'od9_unsubscribe_header', 'list_unsubscribe')) {
                $out[] = "{$path}: hands in a List-Unsubscribe that is not od9_unsubscribe_header()";
            }
        }
    }
    if (preg_match_all('/[\'"]unsubscribe_url[\'"]\s*(?:=>|\]\s*=(?!=))([^;\]]*)/s', $code, $m)) {
        foreach ($m[1] as $rhs) {
            if (!$fromHelper($rhs, 'od9_unsubscribe_url') && trim($rhs, " \t\r\n,") !== "'{{unsubscribe_url}}'") {
                $out[] = "{$path}: hands in an unsubscribe_url that is not od9_unsubscribe_url()";
            }
        }
    }
    return $out;
}
ok(builder_findings('x.php', "\$u = 'https://offda9.com/unsubscribe.php?email=' . rawurlencode(\$e);") !== []
   && builder_findings('x.php', "od9_send_mail(\$to, \$s, \$h, ['list_unsubscribe' => '<https://offda9.com/u?e=' . \$e . '>']);") !== []
   && builder_findings('x.php', "\$vars['unsubscribe_url'] = 'https://example.com/u';") !== []
   && builder_findings('x.php', "od9_send_mail(\$to, \$s, \$h, ['list_unsubscribe' => od9_unsubscribe_header(\$to)]);") === []
   && builder_findings('x.php', "\$vars['unsubscribe_url'] = od9_unsubscribe_url(\$to);") === []
   && builder_findings('x.php', "\$vars['unsubscribe_url'] = od9_unsubscribe_url(\$to, '');") !== []
   && builder_findings('x.php', "\$h = od9_unsubscribe_header(trim(\$r['email']), \"\");") !== []
   && builder_findings('x.php', "\$h = od9_unsubscribe_header(trim(\$r['email']));") === []
   && builder_findings('x.md', "Click https://offda9.com/unsubscribe.php?email={{EMAIL}} to leave") !== [],
   'builder scan detector: finds a hand-built link (in PHP or a mail body), a hand-built header, a hand-built unsubscribe_url and the helper asked with an empty key, and passes the helper\'s');
ok(builder_findings('x.php', "\$u = \$opts['list_unsubscribe'] ?? null; f(['list_unsubscribe' => \$u]);") === []
   && builder_findings('x.php', "\$p['list_unsubscribe'] = (string) \$opts['list_unsubscribe'];") === []
   && builder_findings('x.php', "\$u = \$_GET['u']; f(['list_unsubscribe' => \$u]);") !== []
   && builder_findings('x.php', "\$p['list_unsubscribe'] = \$opts['other'];") !== []
   && builder_findings('x.php', "\$p['list_unsubscribe'] = '<' . \$opts['list_unsubscribe'] . '>';") !== [],
   'builder scan detector: the transport passing on its caller\'s own list_unsubscribe is a forward, not a build (TIER2 L322); a value from anywhere else is still refused');

/** Every file the site ships or a sender runs from, found by walking the tree (a copy has no .git), secrets left out. */
function site_files(): array
{
    $skipDirs = '#^(\.git|tests|tools|docs|\.claude|vendor|node_modules|logs|cache|database|migrations|config|private)(/|$)#';
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator('.', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = ltrim(str_replace('\\', '/', substr($f->getPathname(), 1)), '/');
        $base = basename($p);
        if (preg_match($skipDirs, $p) || !preg_match('/\.(php|html?|js|md)$/', $p)
            || preg_match('/\.config\.php$|^\.env|^env\.php$|^config\.php$|^db\.php$/', $base)) {
            continue;
        }
        $files[] = $p;
    }
    sort($files);
    return $files;
}
$files = site_files();
$mdBodies = array_values(array_filter($files, static fn(string $p): bool => (bool) preg_match('#^email-templates/.*\.md$#', $p)));
ok(count($files) > 150 && in_array('includes/unsubscribe_link.php', $files, true) && in_array('api/drip/sender.php', $files, true)
   && $mdBodies !== [],
   'builder scan: walks the site (' . count($files) . ' files, the helper, the drip sender and ' . count($mdBodies) . ' .md mail bodies among them)');
$findings = [];
$headerUsers = [];
foreach ($files as $p) {
    $code = code_of($p);
    $findings = array_merge($findings, builder_findings($p, $code));
    if (strpos($code, 'od9_unsubscribe_header(') !== false || strpos($code, 'od9_unsubscribe_url(') !== false) {
        $headerUsers[] = $p;
    }
}
ok(preg_match('/unsubscribe\.php\?email=/', code_of('includes/unsubscribe_link.php')) === 1, 'builder scan (vacuity): the helper is the builder it finds');
ok($findings === [], 'builder scan: no file but the helper builds the link or hands in an unsigned one' . ($findings ? ' (' . implode('; ', $findings) . ')' : ''));
$senders = ['subscribe.php', 'api/drip/sender.php', 'api/drip/weekly_lovelogic_sender.php', 'founding_patron_launch_sender.php',
            'includes/drip_welcome.php', 'includes/platform_mail.php'];
ok(array_diff($senders, $headerUsers) === [], 'builder scan: every sender that had a bare link now calls the helper (' . implode(', ', array_diff($senders, $headerUsers) ?: ['all six']) . ')');
$weekly = code_of('api/drip/weekly_lovelogic_sender.php');
ok(preg_match("/'\{\{unsubscribe_url\}\}'\]/", $weekly) === 1 && strpos($weekly, 'od9_unsubscribe_url($r[\'email\'])') !== false,
   'weekly sender: personalize() resolves the layout\'s {{unsubscribe_url}} to the recipient\'s signed link');
$pers = strpos($weekly, '$personalized = personalize($html, $r);');
$leftAt = strpos($weekly, 'od9_drip_leftover_tokens($personalized)');
$sendAt = strpos($weekly, 'od9_send_mail($r[\'email\']');
ok($pers !== false && $leftAt !== false && $sendAt !== false && $pers < $leftAt && $leftAt < $sendAt
   && preg_match('/if \(\$left\) \{.*\bcontinue;/s', substr($weekly, $leftAt, $sendAt - $leftAt)) === 1
   && strpos($weekly, "require_once dirname(\$_layoutLib) . '/drip_welcome.php'") !== false,
   'weekly sender: a mail with a token left in it (an unresolved {{unsubscribe_url}} among them) is refused before it is sent');

// No script from another origin on this page: its URL can hold the address and its token.
ok(preg_match('/\$od9_no_third_party_scripts = true;\s*include __DIR__ \. \'\/includes\/footer\.php\';/', $page) === 1,
   'page: switches the footer\'s third-party scripts off before including it');
if (!defined('PLAUSIBLE_DOMAIN')) {
    define('PLAUSIBLE_DOMAIN', 'offda9.com');   // as production's config/analytics.php would, if it exists
}
$footerWith = (static function (bool $off): string {
    $od9_no_third_party_scripts = $off;
    $current_page = 'unsubscribe';
    ob_start();
    include 'includes/footer.php';
    return (string) ob_get_clean();
});
ok(strpos($footerWith(false), 'plausible.io') !== false && strpos($footerWith(true), 'plausible.io') === false,
   'footer: prints the analytics script on other pages, and not when the page switches it off');

// ---- 5. the real page on local Apache ---------------------------------------------------------------------------
// OD9_TEST_BASE points the HTTP sections at another copy of this tree that local Apache serves (the page mutants run
// on one: l149_page_mutants.py in the L149 fleet folder); by default, this checkout.
define('BASE', rtrim(getenv('OD9_TEST_BASE') ?: 'http://127.0.0.1/od9', '/'));
/**
 * One request. $jar keeps a visitor's cookies across requests; $timeout is the whole request's limit, so a page that
 * holds its answer behind a lock shows as a timeout (status 0).
 *
 * @return array{status: int, headers: string, body: string, seconds: float}
 */
function ask(string $method, string $path, ?string $body = null, ?string $jar = null, int $timeout = 30): array
{
    $ch = curl_init(BASE . $path);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout,
             CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
        $opts[CURLOPT_HTTPHEADER] = ['Content-Type: application/x-www-form-urlencoded'];
    }
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    curl_setopt_array($ch, $opts);
    $t0 = microtime(true);
    $raw = curl_exec($ch);
    $seconds = microtime(true) - $t0;
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $raw = is_string($raw) ? $raw : '';
    if ($raw === '') {
        $status = 0;   // nothing came back inside the limit
    }
    return ['status' => $status, 'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size), 'seconds' => $seconds];
}
putenv('OD9_UNSUBSCRIBE_KEY');
$devKey = od9_unsubscribe_key();   // the workstation's development key, the one local Apache loads
ok($devKey !== '', 'local: config/unsubscribe.config.php holds a development key (write one as its header says)');
if ($devKey !== '') {
    $probe = 'l149-http-probe@example.invalid';   // on no list: the page's reads find nothing to change
    $q = '?email=' . rawurlencode($probe);
    $signed = $q . '&token=' . od9_unsubscribe_token($probe, $devKey);
    $bare = ask('GET', '/unsubscribe.php' . $q);
    ok($bare['status'] === 200 && strpos($bare['body'], '<form class="unsub-form"') !== false && strpos($bare['body'], 'unsub-confirm') === false
       && strpos($bare['body'], 'value="' . $probe . '"') !== false,
       'local: a bare link shows the "email me the link" form with the address filled in, and no unsubscribe button');
    $confirm = ask('GET', '/unsubscribe.php' . $signed);
    ok($confirm['status'] === 200 && strpos($confirm['body'], '<form class="unsub-confirm"') !== false && strpos($confirm['body'], '<form class="unsub-form"') === false,
       'local: a signed link shows the confirm button');
    ok(preg_match('/^Cache-Control:\s*no-store\s*$/mi', $confirm['headers']) === 1 && preg_match('/^Cache-Control:\s*no-store\s*$/mi', $bare['headers']) === 1,
       'local: the confirm page and the form are never cached (their address holds the email, and the token)');
    $one = ask('POST', '/unsubscribe.php' . $signed, 'List-Unsubscribe=One-Click');
    ok($one['status'] === 200 && $one['body'] === '' && stripos($one['headers'], 'Set-Cookie') === false,
       'local: a signed one-click POST with no cookie answers 200, empty, and sets no cookie');
    $bad = ask('POST', '/unsubscribe.php' . $q . '&token=' . str_repeat('0', 64), 'List-Unsubscribe=One-Click');
    ok($bad['status'] === 400 && stripos($bad['headers'], 'Set-Cookie') === false, 'local: an unsigned one-click POST answers 400');
}

// ---- 6. the link form on local Apache: the answer first, then the lookup and the mail -----------------------------
// The page's real order, its real closures and its session release, which sections 1 to 4 cannot see. The test holds
// an exclusive lock on the link window's file, which the mail step must take before it sends: the answer has to arrive
// while the lock is held (an after-step run first would wait on the lock and the request would time out), the mail must
// not exist yet, and a second request in the same session must not wait either (the page closed its session before the
// mail step). Then the lock is released and the mail appears, holding the listed address's signed link; an unlisted
// address gets the byte-same answer and no mail. Local MAIL_DRIVER is `file`, so the mail is captured in
// logs/mail-outbox/ and never leaves this machine.
//
// Clean-up (also on a failure, through a shutdown function): the test's signup row is deleted by its own address and
// signup_source 'l149-test'; this test's keys are removed from the hourly limit's file (form 'unsubscribe' for the
// loopback addresses) and from the link window's file (the listed address), and nothing else in either file is touched.
// The hourly key is also removed BEFORE the posts, so earlier runs inside the hour never trip the limit.
const LOCAL_LOGS = 'logs';
function drop_count_keys(string $file, array $keys): void
{
    if (!is_file($file)) {
        return;
    }
    $fh = fopen($file, 'c+');
    if ($fh === false) {
        return;
    }
    flock($fh, LOCK_EX);
    $data = json_decode((string) stream_get_contents($fh), true);
    if (is_array($data)) {
        foreach ($keys as $k) {
            unset($data[$k]);
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) json_encode($data));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}
$hourKeys = array_map(static fn(string $ip): string => hash('sha256', 'od9-form-guard|unsubscribe|' . $ip), ['127.0.0.1', '::1']);
if ($devKey !== '') {
    require_once $root . '/config/database.php';
    $db = getDatabaseConnection();
    $tag = bin2hex(random_bytes(3));
    $listed = "l149-http-listed-{$tag}@example.com";
    $unlisted = "l149-http-unlisted-{$tag}@example.invalid";
    $windowKey = hash('sha256', 'od9-form-guard|unsubscribe-link|' . $listed);
    $rateFile = LOCAL_LOGS . '/form-guard-rate.json';
    $windowFile = LOCAL_LOGS . '/unsubscribe-link-window.json';
    $latest = LOCAL_LOGS . '/mail-outbox/_latest.eml';
    $jars = [];
    register_shutdown_function(static function () use ($db, $listed, $rateFile, $windowFile, $hourKeys, $windowKey, &$jars): void {
        $db->prepare("DELETE FROM email_signups WHERE email = ? AND signup_source = 'l149-test'")->execute([$listed]);
        drop_count_keys($rateFile, $hourKeys);
        drop_count_keys($windowFile, [$windowKey]);
        foreach ($jars as $j) {
            @unlink($j);
        }
    });
    $db->prepare("INSERT INTO email_signups (email, first_name, last_name, signup_source, ip_address, referrer_url,
                  is_verified, email_opt_in, status, verification_token, discord_user_id, created_at)
                  VALUES (?, 'L149', '', 'l149-test', '127.0.0.1', '', 1, 1, 'active', NULL, NULL, NOW())")->execute([$listed]);
    drop_count_keys($rateFile, $hourKeys);

    /** A visitor loads the form, waits out the guard's minimum, and posts $address; the answer is returned. */
    $post = static function (string $address, ?string &$jarOut = null) use (&$jars): array {
        $jar = (string) tempnam(sys_get_temp_dir(), 'l149');
        $jars[] = $jar;
        $jarOut = $jar;
        $page = ask('GET', '/unsubscribe.php', null, $jar);
        $proof = preg_match('/name="fg_proof" value="" data-fg="([0-9a-f]{32})"/', $page['body'], $m) === 1 ? $m[1] : '';
        usleep(3_300_000);   // past FormGuard::MIN_SECONDS (3)
        return ask('POST', '/unsubscribe.php', http_build_query(['action' => 'send_link', 'email' => $address, 'fg_ref' => '', 'fg_proof' => $proof]), $jar, 8);
    };
    $mailState = static fn(): string => is_file($latest) ? (string) md5_file($latest) . '@' . filemtime($latest) : 'none';

    if (!is_dir(LOCAL_LOGS)) {
        mkdir(LOCAL_LOGS, 0775, true);
    }
    $lock = fopen($windowFile, 'c+');
    $locked = $lock !== false && flock($lock, LOCK_EX);
    ok($locked, 'local link form: the test holds the link window\'s lock (' . $windowFile . ')');
    $before = $mailState();
    $answer = $post($listed, $jar);
    $mailDuringLock = $mailState();
    $second = ask('GET', '/unsubscribe.php', null, $jar, 6);
    if ($lock !== false) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    ok($answer['status'] === 200 && strpos($answer['body'], 'CHECK YOUR EMAIL') !== false,
       'local link form, a listed address: the answer arrives while the mail step is still held (' . round($answer['seconds'], 2) . ' s)');
    ok($mailDuringLock === $before, 'local link form, a listed address: no mail exists when the answer arrives');
    ok($second['status'] === 200 && strpos($second['body'], '<form class="unsub-form"') !== false,
       'local link form: a second request in the same session is not held by the mail step (' . round($second['seconds'], 2) . ' s; the page closed its session first)');
    $mail = '';
    for ($i = 0; $i < 40 && $mailState() === $before; $i++) {
        usleep(150_000);
    }
    $mail = $mailState() !== $before ? quoted_printable_decode((string) file_get_contents($latest)) : '';
    $wantLink = 'unsubscribe.php?email=' . rawurlencode($listed) . '&token=' . od9_unsubscribe_token($listed, $devKey);
    ok($mail !== '' && strpos($mail, "To: <{$listed}>") !== false && strpos($mail, 'Subject: Your OD9 unsubscribe link') !== false
       && strpos($mail, $wantLink) !== false,
       'local link form, a listed address: once the lock is released the link mail is written, to that address, with its own signed link');

    $afterListed = $mailState();
    $answerUnlisted = $post($unlisted);
    usleep(1_500_000);
    // Each visitor has its own session, so the signup popup's per-session proof differs; everything else must not.
    $unproved = static fn(string $b): string => (string) preg_replace('/data-fg="[0-9a-f]{32}"/', 'data-fg="*"', $b);
    $same = $answerUnlisted['status'] === 200 && $unproved($answerUnlisted['body']) === $unproved($answer['body']);
    if (!$same && getenv('L149_DUMP')) {
        file_put_contents(getenv('L149_DUMP') . '/listed.html', $answer['body']);
        file_put_contents(getenv('L149_DUMP') . '/unlisted.html', $answerUnlisted['body']);
    }
    ok($same, 'local link form: the answer for an unlisted address is byte-equal to the listed one\'s (but for the popup\'s per-visitor proof)');
    ok($mailState() === $afterListed, 'local link form, an unlisted address: no mail is written');
}

// ---- tidy ----
foreach (glob($tmp . '/*') ?: [] as $f) {
    unlink($f);
}
rmdir($tmp);

echo "{$pass} passed, {$fail} failed\n";
exit($fail === 0 && $pass > 0 ? 0 : 1);
