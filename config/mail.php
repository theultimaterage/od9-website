<?php
/**
 * OD9 Mail Configuration — environment-aware.
 *
 *  - PROD: mail for a domain this server hosts (MAIL_LOCAL_DOMAINS below) goes to
 *    PHP mail(), whose sendmail delivers it into the mailbox here. Everything else:
 *    the F.R.E.S.H. platform (Brevo) first, then authenticated SMTP to
 *    smtp-relay.brevo.com:2525 as noreply@offda9.com (the creds below — this is
 *    Brevo too, verified on prod 2026-10-02; an older comment here called it the
 *    host mailserver), then PHP mail() as last resort. (The platform route is
 *    enabled in config/platform.config.php and handled in includes/mail.php.)
 *  - LOCAL (XAMPP): the 'file' sink — writes the rendered .eml to logs/mail-outbox/
 *    instead of sending. No external service, no quota, no network hang; inspect
 *    captured mail on disk (logs/mail-outbox/_latest.eml is always the newest).
 *    This REPLACED the Mailtrap sandbox (2026-06-26): its free-tier cap kept being
 *    exhausted by smoke runs, and an over-quota Mailtrap hung the deploy gate.
 *
 * Secrets (the SMTP password) live in the gitignored sibling config/mail.config.php
 * (see config/mail.config.example.php). On prod that file must be mode 600 +
 * owner offda9:offda9.
 */

// Local or production comes from where this file sits, never from the request (TIER2 L427, 2026-12-19):
// a server name can be the request's own Host header, and local here sends every mail to the file sink
// instead. The same path test as config/database.php and includes/env.php's od9_is_local();
// tests/test_environment_ignores_the_request.php pins it.
$_od9_mail_is_local = stripos(__DIR__, 'xampp') !== false;

// Sender identity (same on both environments).
define('MAIL_FROM_EMAIL', 'noreply@offda9.com');
define('MAIL_FROM_NAME',  'The OD9 Movement');
define('MAIL_REPLY_TO',   'contact@offda9.com');

// MAIL_LOCAL_DOMAINS (the domains whose mailboxes live on this server) is defined in
// includes/mail.php, NOT here. This file was excluded from the deploy until 2026-10-11
// (prod kept its own copy), so a define here never reached production; it ships now,
// and the list keeps its one definition there. tests/test_mail_route.php pins it.

// Load secrets (defines SMTP_* if present).
$_secretsPath = __DIR__ . '/mail.config.php';
if (file_exists($_secretsPath)) {
    require $_secretsPath;
} else {
    error_log('[mail] config/mail.config.php missing — see mail.config.example.php');
}

$_hasSmtp = defined('SMTP_USER') && SMTP_USER !== ''
         && defined('SMTP_PASS') && SMTP_PASS !== '' && SMTP_PASS !== 'REPLACE_WITH_NOREPLY_PASSWORD';

define('MAIL_ENVIRONMENT', $_od9_mail_is_local ? 'local' : 'production');
define('MAIL_DRIVER',
    $_od9_mail_is_local ? 'file'
                        : ($_hasSmtp ? 'smtp' : 'mail_function'));
