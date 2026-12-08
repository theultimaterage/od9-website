<?php
// output-filter: library (it prints nothing; unsubscribe.php renders what od9_unsubscribe_handle() decides)
declare(strict_types=1);

/**
 * The signed unsubscribe link: the one place a link to unsubscribe.php is built, checked and acted on (TIER2 L149,
 * 2026-12-07).
 *
 * WHY
 * ---
 * Until this file, unsubscribe.php took `email` alone by GET or POST and checked a token only when the signup row
 * still had a verification_token, which verify.php clears on confirmation: anyone who knew a confirmed subscriber's
 * address could unsubscribe it by loading one URL, a mail scanner following the link did it on GET, and "couldn't
 * find ... in our list" told a stranger whether an address was on the list. None of the eight places that built the
 * link carried a token at all.
 *
 * WHAT
 * ----
 * The token is hash_hmac('sha256', 'unsub-v1|' . lower(trim(address)), KEY), compared with hash_equals. It needs no
 * row and no column, so every sender that has an address can sign it, and a link in a mail sent years ago still
 * works for as long as KEY stands. KEY is a secret used for nothing else (OD9_UNSUBSCRIBE_KEY, putenv'd by
 * config/unsubscribe.config.php, written on the server by `secret.sh deploy --target unsubscribe-key`; a rotation
 * of any other secret must not kill every link already sent). With no key, or one shorter than
 * OD9_UNSUBSCRIBE_KEY_MIN, nothing verifies and the page writes nothing (it says how to unsubscribe by mail).
 *
 * The page (unsubscribe.php, which hands od9_unsubscribe_handle() its real dependencies):
 *   - GET with a valid token shows a confirm button and never writes (mail scanners follow links);
 *   - POST with a valid token writes: the page's button, and the mail client's one-click POST (RFC 8058,
 *     `List-Unsubscribe=One-Click` in the body). The token in the URL is the authority: no cookie, no session;
 *   - no token or a wrong one (every link sent before this file, and a typed address) writes nothing and shows a
 *     form, behind the site's form guard and hourly limit, that mails the address its own signed link. The answer is
 *     decided before the database is read, so it is the same page for an address on the list and one that is not;
 *     the lookup and the mail run after the answer (od9_unsubscribe_send_link), and an address gets at most one
 *     such mail per OD9_UNSUBSCRIBE_LINK_WINDOW_SECONDS.
 *
 * Vendor: RFC 8058, https://www.rfc-editor.org/rfc/rfc8058 ("The URI SHOULD include an opaque identifier or another
 * hard-to-forge component"; the one-click POST "MUST NOT include cookies, HTTP authorization, or any other context
 * information"). Google, https://support.google.com/a/answer/81126 (one-click unsubscribe for subscribed messages).
 *
 * Provers: tests/test_unsubscribe_needs_a_signed_link.php (the token, the page's decisions, the link mail, and the
 * builder scan: no shipped file but this one builds `unsubscribe.php?email=`); tests/test_public_forms_use_the_guard.php
 * (the link form is a guarded door: guard, then the limit, then the mail).
 */

const OD9_UNSUBSCRIBE_KEY_ENV = 'OD9_UNSUBSCRIBE_KEY';

/** A key shorter than this is treated as no key (secret.sh generate makes 64 hex characters by default). */
const OD9_UNSUBSCRIBE_KEY_MIN = 32;

/** One link mail per address in this many seconds, however many times the form is sent for it. */
const OD9_UNSUBSCRIBE_LINK_WINDOW_SECONDS = 86400;

/** The second half of every List-Unsubscribe header: it works with or without the key. */
const OD9_UNSUBSCRIBE_MAILTO = 'mailto:contact@offda9.com?subject=unsubscribe';

/**
 * The key, loaded from config/unsubscribe.config.php when the environment has none; '' when there is none or it is
 * too short. $file stands in for the config file in tests.
 */
function od9_unsubscribe_key(?string $file = null): string
{
    $value = getenv(OD9_UNSUBSCRIBE_KEY_ENV);
    if (!is_string($value) || $value === '') {
        $file = $file ?? dirname(__DIR__) . '/config/unsubscribe.config.php';
        if (is_file($file)) {
            require_once $file;
        }
        $value = getenv(OD9_UNSUBSCRIBE_KEY_ENV);
    }
    $value = is_string($value) ? trim($value) : '';
    return strlen($value) >= OD9_UNSUBSCRIBE_KEY_MIN ? $value : '';
}

/** The address as the token signs it. */
function od9_unsubscribe_normal(string $email): string
{
    return strtolower(trim($email));
}

/** The token for $email under $key. Pure. */
function od9_unsubscribe_token(string $email, string $key): string
{
    return hash_hmac('sha256', 'unsub-v1|' . od9_unsubscribe_normal($email), $key);
}

/** Is $token the token for $email? False with no key, no address, or anything but 64 hex characters. */
function od9_unsubscribe_verify(string $email, string $token, ?string $key = null): bool
{
    $key = $key ?? od9_unsubscribe_key();
    if ($key === '' || trim($email) === '' || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
        return false;
    }
    return hash_equals(od9_unsubscribe_token($email, $key), $token);
}

/**
 * The link for $email, signed. With no key it is the bare link, which the page answers with the form (it can
 * unsubscribe nothing by itself), and the error log says so once per process: mail still carries a working way out.
 */
function od9_unsubscribe_url(string $email, ?string $key = null): string
{
    $key = $key ?? od9_unsubscribe_key();
    $url = 'https://offda9.com/unsubscribe.php?email=' . rawurlencode(trim($email));
    if ($key === '') {
        static $said = false;
        if (!$said) {
            $said = true;
            error_log('[unsubscribe] no key (config/unsubscribe.config.php): this process sends unsigned unsubscribe links, which only open the form');
        }
        return $url;
    }
    return $url . '&token=' . od9_unsubscribe_token($email, $key);
}

/**
 * The List-Unsubscribe header value for $email: the signed link, then the mailto. With no key it is the mailto alone:
 * a bare link cannot unsubscribe, so a mail client must not be offered one-click for it (includes/mail.php adds the
 * List-Unsubscribe-Post line only when the header carries a web link).
 */
function od9_unsubscribe_header(string $email, ?string $key = null): string
{
    $key = $key ?? od9_unsubscribe_key();
    if ($key === '') {
        return '<' . OD9_UNSUBSCRIBE_MAILTO . '>';
    }
    return '<' . od9_unsubscribe_url($email, $key) . '>, <' . OD9_UNSUBSCRIBE_MAILTO . '>';
}

/**
 * Unsubscribe $email: the signup row's status and opt-in, then the platform mirror. Only ever called with a verified
 * token. Returns 'done', 'already' (the row was unsubscribed before) or 'none' (no row). The platform mirror is told
 * on 'already' too: it is an idempotent upsert that only logs a failure (includes/sp_audience_sync.php), so a mirror
 * that failed on the first press is repaired by the next one instead of leaving the platform row 'active' for good.
 *
 * @param callable(string): void $mirror
 */
function od9_unsubscribe_apply(PDO $pdo, string $email, callable $mirror): string
{
    $stmt = $pdo->prepare('SELECT id, status FROM email_signups WHERE email = ? LIMIT 1');
    $stmt->execute([trim($email)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return 'none';
    }
    if ($row['status'] === 'unsubscribed') {
        $mirror(trim($email));   // again: repairs a mirror that failed on an earlier press
        return 'already';
    }
    $up = $pdo->prepare("UPDATE email_signups SET status = 'unsubscribed', email_opt_in = 0 WHERE id = ?");
    $up->execute([$row['id']]);
    // Consent revocation must reach the platform mirror too: before 2026-08-27 an od9 unsubscribe left the platform
    // row 'active', which a future platform campaign would happily mail.
    $mirror(trim($email));
    return 'done';
}

/**
 * After the page has answered: mail $email its signed link when it is on the list and has had no such mail inside
 * the window. Returns 'sent', 'failed', 'not_listed' or 'window'. The window is counted by od9_form_over_limit(),
 * per hashed address (never the address), in a file of ITS OWN beside the hourly limit's (od9_unsubscribe_window_file):
 * that function prunes every key in its file to the window of whoever calls it, so in the hourly limit's file the
 * next form post anywhere on the site would cut this day-long window to an hour. The window fails CLOSED: a file that
 * cannot be opened counts as over the limit, so no mail goes out (the answer the visitor already has is unchanged,
 * so nothing is revealed). A send that fails still uses the window: the page has already said a link is on its way,
 * and the mailto stays open.
 *
 * @param callable(string, string): bool $send the address and its signed link
 */
function od9_unsubscribe_send_link(PDO $pdo, string $email, callable $send, string $key, ?int $now = null, ?string $rateFile = null): string
{
    require_once __DIR__ . '/od9_form_guard.php';   // od9_form_over_limit(), od9_form_rate_file()
    $rateFile = $rateFile ?? od9_unsubscribe_window_file();
    $stmt = $pdo->prepare('SELECT id, status FROM email_signups WHERE email = ? LIMIT 1');
    $stmt->execute([trim($email)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status'] === 'unsubscribed') {
        return 'not_listed';
    }
    if (od9_form_over_limit('unsubscribe-link', od9_unsubscribe_normal($email), 1, OD9_UNSUBSCRIBE_LINK_WINDOW_SECONDS, $now, $rateFile, true)) {
        return 'window';
    }
    if (!$send(trim($email), od9_unsubscribe_url($email, $key))) {
        error_log('[unsubscribe] the link mail for one address was not sent (od9_send_mail returned false)');
        return 'failed';
    }
    return 'sent';
}

/** The link window's own file, in the folder of the hourly limit's (moved by FORM_GUARD_LOGDIR as that one is). */
function od9_unsubscribe_window_file(): string
{
    require_once __DIR__ . '/od9_form_guard.php';
    return dirname(od9_form_rate_file()) . '/unsubscribe-link-window.json';
}

/**
 * The link mail: transactional (the address asked for it), in the site's own layout.
 *
 * @return array{0: string, 1: string} subject, html
 */
function od9_unsubscribe_link_mail(string $url): array
{
    require_once __DIR__ . '/email_layout.php';
    $subject = 'Your OD9 unsubscribe link';
    $safeUrl = htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $inner = '<div style="font-family:\'Rajdhani\',Arial,sans-serif;font-size:12px;font-weight:700;letter-spacing:.26em;color:#00BFFF;text-transform:uppercase;">Unsubscribe</div>'
        . '<h1 style="font-family:\'Orbitron\',\'Arial Black\',Arial,sans-serif;font-weight:700;font-size:27px;line-height:1.18;letter-spacing:.01em;color:#FFFFFF;text-transform:uppercase;margin:13px 0 18px;">Your unsubscribe link</h1>'
        . '<p style="font-family:\'Rajdhani\',Arial,sans-serif;font-size:16px;font-weight:500;line-height:1.62;color:#C0C0C0;margin:0 0 26px;">Someone, most likely you, asked offda9.com for a link to take this address off OD9&rsquo;s mailing list. Tap the button, confirm on the page it opens, and this address gets no more mail from us.</p>'
        . od9_email_button('Unsubscribe', $url)
        . '<p style="font-family:\'Rajdhani\',Arial,sans-serif;font-size:13px;font-weight:500;line-height:1.6;color:#888888;margin:24px 0 0;">If the button doesn&rsquo;t work, paste this into your browser:<br><span style="color:#999999;word-break:break-all;">' . $safeUrl . '</span></p>'
        . '<p style="font-family:\'Rajdhani\',Arial,sans-serif;font-size:13px;font-weight:500;line-height:1.6;color:#888888;margin:14px 0 0;">Didn&rsquo;t ask for this? Ignore this email &mdash; nothing changes unless you tap the button and confirm.</p>';
    $html = od9_email_layout($inner, [
        'title'           => $subject,
        'preheader'       => 'One tap and a confirm, and OD9 stops mailing this address.',
        'unsubscribe_url' => $url,
    ]);
    return [$subject, $html];
}

/**
 * What the page does with one request. Reads no superglobal and prints nothing; unsubscribe.php hands in the request
 * and the real dependencies, tests hand in their own.
 *
 * $req:  method, query (the URL's fields), post (the body's fields).
 * $deps: key (string, '' for none), pdo (callable(): PDO, called only when a row is read or written),
 *        mirror (callable(string): void), admit (callable(): void, the form guard, throws FormGuardRefused),
 *        limit (callable(): void, the hourly limit, throws FormGuardRefused),
 *        send (callable(string, string): bool, the link mail), now (?int), rate_file (?string).
 *
 * Views: nokey, confirm, done, form, sent, error, oneclick (the one-click POST's empty answer), refused (a one-click
 * POST with no valid token).
 *
 * @return array{status: int, view: string, email: string, token: string, notice: ?string, after: ?Closure}
 */
function od9_unsubscribe_handle(array $req, array $deps): array
{
    $method = strtoupper((string) ($req['method'] ?? 'GET'));
    $query = is_array($req['query'] ?? null) ? $req['query'] : [];
    $post = is_array($req['post'] ?? null) ? $req['post'] : [];
    $field = static function (string $name) use ($method, $query, $post): string {
        $v = $method === 'POST' && array_key_exists($name, $post) ? $post[$name] : ($query[$name] ?? '');
        return is_string($v) ? trim($v) : '';
    };
    $email = $field('email');
    $token = $field('token');
    $oneClick = $method === 'POST' && ($post['List-Unsubscribe'] ?? null) === 'One-Click';
    $answer = static fn(int $status, string $view, string $email = '', string $token = '', ?string $notice = null, ?Closure $after = null): array
        => ['status' => $status, 'view' => $view, 'email' => $email, 'token' => $token, 'notice' => $notice, 'after' => $after];

    $key = (string) ($deps['key'] ?? '');
    if ($key === '') {
        return $answer($oneClick ? 503 : 200, 'nokey');
    }

    $isAddress = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    if ($isAddress && od9_unsubscribe_verify($email, $token, $key)) {
        if ($method !== 'POST') {
            return $answer(200, 'confirm', $email, $token);   // a GET never writes: mail scanners follow links
        }
        try {
            od9_unsubscribe_apply(($deps['pdo'])(), $email, $deps['mirror']);
        } catch (Throwable $e) {
            error_log('[unsubscribe] ' . $e->getMessage());
            return $answer(500, $oneClick ? 'oneclick' : 'error', $email);
        }
        return $oneClick ? $answer(200, 'oneclick') : $answer(200, 'done', $email);
    }

    if ($oneClick) {
        return $answer(400, 'refused');   // a one-click POST is only ever for a signed link; nothing is written
    }

    if ($method === 'POST' && ($post['action'] ?? null) === 'send_link') {
        try {
            ($deps['admit'])();
        } catch (FormGuardRefused $e) { // silent-failure:ignore — FormGuard::record() logged it; its text is the notice
            return $answer(200, 'form', $isAddress ? $email : '', '', $e->getMessage());
        }
        if (!$isAddress) {
            return $answer(200, 'form', '', '', "That email address doesn't look right. Please check it and send it again.");
        }
        try {
            ($deps['limit'])();
        } catch (FormGuardRefused $e) { // silent-failure:ignore — logged by od9_form_limit() through FormGuard::record()
            return $answer(200, 'form', $email, '', $e->getMessage());
        }
        // The answer is decided here, before the database is read: the same page whether or not the address is on the
        // list. The lookup and the mail run after it has been sent (unsubscribe.php).
        $pdoOf = $deps['pdo'];
        $send = $deps['send'];
        $now = $deps['now'] ?? null;
        $rateFile = $deps['rate_file'] ?? null;
        $after = static function () use ($pdoOf, $email, $send, $key, $now, $rateFile): string {
            return od9_unsubscribe_send_link($pdoOf(), $email, $send, $key, $now, $rateFile);
        };
        return $answer(200, 'sent', '', '', null, $after);
    }

    $notice = $token !== '' ? 'That unsubscribe link is not valid. Enter your address and we will email you a new one.' : null;
    return $answer(200, 'form', $isAddress ? $email : '', '', $notice);
}

/**
 * The card the page shows for one answer: everything inside the page's container, and nothing that depends on whether
 * the address is on the list (the 'sent' card names no address). The one-click views (oneclick, refused) have no card.
 *
 * @param array{status: int, view: string, email: string, token: string, notice: ?string} $res
 */
function od9_unsubscribe_card(array $res): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $mailto = '<a href="' . $e(OD9_UNSUBSCRIBE_MAILTO) . '">contact@offda9.com</a>';
    $notice = $res['notice'] !== null ? '<p class="form-notice form-notice-error" role="status">' . $e($res['notice']) . '</p>' : '';
    switch ($res['view']) {
        case 'confirm':
            return '<h1>UNSUBSCRIBE</h1>'
                . '<p class="subtitle">Stop OD9&rsquo;s mail to ' . $e($res['email']) . '?</p>'
                . '<div class="unsub-card">'
                . '<form class="unsub-confirm" action="unsubscribe.php" method="POST">'
                . '<input type="hidden" name="email" value="' . $e($res['email']) . '">'
                . '<input type="hidden" name="token" value="' . $e($res['token']) . '">'
                . '<button type="submit" class="btn">Unsubscribe</button>'
                . '</form>'
                . '<p class="form-note">Nothing changes until you press the button.</p>'
                . '</div>';
        case 'done':
            return '<h1>UNSUBSCRIBED</h1>'
                . '<div class="unsub-card">'
                . '<p>' . $e($res['email']) . ' will get no more mail from OD9. We&rsquo;re sorry to see you go.</p>'
                . '<p class="form-note"><a href="https://offda9.com">Back to offda9.com</a></p>'
                . '</div>';
        case 'sent':
            return '<h1>CHECK YOUR EMAIL</h1>'
                . '<div class="unsub-card">'
                . '<p>If that address is on our list, a link to unsubscribe it is on its way. Open the email and press the button; nothing changes until you do.</p>'
                . '<p class="form-note">Nothing after a few minutes? Check your spam folder, or email ' . $mailto . ' with the subject &ldquo;unsubscribe&rdquo;, using that address.</p>'
                . '</div>';
        case 'nokey':
            return '<h1>UNSUBSCRIBE</h1>'
                . '<div class="unsub-card">'
                . '<p>This page can&rsquo;t unsubscribe an address right now. To stop OD9&rsquo;s mail, email ' . $mailto . ' with the subject &ldquo;unsubscribe&rdquo;, using the address you want removed, and we&rsquo;ll take it off the list.</p>'
                . '</div>';
        case 'error':
            return '<h1>UNSUBSCRIBE</h1>'
                . '<div class="unsub-card">'
                . '<p>Sorry, something went wrong on our end. Please try the link again in a minute, or email ' . $mailto . ' with the subject &ldquo;unsubscribe&rdquo; and we&rsquo;ll handle it.</p>'
                . '</div>';
        case 'form':
            // The form itself is printed by unsubscribe.php, where the public-forms test reads a guarded form's
            // markup (its fields inside the form, just above the button); this is only what stands above it.
            return '<h1>UNSUBSCRIBE</h1>'
                . '<p class="subtitle">We&rsquo;ll email you a link that unsubscribes your address.</p>'
                . $notice;
        default:
            throw new InvalidArgumentException('od9_unsubscribe_card: no card for the view "' . $res['view'] . '"');
    }
}
