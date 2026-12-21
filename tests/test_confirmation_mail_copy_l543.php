<?php
// output-filter: library (a standalone test; prints PASS/FAIL lines and no secret)
// progress: none; it reads one file, well under a second
/**
 * TIER2 L543 (2026-12-21): every new subscriber's confirmation mail said it starts "transmissions from the
 * movement - the climb up the Kardashev scale through STEAM", a manifesto claim, while the welcome mails had
 * been taken off the manifesto (L211) and the site's own Kardashev claims are held for its rewrite (L212).
 * And while od9's mail hold stands (includes/email_hold.php) a confirmed subscriber is sent nothing, so a
 * promise of mail to come was untrue too. His word, 2026-12-21: "Sure, might as well go with Option 1 now".
 * The sentence now says what OD9 is, as the welcome-day0 mail does, and promises no send. This pins the
 * confirmation mail's copy inside sendVerificationEmail() and refuses the manifesto's words coming back.
 * Standalone:
 *
 *   php tests/test_confirmation_mail_copy_l543.php        (exit 0 = all pass)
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

$src = (string) file_get_contents('subscribe.php');
ok($src !== '', 'subscribe.php was read');
$start = strpos($src, 'function sendVerificationEmail(');
ok($start !== false, 'subscribe.php defines sendVerificationEmail()');
$next = $start === false ? false : strpos($src, "\nfunction ", $start + 10);
$body = $start === false ? '' : substr($src, $start, $next === false ? null : $next - $start);
ok(str_contains($body, 'od9_send_mail('), "the function read is the one that sends the confirmation mail");

ok(str_contains($body, 'OD9 is a community in Discord, a live show on YouTube and a music label out of Chicago, '
                     . 'and one rule runs all three: evidence over faith.'),
   'the confirmation mail says what OD9 is, as the welcome-day0 mail does');
ok(preg_match('/Kardashev|STEAM|transmissions/i', $body) === 0,
   'no Kardashev, STEAM or transmissions in the confirmation mail (manifesto claims, L211/L212)');
ok(preg_match('/start receiving|you will (?:get|receive)|weekly/i', $body) === 0,
   'the confirmation mail promises no send (od9 mail is held: includes/email_hold.php)');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 && $pass > 0 ? 0 : 1);
