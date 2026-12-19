<?php
/**
 * Database Configuration - OD9
 *
 * Environment-aware: detects local XAMPP vs prod cPanel by the filesystem
 * path alone, never the request (TIER2 L427). Local uses XAMPP's root/no-password default with the
 * od9_tickets db; prod uses the offda9_od9admin user with the prod db.
 *
 * Same file ships to both environments. The detection is the only switch.
 *
 * If a local DB query fails because tables are missing (XAMPP doesn't have
 * the full prod schema), the calling page's try/catch handles the
 * PDOException - getDatabaseConnection() itself throws on connection
 * failure but does NOT log to error_log on local context (so we don't get
 * recurring "Access denied" noise on every dev hit).
 */

// Local or production comes from where this file sits, never from the request (TIER2 L427, 2026-12-19).
// Until then a server name of localhost or 127.0.0.1 also meant local, and a server name can be the
// request's own Host header: local means DEBUG_MODE on and XAMPP's root database settings. Only a checkout
// under xampp is local (/home/offda9 never is): the test includes/env.php's od9_is_local() makes and the one
// L426 gave the band, written out here so this file needs nothing beside it.
// tests/test_environment_ignores_the_request.php pins it.
$_od9_is_local = stripos(__DIR__, 'xampp') !== false;

define('ENVIRONMENT', $_od9_is_local ? 'local' : 'production');
define('DEBUG_MODE', $_od9_is_local);

if ($_od9_is_local) {
    // XAMPP defaults - root with no password, local db name
    define('DB_HOST', 'localhost');
    define('DB_NAME', 'od9_tickets');
    define('DB_USER', 'root');
    define('DB_PASS', '');
    define('DB_PORT', 3306);
} else {
    // Production cPanel. The LIVE password is NOT here — it lives in the OUTER
    // config (/home/offda9/config/database.php, above the webroot, gitignored),
    // which me.php / the dashboard / patron_gate resolve FIRST. This repo-tracked
    // inner/fallback copy must NEVER hold a literal credential — it reads from the
    // environment. (Was a hardcoded stale password: the 2026-06-13 tier-drift bug,
    // and the reason scripts/scan_secrets.py now blocks this class at commit time.)
    define('DB_HOST', 'localhost');
    define('DB_NAME', 'offda9_od9_tickets');
    define('DB_USER', 'offda9_od9admin');
    define('DB_PASS', getenv('OD9_DB_PASS') ?: '');
    define('DB_PORT', 3306);
}

define('DB_CHARSET', 'utf8mb4');
define('DB_OPTIONS', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function getDatabaseConnection() {
    static $connection = null;
    if ($connection === null) {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s;port=%d', DB_HOST, DB_NAME, DB_CHARSET, DB_PORT);
        try {
            $connection = new PDO($dsn, DB_USER, DB_PASS, DB_OPTIONS);
        } catch (PDOException $e) {
            // On local: stay quiet (don't spam error_log every page hit).
            // On prod: re-throw so the page's try/catch can log + degrade.
            if (ENVIRONMENT === 'local') {
                throw $e;  // still throw so callers' try/catch fires, but no error_log spam
            }
            error_log('[database.php] connection failed: ' . $e->getMessage());
            throw $e;
        }
    }
    return $connection;
}
