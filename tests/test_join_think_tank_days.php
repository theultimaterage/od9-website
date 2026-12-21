<?php
// output-filter: library (a standalone test; prints PASS/FAIL lines and no secret)
// progress: none; it reads one file, well under a second
/**
 * TIER2 L212 (2026-12-21): join.php said the Think Tank ran Mon/Wed/Thu/Sat while the bot runs it every
 * day (OD9-Discord-Bot cogs/think_tanks.py: three moments "every day in America/Chicago time", the room
 * at 18:00, no weekday filter). This pins the Join page's Think Tank item to "daily" and refuses a list
 * of weekdays beside it coming back. Standalone:
 *
 *   php tests/test_join_think_tank_days.php        (exit 0 = all pass)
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

$src = (string) file_get_contents('join.php');
ok($src !== '', 'join.php was read');
ok(preg_match('#<li>Think Tank discussions \(daily\)</li>#', $src) === 1, "join.php's Think Tank item reads (daily)");
ok(preg_match('/Think Tank[^<]{0,60}\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b/', $src) === 0,
   'no weekday list beside the Think Tank on join.php');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 && $pass > 0 ? 0 : 1);
