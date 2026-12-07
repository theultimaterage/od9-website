<?php
// output-filter: library (it prints nothing; api/drip/sender.php and api/drip/event_processor.php require it after
// their secret-filter block has installed the filter)
/**
 * OD9's welcome drip: who is enrolled in it, and what a drip mail must pass before it is sent (TIER2 L211,
 * 2026-11-30, on the founder's "yes build it, and send the 7 existing ones too").
 *
 * Why. The welcome sequence (8 mails over 14 days, od9_drip_steps) was built for e-mail signups (its trigger_type
 * is 'signup'), but nothing ever enrolled one: event_processor.php enrolled only from the bot's Discord events, which
 * need an e-mail linked to a Discord id, and 0 of 61 signups had one. Read on the box 2026-11-30: 0 enrolments ever,
 * so the 7 people who confirmed on offda9.com from 2026-05-21 to 2026-11-28 got no welcome. Two more faults sat in
 * the send path, unreached only because nothing had ever been sent: unsubscribe.php marks the signup and never the
 * enrolment, and the sender never looked, so an address unsubscribed mid-series would have kept getting mail; and
 * welcome-day3 carried {{chapter:ch1}}, a token nothing resolves, which would have gone out raw.
 *
 * What.
 *  - od9_drip_enroll_confirmed_signups(): enrols in 'welcome' every signup that is confirmed, opted in and active
 *    and whose address has no welcome enrolment yet. event_processor.php runs it every five minutes, so a
 *    confirmation is picked up on its next run, and the signups confirmed before this existed (6 opted in on
 *    2026-11-30; a 7th had unsubscribed and is never mailed) are enrolled on the first run after the deploy.
 *    od9_drip_enrollments.discord_user_id is NOT NULL and unique with the sequence, so a signup's key there is
 *    'signup:<email_signups.id>'; a Discord id is 15 to 25 digits, so the two kinds of key never collide.
 *  - od9_drip_signup_blocks(): the sender's check before every send. An address whose signup row is unsubscribed
 *    or not opted in gets no more drip mail, and the sender closes its enrolment as 'unsubscribed'.
 *  - od9_drip_template_parts(): a template may open with <!-- subject: ... --> and <!-- preheader: ... -->, so the
 *    words a subscriber sees live in the repo beside the body and ship with the deploy; the step's subject in the
 *    database is the fallback.
 *  - od9_drip_leftover_tokens(): the sender refuses a rendered mail with a {{token}} still in it.
 *  - od9_drip_personalize(): sender.php's personalize(), moved here unchanged, so the test renders with the real one.
 *
 * Proved by tests/test_drip_welcome.php.
 */

require_once __DIR__ . '/email_layout.php';
require_once __DIR__ . '/unsubscribe_link.php';   // the signed unsubscribe link (TIER2 L149)

const OD9_WELCOME_SEQUENCE = 'welcome';
const OD9_SIGNUP_KEY_PREFIX = 'signup:';

/**
 * Render a drip mail the way the sender sends it: the shared layout around the body, then personalize(). The
 * footer's unsubscribe link is the {{unsubscribe_url}} token, which personalize() URL-encodes. The layout's default
 * puts the bare address in the link, where a '+' in an address reads as a space and the unsubscribe misses the row
 * (found by tests/test_drip_welcome.php on 2026-11-30, before any drip mail had been sent).
 *
 * @param array<string, mixed> $en the sender's row, with email and first_name
 */
function od9_drip_render(string $body, string $subject, ?string $preheader, array $en): string
{
    return od9_drip_personalize(
        od9_email_layout($body, ['title' => $subject, 'preheader' => $preheader, 'unsubscribe_url' => '{{unsubscribe_url}}']),
        $en
    );
}

/**
 * Enrol in the welcome series every confirmed, opted-in, active signup whose address has no welcome enrolment.
 *
 * @return array{enrolled: list<int>, note: ?string} the email_signups ids this call enrolled, and why none could be
 *         (the welcome sequence has no active step 0), else null
 */
function od9_drip_enroll_confirmed_signups(PDO $pdo): array
{
    $step0 = $pdo->prepare(
        "SELECT st.delay_hours FROM od9_drip_sequences s
         JOIN od9_drip_steps st ON st.sequence_id = s.sequence_id AND st.step_number = 0
         WHERE s.sequence_name = ? AND s.is_active = 1 AND st.is_active = 1
         LIMIT 1"
    );
    $step0->execute([OD9_WELCOME_SEQUENCE]);
    $delay = $step0->fetchColumn();
    if ($delay === false) {
        return ['enrolled' => [], 'note' => 'the welcome sequence has no active step 0, so no signup was enrolled'];
    }
    $due = $pdo->prepare(
        "SELECT es.id, es.email FROM email_signups es
         WHERE es.is_verified = 1 AND es.email_opt_in = 1 AND es.status = 'active'
           AND NOT EXISTS (SELECT 1 FROM od9_drip_enrollments en
                           WHERE en.sequence_name = ? AND en.email = es.email)
         ORDER BY es.id"
    );
    $due->execute([OD9_WELCOME_SEQUENCE]);
    $ins = $pdo->prepare(
        "INSERT INTO od9_drip_enrollments
            (discord_user_id, email, sequence_name, current_step, next_send_at, status, source, metadata)
         VALUES (?, ?, ?, 0, DATE_ADD(NOW(), INTERVAL ? HOUR), 'active', 'signup', ?)"
    );
    $enrolled = [];
    foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ins->execute([
            OD9_SIGNUP_KEY_PREFIX . $row['id'], $row['email'], OD9_WELCOME_SEQUENCE, (int) $delay,
            json_encode(['email_signup_id' => (int) $row['id'], 'enrolled_by' => 'a confirmed signup']),
        ]);
        $enrolled[] = (int) $row['id'];
    }
    return ['enrolled' => $enrolled, 'note' => null];
}

/**
 * True when the drip must not mail this enrolment's address: its signup row (the sender joins it on the e-mail) is
 * unsubscribed or not opted in. No signup row at all (an address from a Patreon link) is not a block.
 *
 * @param array<string, mixed> $row the sender's row, with signup_id, signup_status and signup_opt_in
 */
function od9_drip_signup_blocks(array $row): bool
{
    if (($row['signup_id'] ?? null) === null) {
        return false;
    }
    return ($row['signup_status'] ?? '') !== 'active' || (int) ($row['signup_opt_in'] ?? 0) !== 1;
}

/**
 * Split a template's leading <!-- subject: ... --> and <!-- preheader: ... --> comments from its body.
 *
 * @return array{subject: ?string, preheader: ?string, body: string}
 */
function od9_drip_template_parts(string $fragment): array
{
    $found = ['subject' => null, 'preheader' => null];
    while (preg_match('/\A\s*<!--\s*(subject|preheader):\s*(.*?)\s*-->/s', $fragment, $m) === 1) {
        $found[$m[1]] = $m[2] === '' ? null : $m[2];
        $fragment = substr($fragment, strlen($m[0]));
    }
    return ['subject' => $found['subject'], 'preheader' => $found['preheader'], 'body' => ltrim($fragment, "\r\n")];
}

/**
 * Every {{token}} left in a rendered mail. The sender never sends a mail that has one.
 *
 * @return list<string>
 */
function od9_drip_leftover_tokens(string $html): array
{
    preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $html, $m);
    return array_values(array_unique($m[1]));
}

/**
 * Resolve the greeting and unsubscribe tokens in a rendered mail (sender.php's personalize(), moved here unchanged).
 * Greets by the real first name from email_signups, with a friendly fallback, never the address's local part, which
 * reads robotic.
 *
 * @param array<string, mixed> $en the sender's row, with email and first_name
 */
function od9_drip_personalize(string $html, array $en): string
{
    $first = trim((string)($en['first_name'] ?? ''));
    $name = $first !== '' ? $first : 'Friend';
    $unsubUrl = htmlspecialchars(od9_unsubscribe_url((string) $en['email']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return str_replace(
        ['{{username}}', '{{first_name}}', '{{FIRST_NAME}}', '{{NAME}}', '{{email}}', '{{EMAIL}}', '{{unsubscribe_url}}', '{{UNSUBSCRIBE_URL}}'],
        [
            htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($en['email'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            htmlspecialchars($en['email'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $unsubUrl,
            $unsubUrl,
        ],
        $html
    );
}
