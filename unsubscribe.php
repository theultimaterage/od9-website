<?php
/**
 * OD9 unsubscribe page: only an address's own signed link unsubscribes it (TIER2 L149, 2026-12-07).
 *
 * URL: https://offda9.com/unsubscribe.php?email=<address>&token=<its token>, built ONLY by
 * od9_unsubscribe_url() in includes/unsubscribe_link.php, which also holds every decision this page makes
 * (od9_unsubscribe_handle) and says why. This file hands it the request and the real dependencies and prints the
 * answer:
 *   - a signed link, GET: a confirm button; nothing is written (mail scanners follow links);
 *   - a signed link, POST: the button, or a mail client's RFC 8058 one-click POST (`List-Unsubscribe=One-Click`,
 *     no cookie and no session: the token in the URL is the authority). It sets email_signups.status =
 *     'unsubscribed' and email_opt_in = 0, and mirrors the change to the platform audience;
 *   - no token or a wrong one (every link mailed before 2026-12-07, a typed address): nothing is written; a form
 *     behind the site's form guard and hourly limit mails the address its own signed link. The answer is the same
 *     page whether or not the address is on the list, and the lookup and the mail run after it has been sent;
 *   - no key on this server (config/unsubscribe.config.php): it says how to unsubscribe by mail and writes nothing.
 *
 * Provers: tests/test_unsubscribe_needs_a_signed_link.php, tests/test_public_forms_use_the_guard.php (a door).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/unsubscribe_link.php';
require_once __DIR__ . '/includes/od9_form_guard.php';

$od9_method = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? 'POST' : 'GET';
$od9_one_click = $od9_method === 'POST' && ($_POST['List-Unsubscribe'] ?? null) === 'One-Click';
if (!$od9_one_click) {
    od9_form_guard_session();   // the link form's proof; a mail client's one-click POST gets no session and needs none
}

$od9_unsub = od9_unsubscribe_handle(
    ['method' => $od9_method, 'query' => $_GET, 'post' => $_POST],
    [
        'key'    => od9_unsubscribe_key(),
        'pdo'    => static function (): PDO {
            // The central hardened connection (ERRMODE_EXCEPTION + EMULATE_PREPARES=false), as verify.php uses.
            $configPath = __DIR__ . '/config/database.php';
            if (!file_exists($configPath)) {
                $configPath = __DIR__ . '/../config/database.php';
            }
            require_once $configPath;
            return getDatabaseConnection();
        },
        'mirror' => static function (string $email): void {
            require_once __DIR__ . '/includes/sp_audience_sync.php';
            od9_sp_audience_sync($email, null, null, 'unsubscribed');
        },
        'admit'  => static function (): void {
            FormGuard::admit('unsubscribe', $_SESSION ?? [], $_POST, $_SERVER);
        },
        'limit'  => static function (): void {
            od9_form_limit('unsubscribe', $_SERVER);
        },
        'send'   => static function (string $to, string $url): bool {
            require_once __DIR__ . '/includes/mail.php';
            [$subject, $html] = od9_unsubscribe_link_mail($url);
            return od9_send_mail($to, $subject, $html);
        },
    ]
);

header('Cache-Control: no-store');
http_response_code($od9_unsub['status']);

// A mail client's one-click POST reads the status only (RFC 8058); it gets a line of text, never a page.
if ($od9_one_click) {
    header('Content-Type: text/plain; charset=utf-8');
    $od9_lines = [200 => '', 400 => "This unsubscribe link is not valid.\n", 503 => "Unsubscribing is offline; email contact@offda9.com with the subject unsubscribe.\n"];
    echo $od9_lines[$od9_unsub['status']] ?? "Something went wrong; email contact@offda9.com with the subject unsubscribe.\n";
    exit;
}

if ($od9_unsub['view'] === 'form') {
    FormGuard::open($_SESSION);   // after the POST was judged, before the form is printed
}

$page_title = 'Unsubscribe | OD9';
$page_description = '';
$page_slug = 'unsubscribe.php';
$page_robots = 'noindex';
ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/includes/head.php'; ?>
<style>
body{background:var(--carbon);background-image:linear-gradient(45deg,#111 25%,transparent 25%),linear-gradient(-45deg,#111 25%,transparent 25%),linear-gradient(45deg,transparent 75%,#111 75%),linear-gradient(-45deg,transparent 75%,#111 75%);background-size:4px 4px;color:var(--chrome);font-family:'Exo 2',sans-serif;min-height:100vh}
.container{max-width:640px;margin:0 auto;padding:2rem}
h1{font-family:'Orbitron',sans-serif;font-size:2.2rem;color:#fff;text-align:center;margin-bottom:0.5rem;text-shadow:var(--glow)}
.subtitle{text-align:center;color:var(--primary-blue);font-size:1.15rem;margin-bottom:2rem;overflow-wrap:anywhere}
.unsub-card{background:var(--carbon-dark);border:1px solid #333;border-radius:12px;padding:2rem;margin-bottom:3rem;text-align:center}
.unsub-card p{color:#ddd;font-size:1.05rem;line-height:1.6;overflow-wrap:anywhere}
.unsub-card a{color:var(--neon-blue)}
.unsub-form{max-width:480px;margin:0 auto;text-align:left}
.form-group{margin-bottom:1.5rem}
.form-group label{display:block;color:#fff;font-family:'Rajdhani',sans-serif;font-weight:600;margin-bottom:0.5rem;text-transform:uppercase;letter-spacing:1px;font-size:0.9rem}
.form-group input{width:100%;padding:0.75rem 1rem;background:var(--carbon);border:1px solid #444;border-radius:4px;color:#fff;font-family:'Exo 2',sans-serif;font-size:1rem}
.form-group input:focus{outline:none;border-color:var(--primary-blue);box-shadow:0 0 10px rgba(0,191,255,0.2)}
.btn{display:inline-block;background:linear-gradient(135deg,var(--primary-blue),var(--electric-blue));color:var(--carbon);padding:0.8rem 2rem;border-radius:4px;text-decoration:none;font-family:'Rajdhani',sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:2px;border:none;cursor:pointer;font-size:1rem}
.btn:hover{box-shadow:var(--glow)}
.form-note{text-align:center;color:#888;font-size:0.9rem;margin-top:1rem}
.form-notice{max-width:480px;margin:0 auto 1.5rem;padding:0.9rem 1rem;border-radius:6px;border:1px solid #c0392b;background:rgba(192,57,43,0.15);color:#fff;font-size:0.98rem}
</style>
</head>
<body>
<?php $current_page = 'unsubscribe'; include __DIR__ . '/includes/nav.php'; ?>
<div class="container">
<?php echo od9_unsubscribe_card($od9_unsub); ?>
<?php if ($od9_unsub['view'] === 'form'): ?>
<div class="unsub-card">
<form class="unsub-form" action="unsubscribe.php" method="POST">
<input type="hidden" name="action" value="send_link">
<div class="form-group">
<label for="unsub-email">Email</label>
<input type="email" id="unsub-email" name="email" required placeholder="your@email.com" value="<?php echo htmlspecialchars($od9_unsub['email'], ENT_QUOTES | ENT_HTML5, 'UTF-8'); ?>">
</div>
<?php echo od9_form_guard_fields(); ?>
<button type="submit" class="btn">Email me the link</button>
</form>
<p class="form-note">The link goes to that inbox, so only the address itself can unsubscribe. Or email <a href="mailto:contact@offda9.com?subject=unsubscribe">contact@offda9.com</a> with the subject &ldquo;unsubscribe&rdquo;.</p>
</div>
<?php endif; ?>
</div>
<?php
// This page's address can hold the visitor's email and its token: no script from another origin runs on it (the
// footer's analytics block honours this; the guard's Cloudflare script runs only on the form, whose link has no token).
$od9_no_third_party_scripts = true;
include __DIR__ . '/includes/footer.php';
?>
<?php if ($od9_unsub['view'] === 'form') { echo od9_form_guard_script(); } ?>
</body>
</html>
<?php
$od9_page = (string) ob_get_clean();

if ($od9_unsub['after'] === null) {
    echo $od9_page;
    exit;
}

// The link form: the answer goes out first, then the lookup and the mail, so how long they take tells nobody whether
// the address is on the list. fastcgi_finish_request() (PHP-FPM) and litespeed_finish_request() (LSAPI) end the
// response. Under a SAPI with neither (mod_php, as on local XAMPP), the page says its own length, asks for the
// connection to close and turns compression off (a compressor would drop the length and hold the response), then
// flushes: a browser has the whole answer before the lookup starts. Which of the three production runs is read back
// after the deploy, with the time of a listed and an unlisted ask.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
ignore_user_abort(true);
if (!function_exists('fastcgi_finish_request') && !function_exists('litespeed_finish_request')) {
    ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) {
        apache_setenv('no-gzip', '1');
    }
    header('Content-Length: ' . strlen($od9_page));
    header('Connection: close');
}
echo $od9_page;
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} else {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}
try {
    ($od9_unsub['after'])();
} catch (Throwable $e) {
    error_log('[unsubscribe] the link mail step failed: ' . $e->getMessage());
}
