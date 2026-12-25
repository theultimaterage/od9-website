<?php
// output-filter: library (a standalone test; prints PASS/FAIL lines and no secret)
// progress: none; pure date arithmetic and three renders of one page in a child PHP, about two seconds
/**
 * TIER2 L586 item 5 (2026-12-25): with the bot silent, the call-in page named Wed/Fri/Sun at 4 PM whatever
 * had been set, so a moved hour (Christmas 2026 at 2 PM), a dark day and a show added on another weekday
 * were all wrong on the page for as long as the bot stayed down. The page now reads the schedule in the
 * LAST state the bot published (includes/callin_schedule.php). This pins:
 *
 *   - the calendar's arithmetic on fixed clocks: the list's own start, a dark day, an added day, the span's
 *     end, entries that cannot be read, the usual days and hour from the state, the open window;
 *   - that callin/index.php asks that calendar with the last state, not only a fresh one;
 *   - three renders of the real page in a child PHP (a stale state with a list, a fresh state, no state),
 *     in a scratch copy so the local state.json is never touched.
 *
 * Standalone:   php tests/test_callin_schedule.php        (exit 0 = all pass)
 */
declare(strict_types=1);
chdir(dirname(__DIR__));
require_once 'includes/callin_schedule.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $what): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS {$what}\n"; } else { $fail++; echo "FAIL {$what}\n"; }
}

$tz = new DateTimeZone('America/Chicago');
/** A Central clock time. */
function at(string $when): DateTimeImmutable
{
    global $tz;
    return new DateTimeImmutable($when, $tz);
}
/** What the page would name, or "none". */
function nxt(string $now, ?array $state): string
{
    $n = od9_callin_next_show(at($now), $state);
    return $n === null ? 'none' : $n->format('D Y-m-d H:i');
}

// The state the bot wrote on Thursday 2026-12-24 at noon Central: Friday moved to 14:00, Sunday usual,
// a show added on Thursday 12-31, and Wednesday 12-30 dark (inside the span, not in the list).
$listed = [
    'generated_at' => '2026-12-24T18:00:00+00:00',
    'valid_for_min' => 30,
    'show_days' => [2, 4, 6],
    'show_hour_ct' => 16,
    'upcoming' => [
        ['date' => '2026-12-25', 'start' => '14:00', 'source' => 'built-in list'],
        ['date' => '2026-12-27', 'start' => '16:00', 'source' => 'default'],
        ['date' => '2026-12-31', 'start' => '15:30', 'source' => 'set in Discord'],
        ['date' => '2027-01-01', 'start' => '16:00', 'source' => 'default'],
    ],
];

// --- the next show ---------------------------------------------------------------------------------------
ok(nxt('2026-12-24 12:00', null) === 'Fri 2026-12-25 16:00', 'no state at all: the usual calendar, Friday at the usual hour');
ok(nxt('2026-12-24 12:00', $listed) === 'Fri 2026-12-25 14:00', "the last state's list gives Friday its own start, 14:00");
ok(nxt('2026-12-25 13:59', $listed) === 'Fri 2026-12-25 14:00', 'a minute before its start, today still counts');
ok(nxt('2026-12-25 14:00', $listed) === 'Sun 2026-12-27 16:00', 'at its start today no longer counts: Sunday is next');
ok(nxt('2026-12-27 16:30', $listed) === 'Thu 2026-12-31 15:30',
   'a dark Wednesday inside the span is passed over, and the show added on a Thursday is named with its start');
ok(nxt('2027-01-14 17:00', $listed) === 'Fri 2027-01-15 16:00',
   "past the list's span (it ends 2027-01-14) the usual days and hour answer again");
ok(nxt('2027-01-02 09:00', $listed) === 'Fri 2027-01-15 16:00',
   'inside the span a date the list leaves out has no show, however usual its weekday');
// The span's two ends, on a state written on a Friday (2026-12-25), so both ends fall on a usual show day.
$friday = $listed;
$friday['generated_at'] = '2026-12-25T18:00:00+00:00';
ok(nxt('2027-01-14 17:00', $friday) === 'Sun 2027-01-17 16:00',
   "the span's last day (2027-01-15, a Friday the list leaves out) has no show: the span includes its last day");
$friday['upcoming'] = [['date' => '2026-12-27', 'start' => '16:00', 'source' => 'default']];
ok(nxt('2026-12-25 10:00', $friday) === 'Sun 2026-12-27 16:00',
   "the span's first day (the Friday it was written, left out of the list) has no show either");
$noList = ['generated_at' => '2026-12-24T18:00:00+00:00', 'show_days' => [1, 3], 'show_hour_ct' => 15];
ok(nxt('2026-12-24 12:00', $noList) === 'Thu 2026-12-24 15:00' && nxt('2026-12-24 15:00', $noList) === 'Tue 2026-12-29 15:00',
   "a state with no list (the bot before this change): its own show_days and show_hour_ct are used");
$odd = $listed;
$odd['upcoming'] = ['not a row', ['date' => 'nope', 'start' => '14:00'], ['date' => '2026-12-25', 'start' => '25:99'],
                    ['date' => '2026-12-27'], ['start' => '13:00']];
ok(nxt('2026-12-24 12:00', $odd) === 'Fri 2026-12-25 16:00',
   'a listed date whose start cannot be read is still a show day, at the usual hour');
ok(nxt('2026-12-25 17:00', $odd) === 'Sun 2026-12-27 16:00', 'a listed date with no start is a show day too');
$undated = $listed;
$undated['generated_at'] = 'when';
ok(nxt('2026-12-24 12:00', $undated) === 'Fri 2026-12-25 16:00',
   'a list beside an unreadable generated_at cannot say "no show": the usual calendar answers');
$badRule = ['generated_at' => '2026-12-24T18:00:00+00:00', 'show_days' => ['x', 9], 'show_hour_ct' => 99];
ok(nxt('2026-12-24 12:00', $badRule) === 'Fri 2026-12-25 16:00', 'show_days and show_hour_ct that make no sense are not used');
$empty = $listed;
$empty['upcoming'] = [];
ok(nxt('2026-12-24 12:00', $empty) === 'none' && nxt('2026-12-25 12:00', $empty) === 'Fri 2027-01-15 16:00',
   'an empty list means every day of its span is dark: no show inside three weeks, then the first one past the span');

// --- the open window with a silent bot ---------------------------------------------------------------------
$open = static fn(string $now, ?array $state): bool => od9_callin_calendar_open(at($now), $state);
ok(!$open('2026-12-25 13:44', $listed) && $open('2026-12-25 13:45', $listed),
   "the door opens 15 minutes before the day's own start (13:45 for a 14:00 show), not before");
ok($open('2026-12-25 17:00', $listed) && !$open('2026-12-25 17:01', $listed), 'and closes 3 hours after that start');
ok($open('2026-12-25 15:45', null) && !$open('2026-12-25 15:44', null)
   && $open('2026-12-25 19:00', null) && !$open('2026-12-25 19:01', null) && !$open('2026-12-24 16:30', null),
   'with no state the usual hour sets the window (15:45 to 19:00 on a Friday), and a Thursday opens nothing');
ok(!$open('2026-12-30 16:30', $listed), 'a dark Wednesday inside the span opens nothing');
ok($open('2026-12-31 15:20', $listed), 'a show added on a Thursday opens the door');
$late = $listed;
$late['upcoming'] = [['date' => '2026-12-25', 'start' => '22:30', 'source' => 'set in Discord']];
ok($open('2026-12-26 01:29', $late) && !$open('2026-12-26 01:31', $late),
   "a late show's three hours carry past midnight");

// --- the page asks this calendar, with the LAST state ------------------------------------------------------
$page = (string) file_get_contents('callin/index.php');
ok($page !== '', 'callin/index.php was read');
ok(str_contains($page, "require_once __DIR__ . '/../includes/callin_schedule.php';"), 'the page loads the calendar');
ok(preg_match('/\$next\s*=\s*od9_callin_next_show\(\$now,\s*\$lastState\)/', $page) === 1
   && preg_match('/\$open\s*=\s*od9_callin_calendar_open\(\$now,\s*\$lastState\)/', $page) === 1,
   'its next show and its open window both come from the calendar, given the last state');
ok(preg_match('/\$lastState\s*=\s*\$raw;\s*\n\s*\$gen\s*=/', $page) === 1,
   'the last state is kept BEFORE the freshness test, so a stale one still reaches the calendar');
ok(!str_contains($page, 'show_hour_ct') && !str_contains($page, 'function od9_next_show'),
   'the page no longer builds its own calendar from the usual hour');

// --- three renders of the real page ------------------------------------------------------------------------
/** Remove a scratch tree; Windows keeps a deleted file's entry for a moment, so the folder is retried. */
function rm_tree(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        for ($i = 0; $i < 40; $i++) {
            $done = $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            if ($done || !file_exists($f->getPathname())) { break; }
            usleep(50000);
        }
    }
    for ($i = 0; $i < 40 && is_dir($dir) && !@rmdir($dir); $i++) {
        usleep(50000);
    }
}

/** The page's output with this state file (null = none), run in a child PHP on a scratch copy. */
function render(?array $state): string
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'od9-callin-' . bin2hex(random_bytes(6));
    mkdir($root . '/callin', 0700, true);
    mkdir($root . '/includes', 0700, true);
    copy('callin/index.php', $root . '/callin/index.php');
    copy('includes/callin_schedule.php', $root . '/includes/callin_schedule.php');
    if ($state !== null) {
        file_put_contents($root . '/callin/state.json', json_encode($state));
    }
    // No callin_secret.config.php in the copy: the page is in its "lines are closed" form and never redirects.
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/callin/index.php') . ' 2>&1', $out, $rc);
    rm_tree($root);
    return "[exit {$rc}]\n" . implode("\n", $out);
}
function label(DateTimeImmutable $t): string
{
    return $t->format('l, M j') . ' · ' . $t->format('g:i A') . ' CT';
}
function clean(string $html): bool
{
    return str_starts_with($html, '[exit 0]') && preg_match('/Fatal error|Parse error|Warning|Notice|Deprecated/', $html) === 0;
}

$now = new DateTimeImmutable('now', $tz);
$tomorrow = $now->modify('+1 day')->setTime(13, 30);
$stale = [
    'generated_at' => $now->modify('-2 days')->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
    'valid_for_min' => 30,
    'open' => true,                          // a stale "open" must not decide anything either
    'next_show_utc' => '2020-01-01T00:00:00+00:00',
    'next_show_ct' => 'A LABEL FROM A STALE STATE',
    'show_days' => [2, 4, 6],
    'show_hour_ct' => 16,
    'upcoming' => [['date' => $tomorrow->format('Y-m-d'), 'start' => '13:30', 'source' => 'set in Discord']],
];
$html = render($stale);
ok(clean($html) && str_contains($html, 'Next show: <strong>' . label($tomorrow) . '</strong>'),
   "rendered with a two-day-old state: the page names tomorrow's 1:30 PM from that state's list");
ok(!str_contains($html, 'A LABEL FROM A STALE STATE'), "and does not print the stale state's own label");

$fresh = $stale;
$fresh['generated_at'] = $now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
$fresh['open'] = false;
$fresh['next_show_utc'] = $now->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
$fresh['next_show_ct'] = 'THE LABEL THE BOT WROTE';
$html = render($fresh);
ok(clean($html) && str_contains($html, 'Next show: <strong>THE LABEL THE BOT WROTE</strong>'),
   'rendered with a fresh state: the bot still decides, in its own words');

$html = render(null);
ok(clean($html) && preg_match('/Next show: <strong>(Wednesday|Friday|Sunday), [A-Z][a-z]{2} \d{1,2} · 4:00 PM CT<\/strong>/', $html) === 1,
   'rendered with no state file: the usual calendar, a Wednesday, Friday or Sunday at 4:00 PM');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 && $pass > 0 ? 0 : 1);
