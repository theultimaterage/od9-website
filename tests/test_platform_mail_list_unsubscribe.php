<?php
// output-filter: library (a standalone test; prints PASS/FAIL lines and no secret)
/**
 * TIER2 L322 (2026-12-20): od9 mail sent through the platform route carried NO List-Unsubscribe
 * header, because od9_send_mail()'s platform branch never handed its signed value to the engine
 * (the engine's webhooks/od9-send-email.php then sent only Brevo's tracking header). Standalone:
 *
 *   php tests/test_platform_mail_list_unsubscribe.php        (exit 0 = all pass)
 *
 * Pins: the payload carries the caller's value as list_unsubscribe, and no key when there is none;
 * od9_send_via_platform() posts that payload; od9_send_mail()'s platform branch passes $listUnsub;
 * and od9's own header value has the shape the engine accepts (core/ListUnsubscribe.php there:
 * <https://...> or <mailto:...> entries separated by commas). The engine's forwarding is pinned by
 * its tests/Unit/ListUnsubscribeTest.php.
 */
declare(strict_types=1);
chdir(dirname(__DIR__));
require 'includes/mail.php';
require_once 'includes/platform_mail.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $what): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS {$what}\n"; } else { $fail++; echo "FAIL {$what}\n"; }
}

$pair = '<https://offda9.com/unsubscribe.php?email=reader%40example.com&token=ab12>, <mailto:unsubscribe@offda9.com>';
$opts = ['template' => 'passthrough', 'unsubscribe_url' => 'https://offda9.com/u', 'list_unsubscribe' => $pair];
$p = od9_platform_send_payload('reader@example.com', 'Subject', '<p>Hi</p>', $opts);
ok(($p['list_unsubscribe'] ?? null) === $pair, "the payload carries the caller's List-Unsubscribe value");
ok($p['action'] === 'send' && $p['to'] === 'reader@example.com' && $p['template'] === 'passthrough'
   && $p['vars']['unsubscribe_url'] === 'https://offda9.com/u' && $p['track'] === true,
   'the rest of the payload is what it was');
$q = od9_platform_send_payload('reader@example.com', 'Subject', '<p>Hi</p>', ['unsubscribe_url' => 'https://offda9.com/u']);
ok(!array_key_exists('list_unsubscribe', $q), 'no value given, no key sent');

$plat = (string) file_get_contents('includes/platform_mail.php');
ok(preg_match('/function od9_send_via_platform\(.*?\$payload = od9_platform_send_payload\(\$to, \$subject, \$body_html, \$opts\);'
   . '\s*return od9_platform_email_post\(\$payload,/s', $plat) === 1,
   'od9_send_via_platform() posts the payload od9_platform_send_payload() builds');

$mail = (string) file_get_contents('includes/mail.php');
ok(preg_match("/od9_send_via_platform\\(\\\$to, \\\$subject, \\\$html, \\[(?:(?!\\]\\);).)*?'list_unsubscribe' => \\\$listUnsub,/s", $mail) === 1,
   "od9_send_mail()'s platform branch passes its \$listUnsub");

$engineItem = '<(?:https:\/\/|mailto:)[^<>\s]+>';
$engineShape = '/^' . $engineItem . '(?:\s*,\s*' . $engineItem . ')*$/i';
$signed = od9_unsubscribe_header('reader@example.com', 'k1');
ok(preg_match($engineShape, $signed) === 1 && str_starts_with($signed, '<https://offda9.com/unsubscribe.php?'),
   "od9's signed header value has the shape the engine accepts, with an https link (one-click)");
ok(preg_match($engineShape, od9_unsubscribe_header('reader@example.com', '')) === 1,
   "od9's keyless value (the mailto alone) has the shape the engine accepts");

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 && $pass > 0 ? 0 : 1);
