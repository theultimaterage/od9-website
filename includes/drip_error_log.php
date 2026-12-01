<?php
// output-filter: library (it prints nothing; it only tells PHP where this process's errors go)
/**
 * The drip's PHP errors go OUTSIDE the served docroot (TIER2 L216, 2026-12-01).
 *
 * Why: PHP on the box has error_log = error_log, a RELATIVE name, in the command-line ini and in
 * ea-php85's php.ini (both read on the box 2026-12-01), so an error is written into a file named
 * error_log in whatever folder the process stands in. public_html/api/drip/error_log was one: 13
 * lines of 2026-09-01, ad-hoc schema probes run from that folder. The server refuses it (403), but a
 * log inside the docroot is one rule away from being served, and the drip's own messages can name
 * members. So every script in api/drip/ pins its log first: /home/<account>/logs/od9-drip.error.log
 * on the server (the folder, mode 700, that already holds the drip jobs' output), the checkout's
 * logs/ here (git-ignored, never deployed, refused by the root .htaccess).
 *
 * log_errors and error_log are INI_ALL (ini_get_all reports access 7), so ini_set holds on the
 * command line and on the web. Where a PHP-FPM pool fixes error_log with php_admin_value, ini_set
 * cannot change it, and that log is the pool's own, outside the docroot too. If the folder is
 * missing, PHP falls back to its default logger (stderr on the command line), never to the docroot.
 *
 * Required by every script in api/drip/ right after its command-line guard and secret-filter block
 * (webhook.php: right after its ini_set lines), before anything else loads or logs.
 * Prover: tests/test_drip_error_log.php, among the deploy's site provers.
 */
declare(strict_types=1);

require_once __DIR__ . '/session_store.php';   // od9_account_home()

/** /home/<account>/logs/od9-drip.error.log on the server; the checkout's logs/ locally. $here stands in for this folder in tests. */
function od9_drip_error_log_path(?string $here = null): string
{
    $here = str_replace('\\', '/', $here ?? __DIR__);
    return (od9_account_home($here) ?? dirname($here)) . '/logs/od9-drip.error.log';
}

ini_set('log_errors', '1');
ini_set('error_log', od9_drip_error_log_path());
