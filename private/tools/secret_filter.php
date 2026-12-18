<?php
/**
 * The fleet's one secret filter, for PHP command-line scripts: no script prints a secret.
 *
 * Founder, 2026-11-29: "ensure that from now on, EVERY script henceforth is made with a filter that ABSOLUTELY
 * DOES NOT PRINT SECRETS/KEYS/PASSWORDS/ETC."
 *
 * The PHP twin of secret_filter.py (this folder). secret_filter_redact() masks what Python's redact() masks, byte
 * for byte: `python secret_filter.py --selftest` feeds both the same generated lines and fails on any difference
 * (TIER2 L185 step 4). Change one, change the other in the same commit; the copies in each repo's tools/ are
 * byte-identical, and `python secret_filter.py --parity` names any copy that is not.
 *
 * A command-line script installs it at its entry, after `<?php` and any declare() or namespace line, before
 * anything prints (the secret guard's rule 11 hands out these lines):
 *
 *     (function () { // no script prints a secret (founder, 2026-11-29)
 *         for ($d = __DIR__, $p = null; $d !== $p; $p = $d, $d = dirname($d)) {
 *             if (is_file($f = $d . '/tools/secret_filter.php')) { require_once $f; return secret_filter_install(); }
 *         }
 *         $h = getenv('HOME') ?: getenv('USERPROFILE');
 *         if ($h && is_file($f = $h . '/.claude/skills/tools/secret_filter.php')) { require_once $f; return secret_filter_install(); }
 *         fwrite(STDERR, "secret_filter.php not found: this script's output is not filtered\n");
 *     })();
 *
 * What secret_filter_install() masks, one whole line at a time (each path run on PHP 8.4.11 on 2026-11-29: an
 * output buffer catches echo but not fwrite(STDOUT); a stream filter catches fwrite; PHP's own error lines on the
 * terminal pass neither):
 *   - echo, print, printf, print_r, var_dump, php://output, and what passthru() and system() relay: an output
 *     buffer the script cannot end, because a script that ends it (the common `while (ob_get_level())
 *     ob_end_flush();`) would print the rest unmasked. ob_end_flush() on it returns false, so that loop never
 *     finishes: end only the buffers you started (`while (ob_get_level() > $level)`);
 *   - fwrite(STDOUT, ...) and fwrite(STDERR, ...): a stream filter on both;
 *   - PHP's own warning and fatal-error lines where they would reach the terminal around those two
 *     (display_errors=stderr, or log_errors with no error_log file PHP can open, this machine's default): those
 *     copies are switched off and the filter prints them masked, in PHP's own format, on STDERR. A copy that
 *     goes to a log file, or through echo's path (display_errors=1), is left as it was.
 * What it leaves, and why: a stream the script opens itself on php://stdout, php://stderr or php://fd (that is
 * how a script writes data, such as a dump, to stdout unmasked, like Python's .buffer); error_log() with no
 * error_log file (PHP writes it below its streams: write to STDERR instead); a child process handed the terminal
 * itself (proc_open with STDOUT, pcntl_exec); a warning that a script's own error handler hands back to PHP (only
 * the last one is printed, masked, at exit); and web pages, since install() does nothing outside the command
 * line. Text that is not valid UTF-8 is judged byte by byte with the ASCII forms of the same rules. For anything
 * it leaves, run the whole command through `python secret_filter.py --run -- CMD`, which catches every byte.
 *
 * CLI:  php secret_filter.php [--cat FILE... | --scan FILE... | --selftest]   (no argument: stdin to stdout)
 *
 * integration-sources: none - the URLs in --selftest are planted text the filter must mask; nothing here calls a
 * service.
 */

if (!class_exists('SecretFilter', false)) {

final class SecretFilter
{
    const MASK = '<redacted:%s>';
    /** Python's \s for text, which is str.isspace(): listed by running Python 3.12 here on 2026-11-29. */
    const WS = '\t\n\x0b\x0c\r\x1c-\x1f \x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}';
    const WS_BYTES = '\t\n\x0b\x0c\r\x1c-\x1f ';

    // ---- 3. names that make the value after them a secret (secret_filter.py's lists, word for word) --------
    const STRONG = ['secret', 'secrets', 'token', 'password', 'passwd', 'passphrase', 'pwd', 'pass', 'apikey',
        'session', 'auth', 'authorization', 'cookie', 'credential', 'credentials', 'cred', 'creds', 'private',
        'privatekey', 'signature', 'sig', 'salt', 'dsn', 'bearer', 'otp', 'totp', 'accesstoken', 'refreshtoken',
        'secretkey', 'accesskey', 'clientsecret', 'webhooksecret', 'sessionkey', 'sessiontoken'];
    const BENIGN_WITH_KEY = ['primary', 'foreign', 'sort', 'cache', 'dict', 'map', 'row', 'partition', 'lookup',
        'group', 'join', 'unique', 'hash', 'public', 'pub', 'idempotency', 'dedupe', 'dedup', 'react', 'item',
        'object', 'index', 'composite', 'natural', 'surrogate', 'candidate', 'shard', 'routing', 'cluster', 'short',
        'error', 'errors', 'exception', 'event', 'events', 'binding', 'bindings', 'frame', 'word', 'words', 'name',
        'names', 'type', 'types', 'count', 'list', 'host', 'hosts', 'checking', 'strict', 'fingerprint'];
    const LABEL_WORDS = ['scan', 'scanner', 'scans', 'gate', 'gates', 'guard', 'guards', 'filter', 'check', 'checks',
        'checker', 'skill', 'selftest', 'selftests', 'test', 'tests', 'lint', 'audit', 'count', 'counts', 'type',
        'kind', 'file', 'files', 'path', 'paths', 'dir', 'folder', 'id', 'ids', 'length', 'len', 'size', 'rotation',
        'store', 'vault', 'manager', 'policy', 'rule', 'rules', 'output', 'format', 'mode', 'status', 'state',
        'start', 'end', 'expires', 'expiry', 'ttl', 'timeout', 'max', 'min', 'limit', 'prefix', 'hint', 'label',
        'field', 'fields', 'env', 'var', 'vars', 'url', 'uri', 'location', 'provider', 'source', 'method', 'scope',
        'scopes', 'version', 'reset', 'items', 'leak', 'leaks', 'hygiene', 'handling', 'lookup'];
    const OK_WORDS = ['true', 'false', 'yes', 'no', 'on', 'off', 'none', 'null', 'nil', 'undefined', 'unset', 'set',
        'missing', 'empty', 'required', 'optional', 'redacted', 'hidden', 'masked', 'present', 'absent', 'ok',
        'valid', 'invalid', 'expired', 'locked', 'unlocked', 'default', 'enabled', 'disabled', 'n/a', 'na', 'pass',
        'passed', 'fail', 'failed', 'error', 'errors', 'skipped', 'warn', 'warning', 'clean', 'found', 'healthy',
        'broken', 'refused', 'allowed', 'blocked'];
    const SUFFIXES = ['apikey', 'secret', 'token', 'password', 'passwd', 'privatekey', 'accesskey'];
    // the commit gate's COUNT_WORDS, word for word (secret_filter.py's _COUNT_WORDS says why)
    const COUNT_WORDS = ['tokens', 'count', 'counts', 'limit', 'budget', 'length', 'len', 'size', 'max', 'min', 'ttl',
        'timeout', 'retries', 'seconds', 'secs', 'minutes', 'hours', 'days', 'rounds', 'bits'];
    const FILE_EXT = 'py|pyw|php|js|mjs|ts|tsx|jsx|json|jsonl|md|txt|log|sh|bash|ps1|yml|yaml|sql|html?|css|xml|ini'
        . '|cfg|toml|rb|go|rs|java|kt|c|h|cpp|hpp|cs|bat|cmd|csv|lock|snapshot';
    // TIER2 L452 (and L241): secret_filter.py's _PATH_EXTS, word for word (its _path_masked says why)
    const PATH_EXT = 'pdf|jpe?g|png|gif|webp|svg|ico|bmp|tiff?|heic|avif|mp[34]|m4[av]|mov|webm|mkv|avi|wav|ogg|flac|aac'
        . '|zip|tar|gz|tgz|bz2|xz|7z|rar|docx?|xlsx?|pptx?|odt|ods|csv|tsv|xml|html?|css|js|mjs|ts|tsx|jsx|json'
        . '|jsonl|txt|md|log|py|php|sh|ps1|sql|ya?ml|ini|cfg|conf|toml|bak|tmp|lock|pem|crt|key|ttf|otf|woff2?'
        . '|eot|srt|vtt|psd|exe|msi|dll|bin|dat|sqlite';

    // The patterns, each the Python one with its classes spelled out: {S} is Python's \s, {W} the word characters
    // of Python's \b, {D} and {DC} its \d (as an atom and inside a class), {ELL} the ellipsis. set() fills them
    // in for UTF-8 text, or with their ASCII forms for bytes that are not UTF-8.
    const HUMPS = '(?:[A-Z][a-z]{2,}[0-9]*|[A-Z0-9]+(?=[A-Z][a-z]{2,}|$))+';
    const SHELL_WORD = '(?:\x5c.|"(?:\x5c.|[^"\x5c\n])*"|\'[^\'\n]*\'|[^{S}"\'\x5c])';
    const NETRC_WORD = '(?:"(?:\x5c.|[^"\x5c\n])*"|[^{S}"][^{S}]*)';
    const VERDICT_PIECE = '(?:[a-z]+|[A-Z][a-z]+|[A-Z]{1,5}s?|[0-9]+(?:[.,:][0-9]+)*%?)';
    const PATTERNS = [
        'word_split' => ['[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])', ''],
        'placeholder' => ['^(?:<[^<>]*>|\$\{?[A-Za-z_][A-Za-z0-9_]*\}?|%\(?[A-Za-z_]*\)?[sd]|\{[A-Za-z_]*\}|\*+'
            . '|[xX]{3,}|\.{2,}|{ELL}|-+|_+|\?+)$', ''],
        'number' => ['^[+-]?{D}{1,12}(?:[.,]{D}+)?%?$', ''],
        'pathlike' => ['^(?:~[/\x5c]|\.{1,2}[/\x5c]|[A-Za-z]:[/\x5c]|/(?=[A-Za-z0-9_.\-]+/))', ''],
        'ident' => ['^[a-z][a-z0-9]*(?:[_.\-][a-z0-9]+)*$', ''],
        'hexlike' => ['^[0-9a-fA-F]+(?:-[0-9a-fA-F]+)*$', ''],
        // TIER2 L245: a complete arithmetic expansion is not a value, and the verdict word (a line-leading upper-case
        // PASS: then five or more plain words); TIER2 L274: a structure opener. The reasons and the residue are
        // written beside _ARITH, _verdict_prose and _is_structure_opener in secret_filter.py.
        'arith' => ['\A\$\(\([A-Za-z0-9_$+\-*/%<>=!&|^~?:, \t]*\)\)\z', ''],
        'arith_word' => ['\A\$\(\([A-Za-z0-9_$+\-*/%<>=!&|^~?:, \t]*\)\)(?![^{S};|&])', ''],
        // TIER2 L306: the verdict's lead may hold ONE lower-case label word (selftest PASS: ...) that names no secret
        // (verdictLead() asks nameKind); the reasons and the residue are beside _VERDICT_LEAD in secret_filter.py
        'verdict_lead' => ['\A[ \t]*(?:(?P<label>[a-z][a-z0-9]*(?:[_\-][a-z0-9]+)*)[ \t]+)?\z', ''],
        'verdict_word' => ['\A[("\']*' . self::VERDICT_PIECE . '(?:[-\'/]' . self::VERDICT_PIECE . ')*(?:\(s\))?[.,;:!?)"\']*\z', ''],
        'verdict_punct' => ['\A(?:-{1,2}|&|/)\z', ''],
        'verdict_masked' => ['\A[("\']*<redacted:[a-z-]+>[.,;:!?)"\']*\z', ''],
        'run' => ['[A-Za-z0-9+/=_\-]{20,}', ''],
        'path_ext' => ['^\.(?:' . self::PATH_EXT . ')(?![A-Za-z0-9_\-(])', ''],
        'long_piece' => ['[A-Za-z0-9]{20,}', ''],
        'ident_piece' => ['\A(?:[a-z0-9]+|[A-Z0-9]+|' . self::HUMPS . '|[a-z]+' . self::HUMPS . ')\z', ''],
        'dash_split' => ['[-_]', ''],
        'safe_urls' => ['https://claude\.ai/(?:code/)?artifact/[A-Za-z0-9\-]+', ''],
        'url_password' => ['((?<![{W}])[a-z][a-z0-9+.\-]*://[^/{S}:@]+:)([^@{S}/]+)(?=@)', ''],
        'webhook' => ['(discord(?:app)?\.com/api(?:/v{D}+)?/webhooks/{D}+/)([A-Za-z0-9_\-]{8,})', 'i'],
        // TIER2 L293: curl's user flags in every spelling the commit gate refuses (-u and -U spaced or glued, the letter
        // ending a group of short flags, --user and --proxy-user with a space or =); a glued one only on a line that
        // names curl (lineRules asks curl_line). curl's manual, the reasons and the residue are beside _CURL_USER there.
        // Slack's incoming-webhook URL (TIER2 L455): everything after the path's first segment is masked. See Python.
        'slack_hook' => ['(hooks\.slack(?:-gov)?\.com/(?:services|workflows|triggers)/)([A-Za-z0-9_\-/]{8,})', 'i'],
        // The user's name never starts with this filter's own mask (TIER2 L455; see Python).
        'curl_user' => ['((?<![A-Za-z0-9\-])(?:-[A-Za-z]{0,6}[uU][{S}]+|--(?:proxy-)?user(?:[{S}]+|=))[\'"]?(?!<redacted:)[^:{S}\'"]+:)'
            . '([^{S}\'"]+)', ''],
        'curl_glued' => ['((?<![A-Za-z0-9\-])-[A-Za-z]{0,6}[uU][\'"]?(?!<redacted:)[^:{S}\'"]+:)([^{S}\'"]+)', ''],
        'curl_line' => ['(?<![{W}])curl(?![{W}])(?!-password>)', 'i'],   // the mask tag is not the word (see Python)
        'bearer' => ['((?<![{W}])(?:[Bb]earer|BEARER)[{S}]+)([A-Za-z0-9._~+/=\-]{12,})', ''],
        'basic' => ['((?<![{W}])(?:[Bb]asic|BASIC)[{S}]+)([A-Za-z0-9+/]{12,}={0,2})', ''],
        'define' => ['(define\([{S}]*([\'"])(?P<name>[A-Za-z_][A-Za-z0-9_]*)\2[{S}]*,[{S}]*)'
            . '(?P<val>\'(?:\x5c.|[^\'\x5c\n])*\'|"(?:\x5c.|[^"\x5c\n])*"|[\'"][^\n]*)', ''],
        'setenv' => ['((?<![{W}])SetEnv[{S}]+(?P<name>[A-Za-z_][A-Za-z0-9_]*)[{S}]+)'
            . '(?P<val>"(?:\x5c.|[^"\x5c\n])*"|[^\n]+)', ''],
        // TIER2 L291: Go's typed declaration (var NAME TYPE = value) and a quoted name assigned through a subscript
        // (conf['NAME'] = value, the open/conditional part of assign); the reasons and the residue are beside _GO_DECL
        // and _ASSIGN_HEAD in secret_filter.py
        'go_decl' => ['((?<![{W}])(?:var|const)[{S}]+(?P<name>[A-Za-z_][A-Za-z0-9_]*)[{S}]+[A-Za-z_*\[][A-Za-z0-9_.*\[\]]*'
            . '[{S}]*=(?![=>~])[{S}]*)(?P<val>"(?:\x5c.|[^"\x5c\n])*"|[^\n]+)', ''],
        'assign' => ['(?<![A-Za-z0-9_.\-])(?P<open>(?<=\[))?(?P<q>["\']?)(?P<name>[A-Za-z_][A-Za-z0-9_.\-]{0,80})(?P=q)'
            . '(?(<open>)(?<=["\'])\](?=[{S}]*=(?![=>~]))|)'
            . '(?P<sep>[{S}]*(?:=>|:=|(?<![=!<>])=(?![=>~])|:(?![:/\x5c]))[{S}]*)', ''],
        'query_value' => ['\G[^&#{S}]*', ''],
        'file_name' => ['\.(?:' . self::FILE_EXT . ')$', 'i'],
        'flag' => ['((?<![A-Za-z0-9])--(?P<name>[A-Za-z][A-Za-z0-9_\-]*)(?:[{S}]+|=))'
            . '(?P<val>(?:\x5c.|"(?:\x5c.|[^"\x5c\n])*"|\'[^\'\n]*\'|[^{S}"\'\x5c;&|<>\-])' . self::SHELL_WORD . '*)', ''],
        // TIER2 L191: .netrc's "password <value>" and mysql -p<value>, the Python rules spelled with {S} (the
        // reasons, limits and the two pages they follow are written beside _NETRC and _MYSQL_PASSWORD there)
        'netrc' => ['((?<![^{S}])(?:(?:machine|login|account)[{S}]+' . self::NETRC_WORD . '|default)[{S}]+password[{S}]+)('
            . self::NETRC_WORD . ')', ''],
        'netrc_alone' => ['^([{S}]*password[{S}]+)(?![a-z]+[{S}]*$)(' . self::NETRC_WORD . ')(?=[{S}]*$)', ''],
        'mysql_password' => ['((?<![A-Za-z0-9_.\-])(?i:mysql|mysqldump|mysqladmin|mysqlimport|mysqlcheck|mysqlshow|mysqlslap|mariadb'
            . '|mariadb-dump)(?i:\.exe)?(?![A-Za-z0-9_\-])[^|;&\n]*?(?<![^{S}])-p)'
            . '(?![\'"]?\$\{?[A-Za-z_][A-Za-z0-9_]*\}?[\'"]?(?![^{S}]))'
            . '("(?:\x5c.|[^"\x5c\n])*"|\'[^\'\n]*\'|[^{S}"\'|;&][^{S}|;&]*)', ''],
        // TIER2 L290's reverse parity (2026-12-09): a -p of eight or more off the client's command on a line that names a
        // client, and two or more digits after a strong secret-named flag; the reasons and residues are beside
        // _MYSQL_ANYWHERE and _COUNT_WORDS in secret_filter.py
        'mysql_line' => ['(?<![{W}])(?:mysql|mysqldump|mysqladmin|mysqlimport|mysqlcheck|mysqlshow|mysqlslap|mariadb'
            . '|mariadb-dump)(?![{W}])(?!-password>)', 'i'],
        'mysql_anywhere' => ['((?:^|(?<=[{S}]))-p[\'"]?)([^{S}\'"]{8,})', ''],
        // TIER2 L375 (2026-12-15): the positional PDO and mysqli password; why, beside _POSITIONAL_DB in secret_filter.py
        'positional_db' => ['(?P<head>(?:(?i:(?<![{W}])new)[ \t]+\x5c?(?i:PDO|mysqli)|(?<![{W}$>:])(?i:mysqli_connect))[ \t]*\('
            . '(?:\'(?:[^\'\x5c\n]|\x5c.)*\'|"(?:[^"\x5c\n]|\x5c.)*"|\([^()\n]*\)|[^,()\'"\n])*,'
            . '(?:\'(?:[^\'\x5c\n]|\x5c.)*\'|"(?:[^"\x5c\n]|\x5c.)*"|\([^()\n]*\)|[^,()\'"\n])*,'
            . '[ \t]*(?P<q>[\'"]))(?P<val>(?:(?!(?P=q))[^\x5c\n]|\x5c.)+)(?=(?P=q)[ \t]*[,)])', ''],
        'flag_digits' => ['\A{D}{2,}\z', ''],
        'scheme' => ['\A(?:bearer|basic|token|digest|bot)[{S}]+', 'i'],
        'ws_run' => ['[{S}]+', ''],
        'strip' => ['\A[{S}]+|[{S}]+\z', ''],
        // PGP's armour reads "PGP PRIVATE KEY BLOCK" (TIER2 L455): the same block rule, one optional word.
        'pem_begin' => ['-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----', ''],
        'pem_end' => ['-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----', ''],
        // str.splitlines()'s line ends, as bytes (used only in byte form): \n \v \f \x1c-\x1e, NEL, U+2028, U+2029,
        // and a \r that is not the first half of \r\n
        'lines' => ['(?<=[\n\x0b\x0c\x1c\x1d\x1e])|(?<=\xc2\x85)|(?<=\xe2\x80[\xa8\xa9])|(?<=\r)(?!\n)', ''],
    ];
    // ---- 1. vendor shapes (Python's \b before a word character is "no word character before") ---------------
    const PREFIXES = [
        ['(?<![{W}])sk-ant-[A-Za-z0-9_\-]{10,}', 'anthropic'],
        ['(?<![{W}])sk-(?:proj-|svcacct-|admin-)?[A-Za-z0-9_\-]{20,}', 'openai'],
        ['(?<![{W}])(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}', 'github'],
        ['(?<![{W}])github_pat_[A-Za-z0-9_]{20,}', 'github-pat'],
        ['(?<![{W}])glpat-[A-Za-z0-9_\-]{20,}', 'gitlab'],
        ['(?<![{W}])xox[abposr]-[A-Za-z0-9\-]{8,}', 'slack'],
        ['(?<![{W}])(?:AKIA|ASIA)[A-Z0-9]{16}(?![{W}])', 'aws'],
        ['(?<![{W}])AIza[0-9A-Za-z_\-]{30,}', 'google'],
        ['(?<![{W}])ya29\.[0-9A-Za-z_\-]{20,}', 'google'],
        ['(?<![{W}])(?:EAAA|sq0atp-|sq0csp-|sq0csb-|sq0idp-)[A-Za-z0-9_\-]{20,}', 'square'],
        ['(?<![{W}])EAA[A-Za-z0-9]{20,}', 'meta'],
        ['(?<![{W}])x(?:key|smtp)sib-[A-Za-z0-9\-]{20,}', 'brevo'],
        ['(?<![{W}])SG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}', 'sendgrid'],
        ['(?<![{W}])(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{16,}', 'stripe'],
        ['(?<![{W}])nvapi-[A-Za-z0-9_\-]{20,}', 'nvidia'],
        ['(?<![{W}])r8_[A-Za-z0-9]{20,}', 'replicate'],
        ['(?<![{W}])hf_[A-Za-z0-9]{20,}', 'huggingface'],
        ['(?<![{W}])npm_[A-Za-z0-9]{30,}', 'npm'],
        // a 23-character first part only when it is the base64 of a 17-digit id (TIER2 L293; why, beside _PREFIXES there)
        ['(?<![{W}])(?:[MNO][A-Za-z{DC}_\-]{23,27}|(?:[MNO][DTjz][AEIMQUYcgk][wxyz0-5]){5}[MNO][DTjz][A-Za-n])'
            . '\.[A-Za-z{DC}_\-]{6}\.[A-Za-z{DC}_\-]{27,}', 'discord-bot'],
        ['(?<![{W}])eyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}', 'jwt'],
    ];

    // ---- 6. labelled personal numbers (TIER2 L240) --------------------------------------------------------------
    // Bank Account, Account No., Routing, Card, CVV, SSN, EIN, Date of Birth, Driver's License and PIN numbers behind
    // their label: sensitive_shapes.json's ten shapes, embedded byte for byte as the JSON holds them (this copy runs
    // on servers with no JSON beside it; the selftest holds the two equal whenever the JSON is here). set() spells
    // their \s as {S}, as every pattern above, and compiles them case-insensitive. Group 1 is the label, kept.
    const PERSONAL = [
        ['bank account number', '((?<![A-Za-z])(?:bank|checking|savings)[\s_-]*(?:account|acct)(?![A-Za-z])[^:=\n0-9]{0,20}[:=#]\s*["\']?)[0-9][0-9 -]{3,18}[0-9]'],
        ['account number', '((?<![A-Za-z])(?:account|acct)[\s_.-]*(?:number|num|no\.?|#)(?![A-Za-z])[^:=\n0-9]{0,10}[:=#]?\s*["\']?)[0-9][0-9 -]{3,18}[0-9]'],
        ['routing number', '((?<![A-Za-z])(?:routing|aba|rtn)(?![A-Za-z])[^:=\n0-9]{0,20}[:=#]\s*["\']?)[0-9]{9}(?![0-9])'],
        ['card number', '((?<![A-Za-z])(?:card|credit|debit|visa|mastercard|amex|discover)(?![A-Za-z])[^:=\n0-9]{0,25}[:=#]\s*["\']?)(?:[0-9][ -]?){12,18}[0-9](?![0-9])'],
        ['card security code', '((?<![A-Za-z])(?:cvv2?|cvc2?|security[\s_-]*code)(?![A-Za-z])\s*[:=#]?\s*["\']?)[0-9]{3,4}(?![0-9])'],
        ['social security number', '((?<![A-Za-z])(?:ssn|social[\s_-]*security)(?![A-Za-z])[^:=\n0-9]{0,15}[:=#]?\s*["\']?)[0-9]{3}[- ]?[0-9]{2}[- ]?[0-9]{4}(?![0-9])'],
        ['tax ID number', '((?<![A-Za-z])(?:ein|fein|tin|tax[\s_-]*id(?:entification)?)(?![A-Za-z])[^:=\n0-9]{0,15}[:=#]\s*["\']?)[0-9]{2}-?[0-9]{7}(?![0-9])'],
        ['date of birth', '((?<![A-Za-z])(?:dob|date[\s_-]*of[\s_-]*birth|birth[\s_-]*date|birthday)(?![A-Za-z])[^:=\n0-9]{0,5}[:=]\s*["\']?)(?:[0-9]{1,2}[/.-][0-9]{1,2}[/.-][0-9]{2,4}|[0-9]{4}-[0-9]{2}-[0-9]{2})'],
        ['ID document number', '((?<![A-Za-z])(?:driver\'?s?[\s_-]*licen[sc]e|licen[sc]e[\s_-]*(?:number|num|no\.?|#)|dl[\s_-]*(?:number|no\.?|#)|passport)(?![A-Za-z])[^:=\n0-9]{0,20}[:=#]\s*["\']?)(?=[A-Za-z0-9-]*[0-9])[A-Za-z0-9-]{6,20}'],
        ['PIN', '((?<![A-Za-z])pin(?![A-Za-z])[\s_-]*(?:number|code|#)?(?![A-Za-z])\s*[:=#]\s*["\']?)[0-9]{4,8}(?![0-9])'],
    ];
    // the processors' published sandbox card numbers (sensitive_data.py's TEST_CARDS): quoting one holds no one's card
    const TEST_CARDS = [
        '4111111111111111', '4242424242424242', '4012888888881881', '4000000000000002', '4000056655665556',
        '5105105105105100', '5555555555554444', '5200828282828210', '2223003122003222', '378282246310005',
        '371449635398431', '340000000000009', '6011111111111117', '6011000990139424', '6011000000000004',
        '30000000000004', '3569990010095841', '3530111333300000', '6222988812340000',
    ];

    private static array $sets = [];
    private static array $words = [];
    private static bool $utf = true;
    private static float $envAt = -10.0;
    private static array $envValues = [];
    private static bool $installed = false;
    private static bool $takeDisplay = false;
    private static bool $takeLog = false;
    private static $prevHandler = null;
    private static string $lastSeen = '';

    /** The compiled patterns for UTF-8 text ($utf) or for bytes. */
    private static function set(bool $utf): array
    {
        $i = $utf ? 1 : 0;
        if (!isset(self::$sets[$i])) {
            $rep = $utf
                ? ['{S}' => self::WS, '{W}' => '\p{L}\p{N}_', '{D}' => '\p{Nd}', '{DC}' => '\p{Nd}', '{ELL}' => '\x{2026}']
                : ['{S}' => self::WS_BYTES, '{W}' => 'A-Za-z0-9_\x80-\xff', '{D}' => '[0-9]', '{DC}' => '0-9',
                   '{ELL}' => '\xe2\x80\xa6'];
            $mod = $utf ? 'u' : '';
            $set = [];
            foreach (self::PATTERNS as $k => [$body, $flags]) {
                $set[$k] = "\x01" . strtr($body, $rep) . "\x01" . $mod . $flags;
            }
            foreach (self::PREFIXES as $n => [$body, $_tag]) {
                $set['prefix' . $n] = "\x01" . strtr($body, $rep) . "\x01" . $mod;
            }
            foreach (self::PERSONAL as $n => [$_kind, $src]) {
                // the JSON's \s, at the head of a class ([\s_-]) or alone, spelled as Python's \s
                $body = str_replace('\s', '[{S}]', str_replace('[\s', '[{S}', $src));
                $set['personal' . $n] = "\x01" . strtr($body, $rep) . "\x01" . $mod . 'i';
            }
            self::$sets[$i] = $set;
        }
        return self::$sets[$i];
    }

    private static function words(): array
    {
        if (!self::$words) {
            self::$words = [
                'strong' => array_flip(self::STRONG),
                'benign' => array_flip(self::BENIGN_WITH_KEY),
                'label' => array_flip(array_merge(self::LABEL_WORDS, self::BENIGN_WITH_KEY)),
                'ok' => array_flip(self::OK_WORDS),
            ];
        }
        return self::$words;
    }

    /** preg_match against the current text's pattern; a regex failure throws, so a line is never passed unjudged. */
    private static function is(string $key, string $s, &$m = null, int $flags = 0, int $offset = 0, ?bool $utf = null): bool
    {
        $r = preg_match(self::set($utf ?? self::$utf)[$key], $s, $m, $flags, $offset);
        if ($r === false) {
            throw new RuntimeException('secret_filter: regex ' . $key . ' failed (' . preg_last_error() . ')');
        }
        return $r === 1;
    }

    private static function sub(string $key, callable $fn, string $s, int $flags = 0): string
    {
        $r = preg_replace_callback(self::set(self::$utf)[$key], $fn, $s, -1, $count, $flags);
        if ($r === null) {
            throw new RuntimeException('secret_filter: regex ' . $key . ' failed (' . preg_last_error() . ')');
        }
        return $r;
    }

    private static function split(string $key, string $s, bool $utf): array
    {
        $r = preg_split(self::set($utf)[$key], $s, -1, PREG_SPLIT_NO_EMPTY);
        if ($r === false) {
            throw new RuntimeException('secret_filter: regex ' . $key . ' failed (' . preg_last_error() . ')');
        }
        return $r;
    }

    private static function note(?array &$found, string $kind): void
    {
        if ($found !== null) {
            $found[] = $kind;
        }
    }

    private static function strip(string $s): string
    {
        $r = preg_replace(self::set(self::$utf)['strip'], '', $s);
        if ($r === null) {
            throw new RuntimeException('secret_filter: regex strip failed');
        }
        return $r;
    }

    /** Python's len(): characters for UTF-8 text, bytes otherwise. */
    private static function len(string $s): int
    {
        if (!self::$utf) {
            return strlen($s);
        }
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : (int) preg_match_all('/./su', $s);
    }

    private static function lower(string $s): string
    {
        return self::$utf && function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    /** 'strong', 'weak' (a bare 'key') or null for a name that does not mark a secret. */
    public static function nameKind(?string $name): ?string
    {
        $w = self::words();
        $words = [];
        foreach (self::split('word_split', (string) $name, false) as $p) {
            $words[] = strtolower($p);
        }
        if (!$words) {
            return null;
        }
        $head = $words[count($words) - 1];
        $secretish = false;
        foreach ($words as $x) {
            if (isset($w['strong'][$x]) || $x === 'key') {
                $secretish = true;
                break;
            }
        }
        if (count($words) > 1 && isset($w['label'][$head]) && $secretish) {
            return null;
        }
        if ($head === 'key') {
            $others = array_slice($words, 0, -1);
            if (!$others) {
                return 'weak';
            }
            foreach ($others as $x) {
                if (!isset($w['benign'][$x])) {
                    return 'strong';
                }
            }
            return null;
        }
        if ($secretish) {
            return 'strong';
        }
        $joined = implode('', $words);
        foreach (self::SUFFIXES as $suf) {
            if (str_ends_with($joined, $suf)) {
                return 'strong';
            }
        }
        return null;
    }

    // ---- 4. random-looking runs (always ASCII: they are runs of [A-Za-z0-9+/=_-]) -------------------------
    private static function mixed(string $s): bool
    {
        return preg_match('/[A-Z]/', $s) === 1 && preg_match('/[a-z]/', $s) === 1 && preg_match('/[0-9]/', $s) === 1;
    }

    private static function wordish(string $s): bool
    {
        $pieces = self::split('dash_split', $s, false);
        if (!$pieces) {
            return false;
        }
        foreach ($pieces as $p) {
            if (!self::is('ident_piece', $p, $m, 0, 0, false)) {
                return false;
            }
        }
        return true;
    }

    private static function looksRandom(string $s): bool
    {
        return strlen($s) >= 8 && self::mixed($s) && !self::wordish($s) && !self::is('hexlike', $s, $m, 0, 0, false);
    }

    private static function randomRun(string $run): bool
    {
        $core = rtrim($run, '=');
        $marked = str_contains($core, '+') || strlen($core) < strlen($run);
        if (str_contains($core, '/')) {
            $segs = array_values(array_filter(explode('/', $core), fn($x) => $x !== ''));
            if (strlen($core) < 32) {
                return false;
            }
            foreach ($segs as $sg) {
                if (strlen($sg) >= 20 && self::looksRandom($sg)) {
                    return true;
                }
            }
            if ($marked) {
                foreach ($segs as $sg) {
                    if (self::looksRandom($sg)) {
                        return true;
                    }
                }
            }
            return false;
        }
        return (strlen($core) >= 40 && self::looksRandom($core)) || ($marked && strlen($core) >= 32 && self::looksRandom($core));
    }

    private static function hasRandomRun(string $s): bool
    {
        $r = preg_match_all(self::set(self::$utf)['run'], $s, $mm);
        if ($r === false) {
            throw new RuntimeException('secret_filter: regex run failed');
        }
        foreach ($mm[0] as $run) {
            if (self::randomRun($run)) {
                return true;
            }
        }
        return false;
    }

    /** TIER2 L489: secret_filter.py's _aws_shaped, word for word (it says why and what was measured). */
    private static function awsShaped(string $run, string $rest): bool
    {
        if (preg_match('/^[A-Za-z0-9+\/]{40}$/D', $run) !== 1 || (!str_contains($run, '/') && !str_contains($run, '+'))
            || !self::mixed($run) || preg_match('/^\.[A-Za-z0-9]{1,5}\b/', $rest) === 1) {
            return false;
        }
        foreach (preg_split('/[\/+]/', $run) as $p) {
            if (strlen($p) >= 6 && !self::wordish($p) && !self::is('hexlike', $p, $m, 0, 0, false)) {
                return true;
            }
        }
        return false;
    }

    /** TIER2 L452 (and L241): secret_filter.py's _path_masked, word for word (it says why). */
    private static function pathMasked(string $run, string $rest): ?string
    {
        if (!str_contains($run, '/') || str_contains($run, '+') || str_contains($run, '=')
            || str_starts_with($run, '//') || !self::is('path_ext', $rest)) {
            return null;
        }
        $out = [];
        foreach (explode('/', $run) as $seg) {
            if ($seg !== '' && self::looksRandom($seg)) {
                $out[] = sprintf(self::MASK, 'random');
            } elseif ($seg === '' || (self::wordish($seg) && !self::is('long_piece', $seg))) {
                $out[] = $seg;
            } else {
                return null;
            }
        }
        return implode('/', $out);
    }

    private static function valueExempt(string $value, string $kind): bool
    {
        $v = self::strip($value);
        if ($v === '' || str_starts_with($v, '<redacted')) {
            return true;
        }
        if (self::is('placeholder', $v) || isset(self::words()['ok'][self::lower($v)]) || self::is('number', $v)
            || self::is('arith', $v)) {
            return true;
        }
        if ((self::is('pathlike', $v) || self::is('file_name', $v)) && !self::hasRandomRun($v)) {
            return true;
        }
        if ($kind === 'weak' && (self::len($v) <= 4 || (self::len($v) <= 64 && self::is('ident', $v)))) {
            return true;
        }
        return false;
    }

    /** The verdict's lead (TIER2 L306): $text, what stands before PASS, is spaces or tabs and at most one lower-case
     *  label word that names no secret. */
    private static function verdictLead(string $text): bool
    {
        if (!self::is('verdict_lead', $text, $m)) {
            return false;
        }
        $label = (string) ($m['label'] ?? '');
        return $label === '' || self::nameKind($label) === null;
    }

    /** The verdict word (TIER2 L245): $val, the text after a line-leading PASS:, is five or more plain words. */
    private static function verdictProse(string $val): bool
    {
        $words = 0;
        foreach (self::split('ws_run', $val, self::$utf) as $tok) {
            if (self::is('verdict_punct', $tok) || self::is('verdict_masked', $tok)) {
                continue;
            }
            if (!self::is('verdict_word', $tok)) {
                return false;
            }
            $words++;
        }
        return $words >= 5;
    }

    /** structure_opener (TIER2 L274): a value that is exactly { or [ with nothing after it on the line. */
    private static function structureOpener(string $val): bool
    {
        $v = self::strip($val);
        return $v === '{' || $v === '[';
    }

    /** Where the value that starts at $s[$start] ends (secret_filter.py's _value_extent, in bytes). */
    private static function valueExtent(string $s, int $start, bool $query): int
    {
        $n = strlen($s);
        $c = $start < $n ? $s[$start] : '';
        if ($c === '"' || $c === "'") {
            $i = $start + 1;
            while ($i < $n) {
                if ($s[$i] === '\\') {
                    $i += 2;
                    continue;
                }
                if ($s[$i] === $c) {
                    return $i + 1;
                }
                $i++;
            }
            return $n;
        }
        if ($query) {
            return self::is('query_value', $s, $m, 0, $start) ? $start + strlen($m[0]) : $start;
        }
        return $n;
    }

    private static function maskAssignments(string $s, ?array &$found): string
    {
        $out = '';
        $pos = $scan = 0;
        $n = strlen($s);
        while (self::is('assign', $s, $m, PREG_OFFSET_CAPTURE, $scan)) {
            $name = $m['name'][0];
            $start = $m[0][1];
            $vstart = $start + strlen($m[0][0]);
            $kind = self::nameKind($name);
            if ($kind === null || $vstart >= $n || (str_contains($m['sep'][0], ':') && self::is('file_name', $name))) {
                $scan = $vstart;
                continue;
            }
            $end = self::valueExtent($s, $vstart, $start > 0 && ($s[$start - 1] === '?' || $s[$start - 1] === '&'));
            $val = (string) substr($s, $vstart, $end - $vstart);
            $q = ($val !== '' && ($val[0] === '"' || $val[0] === "'")) ? $val[0] : '';
            $closed = $q !== '' && strlen($val) >= 2 && str_ends_with($val, $q);
            $inner = $closed ? (string) substr($val, 1, -1) : (string) substr($val, strlen($q));
            if ($q === '' && (self::structureOpener($val) || ($name === 'PASS' && $m['q'][0] === ''
                    && str_starts_with($m['sep'][0], ':') && self::verdictLead((string) substr($s, 0, $start))
                    && self::verdictProse($val)))) {
                $scan = $vstart;   // a structure opener, or the verdict word's PASS head: the rest of the line is judged on
                continue;
            }
            if ($q !== '') {
                $first = $inner;
            } elseif (self::is('arith_word', $inner, $am)) {
                $first = $am[0];
            } else {
                $parts = self::split('ws_run', $inner, self::$utf);
                $first = rtrim($parts[0] ?? '', ",;)]}'\"");
            }
            if (self::valueExempt($first, $kind)) {
                $scan = max($vstart, $vstart + ($q !== '' ? strlen($val) : strlen($first)));
                continue;
            }
            self::note($found, 'named');
            $out .= substr($s, $pos, $vstart - $pos) . $q . sprintf(self::MASK, 'named') . ($closed ? $q : '');
            $pos = $scan = $end;
        }
        return $out . substr($s, $pos);
    }

    private static function unquote(string $val): array
    {
        if (strlen($val) >= 2 && ($val[0] === '"' || $val[0] === "'") && $val[strlen($val) - 1] === $val[0]) {
            return [$val[0], (string) substr($val, 1, -1)];
        }
        return ['', $val];
    }

    /** The masked form of $val when $name marks a secret and $val is not an ordinary value, else null. */
    private static function maskedValue(string $name, string $val, ?array &$found, string $tag): ?string
    {
        $kind = self::nameKind($name);
        if ($kind === null) {
            return null;
        }
        [$q, $inner] = self::unquote($val);
        $head = self::is('scheme', $inner, $m) ? $m[0] : '';
        $rest = (string) substr($inner, strlen($head));
        $hasHead = $head !== '' && $rest !== '';
        $body = $hasHead ? $rest : $inner;
        if (self::valueExempt($body, $kind)) {
            return null;
        }
        self::note($found, $tag);
        return $q . ($hasHead ? $head : '') . sprintf(self::MASK, $tag) . $q;
    }

    // ---- 5. this process's own secret-named variables ------------------------------------------------------
    private static function envSecretValues(): array
    {
        $now = hrtime(true) / 1e9;
        if ($now - self::$envAt <= 1.0) {
            return self::$envValues;
        }
        $saved = self::$utf;
        $vals = [];
        try {
            foreach ((array) getenv() as $k => $v) {
                $v = (string) $v;
                self::$utf = preg_match('//u', $v) === 1;
                try {
                    $v = self::strip($v);
                    if (self::len($v) < 8 || self::nameKind((string) $k) !== 'strong') {
                        continue;
                    }
                    if (self::valueExempt($v, 'strong') || self::is('hexlike', $v)
                        || (self::is('pathlike', $v) && !self::hasRandomRun($v))) {
                        continue;
                    }
                    $vals[$v] = strlen($v);
                } catch (RuntimeException $e) {
                    $vals[$v] = strlen($v);   // a value the rules cannot read is masked by its bytes anyway
                }
            }
        } finally {
            self::$utf = $saved;
        }
        arsort($vals);
        self::$envValues = array_map('strval', array_keys($vals));
        self::$envAt = $now;
        return self::$envValues;
    }

    /** @internal one line, no line end, through every line rule. */
    public static function redactLine(string $s, ?array &$found = null): string
    {
        if ($s === '') {
            return $s;
        }
        $saved = self::$utf;
        self::$utf = preg_match('//u', $s) === 1;
        try {
            return self::lineRules($s, $found);
        } finally {
            self::$utf = $saved;
        }
    }

    private static function lineRules(string $s, ?array &$found): string
    {
        $namesCurl = self::is('curl_line', $s);   // the line as it came (TIER2 L293): why, beside _CURL_LINE there
        $namesMysql = self::is('mysql_line', $s);   // the same, for mysql_anywhere (TIER2 L290's reverse parity)
        foreach (self::envSecretValues() as $v) {
            if ($v !== '' && str_contains($s, $v)) {
                $s = str_replace($v, sprintf(self::MASK, 'env'), $s);
                self::note($found, 'env');
            }
        }
        foreach ([['url_password', 'url-password'], ['webhook', 'webhook'], ['slack_hook', 'webhook'],
                  ['curl_user', 'curl-password'],
                  ['curl_glued', 'curl-password'], ['bearer', 'bearer'], ['basic', 'basic-auth'],
                  ['netrc', 'netrc'], ['netrc_alone', 'netrc'], ['mysql_password', 'mysql-password'],
                  ['mysql_anywhere', 'mysql-password']] as [$key, $tag]) {
            if ($key === 'curl_glued' && !$namesCurl) {
                continue;   // a glued user flag is read only on a line that names curl (TIER2 L293)
            }
            if ($key === 'mysql_anywhere' && !$namesMysql) {
                continue;   // a -p of eight or more is read off the client's command only on a line that names a client
            }
            $s = self::sub($key, function ($m) use ($tag, &$found) {
                if (str_starts_with($m[2], '<redacted') || self::is('placeholder', $m[2])) {
                    return $m[0];
                }
                self::note($found, $tag);
                return $m[1] . sprintf(self::MASK, $tag);
            }, $s);
        }
        // TIER2 L375: new PDO($dsn, 'user', '<value>'); why, beside _POSITIONAL_DB in secret_filter.py
        $s = self::sub('positional_db', function ($m) use (&$found) {
            if (str_starts_with($m['val'], '<redacted') || self::is('placeholder', $m['val'])) {
                return $m[0];
            }
            self::note($found, 'db-password');
            return $m['head'] . sprintf(self::MASK, 'db-password');
        }, $s);
        foreach (self::PERSONAL as $n => [$kind, $_src]) {
            $s = self::sub('personal' . $n, function ($m) use ($kind, &$found) {
                if ($kind === 'card number'
                    && in_array(preg_replace('/[^0-9]/', '', substr($m[0], strlen($m[1]))), self::TEST_CARDS, true)) {
                    return $m[0];
                }
                self::note($found, 'personal');
                return $m[1] . sprintf(self::MASK, 'personal');
            }, $s);
        }
        foreach (self::PREFIXES as $n => [$_body, $tag]) {
            $s = self::sub('prefix' . $n, function ($m) use ($tag, &$found) {
                self::note($found, $tag);
                return sprintf(self::MASK, $tag);
            }, $s);
        }
        $named = function ($m, $tag) use (&$found) {
            $masked = self::maskedValue($m['name'], $m['val'], $found, $tag);
            return $masked === null ? $m[0] : $m[1] . $masked;
        };
        $s = self::sub('define', fn($m) => $named($m, 'named'), $s);
        $s = self::sub('setenv', fn($m) => $named($m, 'named'), $s);
        $s = self::sub('go_decl', fn($m) => $named($m, 'named'), $s);
        $s = self::maskAssignments($s, $found);
        // a --name value as any named value, and two or more digits after a strong secret-named flag whose last word
        // counts nothing (TIER2 L290's reverse parity; secret_filter.py's _flag_value)
        $s = self::sub('flag', function ($m) use (&$found) {
            $masked = self::maskedValue($m['name'], $m['val'], $found, 'flag');
            if ($masked === null) {
                [$q, $inner] = self::unquote($m['val']);
                $parts = preg_split('/[-_]/', strtolower($m['name']));
                if (self::is('flag_digits', $inner) && self::nameKind($m['name']) === 'strong'
                    && !in_array((string) end($parts), self::COUNT_WORDS, true)) {
                    self::note($found, 'flag');
                    $masked = $q . sprintf(self::MASK, 'flag') . $q;
                }
            }
            return $masked === null ? $m[0] : $m[1] . $masked;
        }, $s);

        $safe = [];
        if (preg_match_all(self::set(self::$utf)['safe_urls'], $s, $mm, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException('secret_filter: regex safe_urls failed');
        }
        foreach ($mm[0] as [$t, $o]) {
            $safe[] = [$o, $o + strlen($t)];
        }
        return self::sub('run', function ($m) use ($safe, &$found, $s) {
            [$t, $o] = $m[0];
            foreach ($safe as [$a, $b]) {
                if ($a <= $o && $o < $b) {
                    return $t;
                }
            }
            if (!(self::randomRun($t) || self::awsShaped($t, substr($s, $o + strlen($t))))) {
                return $t;
            }
            self::note($found, 'random');
            return self::pathMasked($t, substr($s, $o + strlen($t))) ?? sprintf(self::MASK, 'random');
        }, $s, PREG_OFFSET_CAPTURE);
    }

    /** @internal a PEM boundary in a line (ASCII patterns, judged as bytes). */
    public static function pem(string $which, string $s, int $offset = 0): ?array
    {
        return self::is($which, $s, $m, PREG_OFFSET_CAPTURE, $offset, false) ? [$m[0][1], $m[0][1] + strlen($m[0][0])] : null;
    }

    /** str.splitlines(keepends=True) */
    public static function splitLines(string $text): array
    {
        return self::split('lines', $text, false);
    }

    /** The complete lines at the front of $carry (or, past 64 KiB with no line end, all of it up to a whole
     * character), taken out of it. */
    public static function takeLines(string &$carry): string
    {
        $cut = strrpos($carry, "\n");
        if ($cut !== false) {
            $done = substr($carry, 0, $cut + 1);
            $carry = (string) substr($carry, $cut + 1);
            return $done;
        }
        if (strlen($carry) <= 65536) {
            return '';
        }
        $at = strlen($carry);
        $i = $at - 1;
        $k = 0;
        while ($i >= 0 && $k < 3 && (ord($carry[$i]) & 0xC0) === 0x80) {
            $i--;
            $k++;
        }
        if ($i >= 0) {
            $lead = ord($carry[$i]);
            $need = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : ($lead >= 0xC0 ? 2 : 1));
            if ($need > 1 && $at - $i < $need) {
                $at = $i;
            }
        }
        $done = substr($carry, 0, $at);
        $carry = (string) substr($carry, $at);
        return $done;
    }

    public static function redact($text, ?array &$found = null): string
    {
        if ($text === null) {
            return '';
        }
        return (new SecretFilterRedactor())->feed((string) $text, $found);
    }

    public static function hasSecret($text): bool
    {
        $found = [];
        self::redact($text, $found);
        return (bool) $found;
    }

    // ---- install(): a script's own output ----------------------------------------------------------------------
    public static function install(): void
    {
        if (self::$installed || (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg')) {
            return;
        }
        self::$installed = true;
        ob_start([SecretFilterOutput::class, 'handle'], 1, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
        if (!in_array('secret_filter.mask', stream_get_filters(), true)) {
            stream_filter_register('secret_filter.mask', SecretFilterStream::class);
        }
        foreach (['stdout' => 'STDOUT', 'stderr' => 'STDERR'] as $tag => $const) {
            if (defined($const)) {
                stream_filter_append(constant($const), 'secret_filter.mask', STREAM_FILTER_WRITE, $tag);
            }
        }
        // PHP writes these two copies of an error line to the terminal below both of the above
        self::$takeDisplay = strtolower(trim((string) ini_get('display_errors'))) === 'stderr';
        self::$takeLog = filter_var(ini_get('log_errors'), FILTER_VALIDATE_BOOLEAN) && !self::logLandsInAFile((string) ini_get('error_log'));
        if (self::$takeDisplay) {
            ini_set('display_errors', '0');
        }
        if (self::$takeLog) {
            ini_set('log_errors', '0');
        }
        if (self::$takeDisplay || self::$takeLog) {
            self::$prevHandler = set_error_handler([self::class, 'onError']);
        }
        register_shutdown_function([self::class, 'atShutdown']);
    }

    /**
     * Whether PHP's log copy of an error line lands in a file (or the system log) instead of on the terminal.
     * PHP opens error_log for append, creating it, and when that open fails it hands the line to the SAPI's own
     * logger, which on the command line writes it to stderr below the stream filter (php_log_err_with_severity
     * in main/main.c). Until 2026-11-30 any error_log that was set counted as a file here, so XAMPP's php.ini,
     * whose error_log names a logs/ folder that does not exist, printed every warning and fatal unmasked on PHP
     * 8.5 (TIER2 L197).
     */
    private static function logLandsInAFile(string $log): bool
    {
        $log = trim($log);
        if ($log === '') {
            return false;
        }
        if (strtolower($log) === 'syslog') {
            return true;
        }
        if (file_exists($log)) {
            return is_file($log) && is_writable($log);
        }
        $dir = dirname($log);
        return is_dir($dir) && is_writable($dir);
    }

    /** @internal set_error_handler: print the copies PHP would have put on the terminal, masked, then go on. */
    public static function onError(int $no, string $msg, string $file = '', int $line = 0): bool
    {
        self::$lastSeen = $no . '|' . $msg . '|' . $file . '|' . $line;
        if (error_reporting() & $no) {
            self::printError($no, $msg, $file, $line);
        }
        if (self::$prevHandler !== null) {
            return (bool) call_user_func(self::$prevHandler, $no, $msg, $file, $line);
        }
        return false;
    }

    private static function printError(int $no, string $msg, string $file, int $line): void
    {
        $type = self::errorType($no);
        $text = (self::$takeLog ? "PHP {$type}:  {$msg} in {$file} on line {$line}\n" : '')
            . (self::$takeDisplay ? "{$type}: {$msg} in {$file} on line {$line}\n" : '');
        if ($text !== '' && defined('STDERR')) {
            @fwrite(STDERR, $text);   // through the stream filter
        }
    }

    private static function errorType(int $no): string
    {
        switch ($no) {
            case E_ERROR:
            case E_CORE_ERROR:
            case E_COMPILE_ERROR:
            case E_USER_ERROR:
                return 'Fatal error';
            case E_RECOVERABLE_ERROR:
                return 'Recoverable fatal error';
            case E_WARNING:
            case E_CORE_WARNING:
            case E_COMPILE_WARNING:
            case E_USER_WARNING:
                return 'Warning';
            case E_PARSE:
                return 'Parse error';
            case E_NOTICE:
            case E_USER_NOTICE:
                return 'Notice';
            case E_DEPRECATED:
            case E_USER_DEPRECATED:
                return 'Deprecated';
        }
        return 'Unknown error';
    }

    /** @internal a fatal error (or a warning its handler never saw) is printed masked; then the held partial lines. */
    public static function atShutdown(): void
    {
        try {
            if (self::$takeDisplay || self::$takeLog) {
                $e = error_get_last();
                if ($e !== null && self::$lastSeen !== $e['type'] . '|' . $e['message'] . '|' . $e['file'] . '|' . $e['line']) {
                    self::printError((int) $e['type'], (string) $e['message'], (string) $e['file'], (int) $e['line']);
                }
            }
        } catch (Throwable $t) {
            // never change the script's exit code from here
        }
        register_shutdown_function([self::class, 'flushStreams']);   // again, after the script's own shutdown functions
        self::flushStreams();
    }

    /** @internal */
    public static function flushStreams(): void
    {
        foreach (['STDOUT', 'STDERR'] as $c) {
            if (defined($c)) {
                @fflush(constant($c));
            }
        }
    }
}

/** Line rules plus the one rule that spans lines: a PEM private-key block. */
final class SecretFilterRedactor
{
    private bool $inPem = false;

    public function line(string $body, ?array &$found = null): string
    {
        $mask = sprintf(SecretFilter::MASK, 'private-key');
        try {
            if ($this->inPem) {
                $e = SecretFilter::pem('pem_end', $body);
                if ($e === null) {
                    return $mask;
                }
                $this->inPem = false;
                return $mask . SecretFilter::redactLine((string) substr($body, $e[1]), $found);
            }
            $b = SecretFilter::pem('pem_begin', $body);
            if ($b === null) {
                return SecretFilter::redactLine($body, $found);
            }
            if ($found !== null) {
                $found[] = 'private-key';
            }
            $e = SecretFilter::pem('pem_end', $body, $b[1]);
            if ($e !== null) {
                return SecretFilter::redactLine((string) substr($body, 0, $b[0]), $found) . $mask
                    . SecretFilter::redactLine((string) substr($body, $e[1]), $found);
            }
            $this->inPem = true;
            return SecretFilter::redactLine((string) substr($body, 0, $b[0]), $found) . $mask;
        } catch (Throwable $t) {
            return sprintf(SecretFilter::MASK, 'filter-error');   // a line the rules could not judge is not printed
        }
    }

    public function feed(string $text, ?array &$found = null): string
    {
        try {
            $lines = SecretFilter::splitLines($text);
        } catch (Throwable $t) {
            return sprintf(SecretFilter::MASK, 'filter-error') . "\n";
        }
        $out = '';
        foreach ($lines as $raw) {
            $body = rtrim($raw, "\r\n");
            $out .= $this->line($body, $found) . substr($raw, strlen($body));
        }
        return $out;
    }
}

/** The output buffer under echo and print: whole lines out, masked. */
final class SecretFilterOutput
{
    private static string $carry = '';
    private static ?SecretFilterRedactor $redactor = null;

    public static function handle(string $buf, int $phase): string
    {
        try {
            self::$redactor ??= new SecretFilterRedactor();
            if ($phase & PHP_OUTPUT_HANDLER_CLEAN) {
                self::$carry = '';
                return '';
            }
            self::$carry .= $buf;
            if ($phase & (PHP_OUTPUT_HANDLER_FLUSH | PHP_OUTPUT_HANDLER_FINAL)) {
                $done = self::$carry;
                self::$carry = '';
            } else {
                $done = SecretFilter::takeLines(self::$carry);
            }
            return $done === '' ? '' : self::$redactor->feed($done);
        } catch (Throwable $t) {
            self::$carry = '';
            return sprintf(SecretFilter::MASK, 'filter-error') . "\n";
        }
    }
}

/** The stream filter on STDOUT and STDERR: whole lines out, masked; a flush or the close lets the rest out. */
final class SecretFilterStream extends php_user_filter
{
    private string $carry = '';
    private ?SecretFilterRedactor $redactor = null;

    public function filter($in, $out, &$consumed, $closing): int
    {
        try {
            $this->redactor ??= new SecretFilterRedactor();
            $data = '';
            $bucket = null;
            while ($b = stream_bucket_make_writeable($in)) {
                $data .= $b->data;
                $consumed += $b->datalen;
                $bucket = $b;
            }
            $this->carry .= $data;
            if ($closing || $bucket === null) {   // fflush() calls with no data; the close comes once
                $done = $this->carry;
                $this->carry = '';
            } else {
                $done = SecretFilter::takeLines($this->carry);
            }
            if ($done === '') {
                return $bucket === null ? PSFS_PASS_ON : PSFS_FEED_ME;
            }
            $text = $this->redactor->feed($done);
            if ($bucket !== null) {
                $bucket->data = $text;
                stream_bucket_append($out, $bucket);
                return PSFS_PASS_ON;
            }
            if (!$closing) {
                stream_bucket_append($out, stream_bucket_new($this->stream, $text));
                return PSFS_PASS_ON;
            }
            // at the close the stream can no longer make a bucket (PHP 8.4: TypeError): write the masked rest
            $fh = @fopen($this->params === 'stderr' ? 'php://stderr' : 'php://stdout', 'wb');
            if ($fh) {
                fwrite($fh, $text);
                fclose($fh);
            }
            return PSFS_PASS_ON;
        } catch (Throwable $t) {
            $this->carry = '';
            return PSFS_FEED_ME;   // never let unjudged bytes through, never throw (a throw here sets exit code 255)
        }
    }
}

final class SecretFilterCli
{
    public static function main(array $args): int
    {
        secret_filter_install();
        $cmd = $args[0] ?? null;
        if ($cmd === '--selftest') {
            return self::selftest();
        }
        if ($cmd === '--scan') {
            return count($args) > 1 ? self::scan(array_slice($args, 1)) : 2;
        }
        if ($cmd === '--cat') {
            return count($args) > 1 ? self::cat(array_slice($args, 1)) : 2;
        }
        if ($cmd !== null) {
            echo "usage: php secret_filter.php [--cat FILE... | --scan FILE... | --selftest]  (no argument: stdin to stdout)\n";
            return 2;
        }
        while (($line = fgets(STDIN)) !== false) {
            echo $line;
        }
        return 0;
    }

    private static function cat(array $paths): int
    {
        $bad = 0;
        foreach ($paths as $p) {
            $t = is_file($p) ? @file_get_contents($p) : false;
            if ($t === false) {
                echo $p . ": unreadable\n";
                $bad++;
                continue;
            }
            echo $t;
        }
        return $bad ? 2 : 0;
    }

    private static function scan(array $paths): int
    {
        $hits = $bad = 0;
        foreach ($paths as $p) {
            $t = is_file($p) ? @file_get_contents($p) : false;
            if ($t === false) {
                echo $p . ": unreadable\n";
                $bad++;
                continue;
            }
            $r = new SecretFilterRedactor();
            $n = 0;
            foreach (SecretFilter::splitLines($t) as $raw) {
                $n++;
                $found = [];
                $r->line(rtrim($raw, "\r\n\x0b\x0c\x1c\x1d\x1e"), $found);
                if ($found) {
                    $hits++;
                    $kinds = array_values(array_unique($found));
                    sort($kinds);
                    echo $p . ':' . $n . ': ' . implode(', ', $kinds) . "\n";
                }
            }
        }
        echo 'scan: ' . $hits . ' line(s) with a secret-shaped value in ' . count($paths) . " file(s)\n";
        return $hits ? 1 : ($bad ? 2 : 0);
    }

    private static function selftest(): int
    {
        $ok = true;
        $check = function (string $name, $passed, string $detail = '') use (&$ok) {
            $ok = $ok && (bool) $passed;
            echo 'selftest: ' . $name . ' -> ' . ($passed ? 'ok' : 'WRONG ' . $detail) . "\n";
        };
        $j = fn(string ...$p) => implode('', $p);
        // Planted secrets, each joined from parts (the Python selftest's own values): no file holds a key-shaped
        // string, and a failure says only whether the value leaked, never the value.
        $vendor = [
            'anthropic' => $j('sk-', 'ant-', 'api03-', str_repeat('Ab1Cd2Ef3Gh4', 3)),
            'openai' => $j('sk-', 'proj-', str_repeat('Qw9Er8Ty7Ui6', 2)),
            'github' => $j('gh', 'p_', 'Zx1Cv2Bn3Mm4Lk5Jh6Gf7Ds8'),
            'github-pat' => $j('github', '_pat_', '11ABCDEFG0', 'abcdefghij', 'KLMNOP1234'),
            'slack' => $j('xo', 'xb-', '1234567890-', 'abcdEFGHijkl'),
            'aws' => $j('AK', 'IA', 'QWERTYUIOP', 'ASDFGH'),
            'google' => $j('AI', 'za', 'SyA1b2C3d4E5f6G7h8I9j0K1l2M3n4O5p6Q'),
            'meta' => $j('EA', 'AG', 'm0ZBz1x2Y3c4V5b6N7m8'),
            'square' => $j('sq0', 'atp-', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7'),
            'brevo' => $j('xkey', 'sib-', '0a1b2c3d4e5f6a7b8c9d', '-', 'Qw1Er2Ty3Ui4Op5A'),
            'sendgrid' => $j('SG', '.', 'Ab1Cd2Ef3Gh4Ij5K', '.', 'Lm6No7Pq8Rs9Tu0Vw1Xy2'),
            'stripe' => $j('sk', '_live_', 'Ab1Cd2Ef3Gh4Ij5K'),
            'nvidia' => $j('nv', 'api-', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7'),
            'replicate' => $j('r8', '_', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7'),
            'discord-bot' => $j('MT', 'Iz4Nj', 'U2Nzg5MDEyMzQ1Njc4', '.', 'Gh3k9L', '.', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9S'),
            'jwt' => $j('ey', 'JhbGciOiJIUzI1NiJ9', '.', 'eyJzdWIiOiIxMjM0NTY3ODkwIn0', '.', 'Sf1KxwRJSMeKKF2QT4fwpMeJf36P'),
        ];
        $bw = $j('Zq81Lm/Rt5Vb2Nc6Xw9KpD4s', 'F7gH0jUe3Ty8Ii1OaS5dG2hJ', '6kLz9Xc4Vb7Nm1Q0wE3rT6yU', '8iO2pA5sDw==');
        $named = [
            'a shell export of a session key' => [$j('export BW_', 'SESSION=', '"', $bw, '"'), $bw],
            'a short password in an env line' => [$j('DB_', 'PASS', 'WORD=hunter2xyz'), 'hunter2xyz'],
            'a JSON password' => [$j('{"pass', 'word": "s3cr3t-value", "user": "rage"}'), 's3cr3t-value'],
            'a YAML api key' => [$j('api_', 'key: abcdEFGH1234'), 'abcdEFGH1234'],
            'a PHP array secret' => [$j("'sec", "ret' => 'abc123def'"), 'abc123def'],
            'a PHP define' => [$j("define('OD9_WEBHOOK_", "SECRET', 'a1b2c3d4e5f6')"), 'a1b2c3d4e5f6'],
            'an Apache SetEnv' => [$j('SetEnv APP_', 'TOKEN q9w8e7r6t5y4'), 'q9w8e7r6t5y4'],
            'a --password flag' => [$j('--pass', 'word hunter2abc'), 'hunter2abc'],
            'a --token= flag' => [$j('--tok', 'en=abcdef123456'), 'abcdef123456'],
            'a Bearer header' => [$j('Authorization: Bearer ', 'abc.def.ghi123456789'), 'abc.def.ghi123456789'],
            'a Basic header' => [$j('authorization: Basic ', 'dXNlcjpwYXNzd29yZA=='), 'dXNlcjpwYXNzd29yZA=='],
            'curl -u user:password' => [$j('curl -u admin:', 'hunter2abc https://x.test'), 'hunter2abc'],
            'a password in a URL' => [$j('https://user:', 'p4ssw0rdX@example.test/x'), 'p4ssw0rdX'],
            'a Discord webhook token' => [$j('https://discord.com/api/webhooks/123456789012345678/', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9St0'),
                'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9St0'],
            // TIER2 L455 (see Python): a Slack webhook's short or lowercase key, and a NAMED AWS secret key
            'a Slack webhook URL with a short key' => [$j('https://hooks.sl', 'ack.com/services/T0AB1CD2E/B0FG3HI4J/',
                'Hq7m', 'Z2kP9wx4'), $j('Hq7m', 'Z2kP9wx4')],
            'a Slack webhook URL with a lowercase key' => [$j('https://hooks.sl', 'ack.com/services/T0AB1CD2E/B0FG3HI4J/',
                'abcdefgh', 'ijklmnopqrstuvwx'), $j('abcdefgh', 'ijklmnopqrstuvwx')],
            'a named AWS secret key' => [$j('aws_secret_access_', 'key = wJalrXUt', 'nFEMI/K7MD', 'ENG/bPxRfi', 'CYEXAMPLEKEY'),
                $j('nFEMI/K7MD', 'ENG/bPxRfi')],
            'an AWS secret key standing alone' => [$j('wJalrXUt', 'nFEMI/K7MD', 'ENG/bPxRfi', 'CYEXAMPLEKEY'),
                $j('nFEMI/K7MD', 'ENG/bPxRfi')],
            'a token in a query string' => [$j('https://x.test/cb?access_', 'token=abc123DEF456&state=ok'), 'abc123DEF456'],
            'a random value under a bare key' => [$j('"key": "', 'aB3dE6gH9jK2mN5pQ8sT"'), 'aB3dE6gH9jK2mN5pQ8sT'],
            'a camelCase token name' => [$j('accessTok', 'en: Zz9Yy8Xx7Ww6'), 'Zz9Yy8Xx7Ww6'],
            'a header with dashes' => [$j('x-api-', 'key: Q1w2E3r4T5y6'), 'Q1w2E3r4T5y6'],
            'the session key alone on a line' => [$bw, $bw],
            // TIER2 L191: .netrc and mysql -p
            'a one-line .netrc entry' => [$j('machine x.test login rage pass', 'word hunter2abc'), 'hunter2abc'],
            'a .netrc password alone on its line' => [$j('  pass', 'word Hunter2abc'), 'Hunter2abc'],
            'a .netrc default entry' => [$j('default login anonymous pass', 'word gu3st-Pw'), 'gu3st-Pw'],
            'a quoted .netrc password with a space' => [$j('machine x.test login rage pass', 'word "ab9 cd8"'), 'ab9 cd8'],
            'mysql -p' => [$j('mysql -uroot -p', 'hunter2abc dbname'), 'hunter2abc'],
            'mysqldump -p' => [$j('mysqldump -h db -u bk -p', 'S3cr3tPw x > x.sql'), 'S3cr3tPw'],
            'mariadb-dump -p' => [$j('/usr/bin/mariadb-dump -p', "'q9 w8' db | gzip"), 'q9 w8'],
            // TIER2 L245 and L274: the look-alikes of a verdict line, a shell counter and a structure opener stay
            // masked (no colon in these names: the filter masks a printed label after "PASS:")
            'a random token after a line-leading upper-case PASS and colon' => [$j('PASS: ', 'Zz9Yy8', 'Xx7Ww6'), $j('Zz9Yy8', 'Xx7Ww6')],
            'two words after PASS and colon' => [$j('PASS: ', 'tango ', 'foxtrot'), $j('tango ', 'foxtrot')],
            'four plain words after PASS and colon (five are needed)' => [$j('PASS: ', 'alpha bravo ', 'charlie delta'),
                $j('alpha bravo ', 'charlie delta')],
            'a hyphenated passphrase after PASS and colon' => [$j('PASS: ', 'staple-', 'orbit-', 'lantern-', 'quill'),
                $j('staple-', 'orbit-', 'lantern-', 'quill')],
            'five plain words after a lower-case pass and colon (a YAML key)' => [$j('pa', 'ss: ', 'alpha bravo charlie ', 'delta echo'),
                $j('alpha bravo charlie ', 'delta echo')],
            'five plain words after a capitalised Pass and colon' => [$j('Pa', 'ss: ', 'alpha bravo charlie ', 'delta echo'),
                $j('alpha bravo charlie ', 'delta echo')],
            'a verdict line with one random word among its words' => [$j('PASS: the swap holds ', 'Ab1Cd2', 'Ef3Gh4', ' on both sides'),
                $j('Ab1Cd2', 'Ef3Gh4')],
            'a secret named later on a verdict line' => [$j('PASS: the swap holds on both sides, pass', 'word: Lantern'), 'Lantern'],
            'a counter whose expansion holds junk that is not arithmetic' => [$j('pass=$((', 'q9@W', 'x))'), $j('q9@W', 'x')],
            'an expansion that never closes' => [$j('pass=$((', 'Hunter2abc'), 'Hunter2abc'],
            'a brace with a value after it on the same line' => [$j('"pass": {"x": "', 'Ab1Cd2', 'Ef3Gh4Ij5', '"}'), $j('Ab1Cd2', 'Ef3Gh4Ij5')],
            // the leader's stop-1 survivors (2026-12-06): each exemption holds only where it was meant to. The first pinned
            // "PASS only at the line start"; since TIER2 L306 one label word may stand before it, so it pins the new edge
            'five plain words after two words and PASS and colon (one label word at most)' => [
                $j('a note PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a hash and PASS and colon' => [$j('# PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'),
                $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a dash and PASS and colon' => [$j('- PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'),
                $j('alpha bravo ', 'charlie delta echo')],
            'a random token glued after a complete expansion' => [$j('pass=$((pass+1))', 'Ab1Cd2', 'Ef3Gh4'), $j('Ab1Cd2', 'Ef3Gh4')],
            'a brace, a space and a one-line object' => [$j('"pass": { "x": "', 'Ab1Cd2', 'Ef3Gh4Ij5', '" }'), $j('Ab1Cd2', 'Ef3Gh4Ij5')],
            'a bracket, a space and a one-line list' => [$j('"pass": [ "', 'Ab1Cd2', 'Ef3Gh4Ij5', '" ]'), $j('Ab1Cd2', 'Ef3Gh4Ij5')],
            // TIER2 L306 (2026-12-09): one lower-case label word may lead a verdict; every other lead is judged as before
            'four plain words after a label and PASS and colon (five are needed)' => [
                $j('selftest PA', 'SS: ', 'alpha bravo ', 'charlie delta'), $j('alpha bravo ', 'charlie delta')],
            'a random token after a label and PASS and colon' => [$j('selftest PA', 'SS: ', 'Zz9Yy8', 'Xx7Ww6'), $j('Zz9Yy8', 'Xx7Ww6')],
            'five plain words after a lead that is a secret name' => [
                $j('tok', 'en PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a lead that is a bare key' => [
                $j('key PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a lead holding an equals sign' => [
                $j('x=1 PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a lead holding a colon' => [
                $j('note: PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a capitalised label' => [
                $j('Note PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after an upper-case label' => [
                $j('DB PA', 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a label and a non-ASCII space' => [
                $j("selftest\u{a0}PA", 'SS: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a label and a lower-case pass and colon' => [
                $j('selftest pa', 'ss: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'five plain words after a label and a capitalised password and colon' => [
                $j('selftest Pass', 'word: ', 'alpha bravo ', 'charlie delta echo'), $j('alpha bravo ', 'charlie delta echo')],
            'a secret named later on a labelled verdict line' => [
                $j('selftest PA', 'SS: the label holds on both sides, pass', 'word: Lantern'), 'Lantern'],
            // TIER2 L293 (2026-12-09): each spelling of curl's user flags the commit gate refuses, and the 17-digit form
            'curl -su, a bundled group' => [$j('curl -su admin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl -sSu, a bundled group' => [$j('curl -sSu admin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl -u glued to its user' => [$j('curl -uadmin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl -sSu glued to its user' => [$j('curl -sSuadmin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl --user= with an equals sign' => [$j('curl --user=admin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl -U, the proxy user' => [$j('curl -U admin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl -U glued to its user' => [$j('curl -Uadmin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl --proxy-user' => [$j('curl --proxy-user admin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'curl --proxy-user= with an equals sign' => [$j('curl --proxy-user=admin:', 'Hq7mZ2', 'kP9wx4 https://x.test'),
                $j('Hq7mZ2', 'kP9wx4')],
            'CURL in capitals with a glued user' => [$j('CURL -uadmin:', 'Hq7mZ2', 'kP9wx4 https://x.test'), $j('Hq7mZ2', 'kP9wx4')],
            'a bundled user flag on a continuation line' => [$j('  -su admin:', 'Hq7mZ2', 'kP9wx4 \\'), $j('Hq7mZ2', 'kP9wx4')],
            'a Discord bot token for a 17-digit id' => [
                $j('MT', 'IzNDU2', 'Nzg5MDEyMzQ1Njc', '.', 'Gh3k9L', '.', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9S'),
                $j('MT', 'IzNDU2', 'Nzg5MDEyMzQ1Njc', '.', 'Gh3k9L', '.', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9S')],
            'a Discord bot token for a 17-digit id, its last padding bits set' => [
                $j('MT', 'IzNDU2', 'Nzg5MDEyMzQ1Njd', '.', 'Gh3k9L', '.', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9S'),
                $j('MT', 'IzNDU2', 'Nzg5MDEyMzQ1Njd', '.', 'Gh3k9L', '.', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9S')],
            'a Square sandbox app secret' => [$j('sq0', 'csb-', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op'), $j('sq0', 'csb-', 'Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op')],
            'mysqlslap -p' => [$j('mysqlslap -p', 'Hq7m', 'Z2 --auto-generate-sql'), $j('Hq7m', 'Z2')],
            // TIER2 L290's reverse parity (2026-12-09): what the commit gate refuses in the mysql, flag and webhook families
            'sshpass -p before the client word' => [$j('sshpass -p', 'Hq7m', 'Z2kP ssh h mysql db'), $j('Hq7m', 'Z2kP')],
            'a -p after a semicolon on a mysql line' => [$j('mysql db < x.sql; x -p', 'Hq7mZ2', 'kP9w'), $j('Hq7mZ2', 'kP9w')],
            'an upper-case MYSQL with a short -p' => [$j('MYSQL -u root -p', 'Hq7m', ' db'), 'Hq7m'],
            'digits after a password flag' => [$j('tool --pass', 'word ', '3847', '5610'), $j('3847', '5610')],
            'digits after a token flag with =' => [$j('tool --tok', 'en=', '3847', '5610'), $j('3847', '5610')],
            'a webhook under /api/v10/ with a short token' => [
                $j('https://ptb.discord.com/api/v10/web', 'hooks/123456789012345678/', 'Hq7mZ2kP'), 'Hq7mZ2kP'],
            // TIER2 L291 (2026-12-09): Go's typed declaration and a quoted name assigned through a subscript
            'a Go var declaration with a type' => [$j('var db', 'Pass', 'word string = "', 'Hq7mZ2', 'kP9wx4', '"'), $j('Hq7mZ2', 'kP9wx4')],
            'a Go const declaration with a type' => [$j('const DB_', 'PASS', 'WORD string = "', 'Hq7mZ2', 'kP9wx4', '"'),
                $j('Hq7mZ2', 'kP9wx4')],
            'a Go declaration of a byte slice' => [$j('var api', 'Key []byte = []byte("', 'Hq7mZ2', 'kP9wx4', '")'), $j('Hq7mZ2', 'kP9wx4')],
            'a Python subscript assignment' => [$j("conf['db_", 'pass', "word'] = '", 'Hq7mZ2', 'kP9wx4', "'"), $j('Hq7mZ2', 'kP9wx4')],
            'a PHP subscript assignment' => [$j('$cfg["api', 'Key"] = "', 'Hq7mZ2', 'kP9wx4', '";'), $j('Hq7mZ2', 'kP9wx4')],
            'a subscript assignment with no spaces' => [$j("env['TO", "KEN']='", 'Hq7mZ2', 'kP9wx4', "'"), $j('Hq7mZ2', 'kP9wx4')],
            'a subscript assignment of an unquoted value' => [$j("os.environ['API_", "KEY'] = ", 'Hq7mZ2', 'kP9wx4'), $j('Hq7mZ2', 'kP9wx4')],
        ];
        foreach ($vendor as $kind => $value) {
            $out = secret_filter_redact($j('found ', $value, ' in the output'));
            $check("a $kind key is masked", !str_contains($out, $value) && str_contains($out, "<redacted:$kind>"),
                'leaked=' . var_export(str_contains($out, $value), true));
        }
        foreach ($named as $name => [$line, $value]) {
            $out = secret_filter_redact($line);
            $check("$name is masked", !str_contains($out, $value) && str_contains($out, '<redacted:'),
                'leaked=' . var_export(str_contains($out, $value), true));
        }
        $hard = [
            'an unquoted password with braces, @ and a backslash' => [$j('export OD9_PROD_DB_', 'PASS=Zk{9q@Wr', '\\(Tx7'),
                $j('export OD9_PROD_DB_', 'PASS=<redacted:named>')],
            'a YAML password with spaces' => [$j('pass', 'word: correct horse battery staple'), $j('pass', 'word: <redacted:named>')],
            'an INI password with spaces' => [$j('db_pass', 'word = my pass phrase'), $j('db_pass', 'word = <redacted:named>')],
            'a JSON password with an escaped quote' => [$j('{"pass', 'word": "ab\\"cd ef", "user": "rage"}'),
                $j('{"pass', 'word": "<redacted:named>", "user": "rage"}')],
            'an unclosed quote' => [$j('PASS', 'WORD="abc def'), $j('PASS', 'WORD="<redacted:named>')],
            'a flag value with an escaped space' => [$j('--pass', 'word abc\\ def --verbose'), $j('--pass', 'word <redacted:flag> --verbose')],
            'a PHP define with an escaped quote' => [$j("define('DB_", "PASS', 'a\\'b c');"), $j("define('DB_", "PASS', '<redacted:named>');")],
            'a one-line .netrc entry' => [$j('machine x.test login rage pass', 'word hunter2abc'),
                $j('machine x.test login rage pass', 'word <redacted:netrc>')],
            'a .netrc password alone' => [$j('pass', 'word Hunter2abc  '), $j('pass', 'word <redacted:netrc>  ')],
            'mysql -p' => [$j('mysql -uroot -p', 'hunter2abc dbname'), 'mysql -uroot -p<redacted:mysql-password> dbname'],
            // TIER2 L375 (the class word is split so the commit gate does not read it)
            'a positional PDO password' => [$j('new P', 'DO($dsn, \'band\', \'', 'Hq7mZ2', 'kP9wx4', '\');'),
                $j('new P', 'DO($dsn, \'band\', \'<redacted:db-password>\');')],
            'a positional new \\mysqli password after a call' => [
                $j('$c = new \\mys', 'qli(\'localhost\', getenv(\'DB_USER\'), \'', 'Hq7mZ2', 'kP9wx4', '\');'),
                $j('$c = new \\mys', 'qli(\'localhost\', getenv(\'DB_USER\'), \'<redacted:db-password>\');')],
            // TIER2 L306's own short example, L293's glued spelling, L291's two forms: the value alone, the rest kept
            'one word after a label and PASS and colon' => [$j('selftest PA', 'SS: x'), $j('selftest PA', 'SS: <redacted:named>')],
            'a glued curl user' => [$j('curl -uadmin:', 'Hq7mZ2', 'kP9wx4 https://x.test'),
                $j('curl -uadmin:', '<redacted:curl-password> https://x.test')],
            'a Go typed declaration' => [$j('var db', 'Pass', 'word string = "', 'Hq7mZ2', 'kP9wx4', '" // db'),
                $j('var db', 'Pass', 'word string = "<redacted:named>" // db')],
            'a subscript assignment' => [$j("conf['db_", 'pass', "word'] = '", 'Hq7mZ2', 'kP9wx4', "'  # db"),
                $j("conf['db_", 'pass', "word'] = '<redacted:named>'  # db")],
            // this filter's own curl mask tag is not the word curl: glued text after it on a line that names no curl
            // (the tag is joined apart: the commit gate reads the word curl inside it too, and would refuse this line)
            'a spaced curl user, then glued C++ text, on a line that names no curl' => [
                $j('x -u admin:', 'Hq7mZ2', 'kP9wx4 c = -juce::jmin(a, b)'),
                $j('x -u admin:', '<redacted:cu', 'rl-password> c = -juce::jmin(a, b)')],
        ];
        $twice = true;
        foreach ($hard as $name => [$line, $want]) {
            $check("$name is masked whole", secret_filter_redact($line) === $want);
            $twice = $twice && secret_filter_redact(secret_filter_redact($line)) === $want;
        }
        $check('the curl mask tag left by a first pass does not make a second pass read glued text (twice is once)', $twice);
        // TIER2 L452 (and L241): secret_filter.py's paths cases, word for word
        $paths = [
            'a random file name' => [$j('[prod-ahead] public_html/uploads/', 'Kq7Lm2Np4Rs8', 'Tv3Wx6Yz9Bc5Df1G', '.pdf'),
                '[prod-ahead] public_html/uploads/<redacted:random>.pdf'],
            'a random folder mid-path' => [$j('ops-backups/', 'Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', '/notes.txt'),
                'ops-backups/<redacted:random>/notes.txt'],
            'two random segments' => [$j('media/', 'Pq2Rs7Tu4Vw9', 'Xy3Za8Bc/', 'Fg5Hj1Kl8Mn3', 'Pq6Rs0Tu', '.jpg'),
                'media/<redacted:random>/<redacted:random>.jpg'],
            'a leading slash, a doubled slash and a 0 folder' => [$j('/home/u//0/', 'Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', '.png'),
                '/home/u//0/<redacted:random>.png'],
            'base64 with slashes and no extension' => [$j('seen qzv/', 'Mn4Bv7Cx2Zl9', 'Kj6Hg3Fd8Sa5', 'Qw1Er0Ty7Ui',
                '/wxk here'), 'seen <redacted:random> here'],
            'base64 with slashes before a method call' => [$j('x = qzv/', 'Mn4Bv7Cx2Zl9', 'Kj6Hg3Fd8Sa5', 'Qw1Er0Ty7Ui',
                '/wxk.strip()'), 'x = <redacted:random>.strip()'],
            'a run marked by +' => [$j('qzv/', 'Ab1Cd2Ef3Gh4', '+', 'Ij5Kl6Mn7Op8Qr9', '/wxk.txt'), '<redacted:random>.txt'],
            'a piece that is no plain name' => [$j('up/aB3dE5f/', 'Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', '.pdf'),
                '<redacted:random>.pdf'],
            'an upper-case extension' => [$j('camera/roll/', 'Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', '.JPG'), '<redacted:random>.JPG'],
            'a long hex piece beside a random file name' => [$j('share/', '9f2c4e7a1b3d5f6e8a0c', '2b4d6f8e0a1c3e5b7d9f/',
                'Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', '.pdf'), '<redacted:random>.pdf'],
            "a URL's host part" => [$j('get https:', '//Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', 'Pq2Rs7Tu4Vw9', '.zip@host'),
                'get https:<redacted:random>.zip@host'],
            'a listed extension used as a method call' => [$j('public/up/', 'Hm3Jq8Lp5Nr2', 'Tv7Wx4Zb6Cd9', '.json()'),
                '<redacted:random>.json()'],
        ];
        foreach ($paths as $name => [$line, $want]) {
            $out = secret_filter_redact($line);
            $check("L452: $name comes out as written", $out === $want && secret_filter_redact($out) === $out,
                'as written=' . ($out === $want ? 'True' : 'False'));
        }
        // TIER2 L240: labelled personal numbers, each joined at run time (no file may hold a labelled number)
        $personal = [
            'bank account number' => [$j('Bank Acc', 'ount #: '), $j('40021', '-77')],
            'account number' => [$j('Acc', 'ount No.: '), $j('0009', '87654', '321')],
            'routing number' => [$j('Rout', 'ing: '), $j('0110', '00015')],
            'card number' => [$j('Visa ca', 'rd: '), $j('4000 1234', ' 5678 9010')],
            'card security code' => [$j('CV', 'V: '), $j('9', '07')],
            'social security number' => [$j('SS', 'N: '), $j('078-05', '-1120')],
            'tax ID number' => [$j('EI', 'N: '), $j('12-34', '56789')],
            'date of birth' => [$j('Date of Bi', 'rth: '), $j('04/17', '/1990')],
            'ID document number' => [$j("Driver's Lic", 'ense: '), $j('R534', '-7781-', '9020')],
            'PIN' => [$j('PI', 'N: '), $j('48', '213')],
        ];
        foreach ($personal as $kind => [$label, $value]) {
            $check("a labelled $kind is masked to <redacted:personal> and its label kept",
                secret_filter_redact('before ' . $label . $value . ' after') === 'before ' . $label . '<redacted:personal> after');
        }
        $upLabel = strtoupper($personal['routing number'][0]);
        $check('a Routing label in capitals (case-insensitive, as the gate compiles them) is masked',
            secret_filter_redact($upLabel . $personal['routing number'][1]) === $upLabel . '<redacted:personal>');
        $check('a personal number and a named secret on one line are each masked once, both labels kept',
            secret_filter_redact($j($personal['PIN'][0], $personal['PIN'][1], ' api_', 'key: abcd', 'EFGH1234'))
            === $j($personal['PIN'][0], '<redacted:personal> api_', 'key: <redacted:named>'));
        $cardLabel = $personal['card number'][0];
        $check("a processor's published test card is not a card",
            secret_filter_redact($cardLabel . $j('4111 1111', ' 1111 1111')) === $cardLabel . $j('4111 1111', ' 1111 1111'));
        $shapesFile = __DIR__ . DIRECTORY_SEPARATOR . 'sensitive_shapes.json';
        if (is_file($shapesFile)) {
            $wantShapes = json_decode((string) file_get_contents($shapesFile), true);
            $check('the embedded personal shapes equal sensitive_shapes.json beside this file, pattern for pattern',
                $wantShapes === SecretFilter::PERSONAL);
            $check("a sample for every personal shape, in the JSON's order",
                is_array($wantShapes) && array_column($wantShapes, 0) === array_keys($personal));
        } else {
            echo "selftest: the embedded personal shapes against sensitive_shapes.json -> SKIPPED"
                . " (no sensitive_shapes.json beside this file, as on a server copy)\n";
        }
        $check('a file name and line number are not a name and its value',
            secret_filter_redact('tools/session_store.py:12: def load(self):') === 'tools/session_store.py:12: def load(self):');
        $check('the rest of a JSON line is kept', str_ends_with(secret_filter_redact($named['a JSON password'][0]), '"user": "rage"}'));
        $check('the rest of a query string is kept', str_contains(secret_filter_redact($named['a token in a query string'][0]), '&state=ok'));
        $pemLines = [$j('-----BEGIN ', 'OPENSSH PRIVATE ', 'KEY-----'), 'b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAA',
            'AAAAAQAAADMAAAALc3NoLWVkMjU1MTkAAAAg', $j('-----END ', 'OPENSSH PRIVATE ', 'KEY-----')];
        $pem = implode("\n", $pemLines) . "\n";
        $out = secret_filter_redact("before\n" . $pem . "after\n");
        $check('every line of a PEM private key is masked and the lines around it kept',
            !str_contains($out, $pemLines[1]) && !str_contains($out, $pemLines[2]) && str_starts_with($out, "before\n")
            && str_ends_with($out, "after\n") && substr_count($out, '<redacted:private-key>') === 4);
        $oneLine = $j('"private_key": "', $pemLines[0], '\\nMIIEvQIBADANBg\\n', $pemLines[3], '"');
        $check('a PEM key escaped on one JSON line is masked', !str_contains(secret_filter_redact($oneLine), 'MIIEvQIBADANBg'));
        // TIER2 L455 (see Python): a PGP private key block, and a spaced -u before a mask.
        $pgpBody = ['Version: Example 1', 'lQOYBGexample', 'wordsthatlooklikeprose and more', '=x7Qk'];
        $pgp = array_merge([$j('-----BEGIN PGP PRIV', 'ATE KEY BLOCK-----')], $pgpBody, [$j('-----END PGP PRIV', 'ATE KEY BLOCK-----')]);
        $out = secret_filter_redact("before\n" . implode("\n", $pgp) . "\nafter\n");
        $pgpClean = true;
        foreach ($pgpBody as $b) {
            $pgpClean = $pgpClean && !str_contains($out, $b);
        }
        $check('every line of a PGP private key block is masked and the lines around it kept',
            $pgpClean && str_starts_with($out, "before\n") && str_ends_with($out, "after\n")
            && substr_count($out, '<redacted:private-key>') === 6);
        foreach (['sort -u ', 'python -u ', 'curl -sSu ', 'curl -u'] as $cmd) {     // the last one is glued to the mask
            $line = $cmd . '<redacted:random> tail';
            $check(trim($cmd) . ' before a mask leaves the mask as it is', secret_filter_redact($line) === $line,
                secret_filter_redact($line));
        }
        $benign = [
            'C:/Users/Rage/Documents/NCZ-Content-Pipelines/src/pipeline1/highlight_scorer.py:262',
            'C:\\Users\\Rage\\AppData\\Local\\Temp\\claude\\5b6e7f11f1cd7b56\\scratchpad',
            'a1677d7 2026-11-29T08:17:33-06:00 fix(tests): find each site\'s files through its endpoint\'s requires',
            $j(str_repeat('0123456789abcdef', 2), '01234567'),
            '3462d023-c697-40a0-be18-0824391806a2',
            '{"input_tokens": 1234, "max_tokens": 4096, "pass": true, "tests_passed": 33}',
            $j('ANTHROPIC_API_', 'KEY: SET'),
            'selftest: PASS',
            $j('https://www.youtube.com/playlist?list=PL', 'a1B2c3D4e5F6g7H8i9J0k1L2m3N4o5P6'),
            $j('TOKEN_', 'FILE=~/.config/app/token.json'),
            '"key": "subscriptions-match-square"',
            'the vault session key in ~/.bashrc is gone; lock.sh said locked',
            'if key == other: pass',
            '--key K --target t',
            'PRIMARY KEY (`id`)',
            'sort_key: name',
            'ssh -o StrictHostKeyChecking=accept-new -o BatchMode=yes host',
            'C:/xampp/htdocs/freshthaband/public_html/shared-platform/admin/includes/ManageS3OAuthIntegrationHelper.php',
            '    secret-scan: PASS (0 findings in 3 staged files)',
            'token_count: 12, session_id: 3462d023-c697-40a0-be18-0824391806a2',
            "KeyError: 'missing'",
            'café — naïve résumé, 日本語のテキスト, emoji 🙂 and a non‑breaking space',
            '',
            // TIER2 L191's look-alikes: -p as a port or a flag, mysql -p prompting, a variable, prose about passwords
            'ssh -p 22 host',
            'mkdir -p /a/b',
            'cp -p a b',
            'mysql -u root -p dbname',
            'mysql -h h -P 3306',
            $j('mysql -u root -p', '"$DB_PASS" db'),
            $j('mysqldump -p', '${DB_PASS} --all-databases | gzip'),
            'Password reset link sent',
            $j('pass', 'word required'),
            $j('the pass', 'word is wrong'),
            $j('login with your pass', 'word below'),
            $j('machine x.test login rage pass', 'word $NETRC_PW'),
            // TIER2 L375's look-alikes, as the master's
            $j('new P', 'DO($dsn, $user, $pass);'),
            $j('new mys', 'qli(\'localhost\', \'root\', \'\');'),
            $j('new P', 'DO($dsn, \'band\', getenv(\'DB_PASS\'));'),
            $j('new P', 'DO($dsn, \'band\', \'${DB_PASS}\');'),
            $j('new P', 'DOx($dsn, \'band\', \'', 'Hq7mZ2', 'kP9wx4', '\');'),
            $j('my_mysqli_con', 'nect(\'h\', \'band\', \'', 'Hq7mZ2', 'kP9wx4', '\');'),
            $j('new P', 'DO($dsn, \'', 'Hq7mZ2', 'kP9wx4', '\');'),
            $j('new P', 'DO($dsn, \'band\', \'', 'Hq7mZ2', 'kP9wx4', '\' . $pepper);'),
            // TIER2 L245: the verdict word (the bot's lens test line, a real take's guard line, the sentinel's
            // drip_refs_check fixture) and shell counters; L274: structure openers
            'PASS: swap the parties and it holds.',
            'PASS: mechanism-named. Documented decisions (staff cut by nearly half, seven of 12 offices closed, 2020 rule '
            . "reinstated) plus a school's incentive to judge itself gently explain 29 investigations out of 200-plus "
            . "complaints; the take claims no order to bury cases, and marks the senators' question about directed "
            . 'priorities as an open question.',
            'PASS: 0 finding(s) over 52 mail units, none above baseline (20 baselined units).',
            '  PASS: the take names the seat -- not the person / party, and it holds for the US and EU too',
            'pass=$((pass+1))',
            '    pass=$(( pass + 1 ))',
            'pass=$((pass + 1)); echo done',
            'pass="$((pass+1))"',
            '"last_pass": {',
            '  "tokens": [',
            '    "pass_history": [',
            'SECRETS = {',
            // TIER2 L306: a checker's verdict under its label, and the stated residue (five plain words after a label
            // print); L293: the look-alikes of curl's user flags and a dotted name with a 23-letter first part; L291: the
            // shapes beside the Go declaration and the subscript (the reasons are beside the same list in the Python)
            '       selftest PASS: a 403 is the refusal, and a served control is clean',
            "selftest PASS: an inline script under script-src 'none' is a violation",
            $j('selftest PA', 'SS: alpha bravo charlie delta echo'),
            "\tself-test_x\tPASS: every check is registered and none is skipped",
            'const float c = -juce::jmin(MAX_CUT, x);',
            'git push -u origin HEAD:main',
            'curl -sS https://x.invalid/a:b -o out.txt',
            $j('curl -su ', '"$API_USER:$API_PW" https://x.test'),
            $j('curl -uadmin:', '$PW https://x.test'),
            $j('MyVeryLong', 'ClassNameForT.format.some_really_long_function_name'),
            'var tokenCount int = 0',
            'const tokenTTL time.Duration = 5',
            $j('var pass', 'word string'),
            $j('var tok', 'en string = ""'),
            $j('if tok', 'en == "abc" {'),
            "counts['pass'] = 0",
            "row['session_id'] = sid",
            $j("if env['TO", "KEN'] == expected:"),
            $j("value = conf['pass", "word']"),
            $j("conf['pass", "word'] = None"),
            $j('cache[pass', 'word] = hashed'),
            // TIER2 L290's reverse parity: the look-alikes of the mysql, flag and webhook widenings (the reasons are
            // beside the same list in the Python)
            'cp -pR a b; mysql db',
            'x -pthread y; mysql db',
            'gcc -pedantic-errors x.c',
            $j('<redacted:my', 'sql-password> then gcc -pedantic-errors x.c'),
            'docker run -p 3306:3306 mysql:8',
            'llm --max-tokens 4096',
            'tool --token-budget 5000 --auth-retries 10',
            $j('tool --pass', 'word 7'),
            'MySQL -p prompts for it',
            // TIER2 L240's look-alikes (sensitive_data.py's own false-positive list)
            $j('Sandbox test ca', "rd: 4111 1111", " 1111 1111 (Square's published value)"),
            'the routing table for /api/v1', 'account settings page, account number format',
            'card component: Card.tsx', $j('pin the dependency: ', 'requests==2.32'), 'license: MIT',
            'passport.authenticate("local")', $j('dob column added in ', 'migration 117'), $j('PIN_CODE_', 'LENGTH = 6'),
            $j('order #10', '01 total 45.00'), $j('Business/Mobile: (877) ', '555-0100'), 'git log --oneline -3',
            $j('Address: 10', '0 Example St.'), $j('commit 50855', '93 fix(email)'), $j('cvv in 20', '26 is still required'),
            $j('tin roof: 1', '23 squares'),
        ];
        foreach ($benign as $line) {
            $check('an ordinary line is left alone: ' . var_export(substr($line, 0, 48), true), secret_filter_redact($line) === $line, 'changed');
        }
        $samples = array_merge(array_values($vendor), array_column(array_values($named), 0), [$pem], $benign);
        $twice = true;
        foreach ($samples as $x) {
            $twice = $twice && secret_filter_redact(secret_filter_redact($x)) === secret_filter_redact($x);
        }
        $check('masking twice is masking once', $twice);
        $found = [];
        secret_filter_redact($named['a shell export of a session key'][0], $found);
        $check('found names the kinds masked', in_array('named', $found, true) || in_array('random', $found, true));
        $check('has_secret answers both ways', secret_filter_has_secret($bw) && !secret_filter_has_secret('git status'));
        $check('a name is judged by its words', SecretFilter::nameKind('BW_SESSION') === 'strong'
            && SecretFilter::nameKind('apiKey') === 'strong' && SecretFilter::nameKind('key') === 'weak'
            && SecretFilter::nameKind('primary_key') === null && SecretFilter::nameKind('max_tokens') === null
            && SecretFilter::nameKind('Author') === null && SecretFilter::nameKind('ANTHROPIC_API_KEY') === 'strong'
            && SecretFilter::nameKind('public_key') === null);
        $check('bytes that are not UTF-8 are judged, not passed or dropped',
            secret_filter_redact("caf\xe9 " . $j('DB_', 'PASS', 'WORD=hunter2xyz')) === "caf\xe9 " . $j('DB_', 'PASS', 'WORD=<redacted:named>'));
        $check('splitlines: every line end Python knows, and \\r\\n as one', SecretFilter::splitLines("a\r\nb\rc\x0bd\x0ce\xc2\x85f\xe2\x80\xa8g\n")
            === ["a\r\n", "b\r", "c\x0b", "d\x0c", "e\xc2\x85", "f\xe2\x80\xa8", "g\n"]);

        // ---- install() in a real child process, under three error setups -------------------------------------
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sf-php-selftest-' . getmypid() . '-' . mt_rand();
        @mkdir($tmp);
        $plainEnv = $j('plainlower', 'casevalue', 'xyz');
        $env = array_merge((array) getenv(), ['SF_FILE' => __FILE__, 'SF_PLANT' => $bw, 'SF_PEM' => rtrim($pem, "\n"),
            'MY_SERVICE_TOKEN' => $plainEnv, 'SF_EXIT' => '3']);
        $run = function (string $code, array $ini) use ($tmp, $env): array {
            $f = $tmp . DIRECTORY_SEPARATOR . 'child.php';
            $o = $tmp . DIRECTORY_SEPARATOR . 'out.txt';
            $e = $tmp . DIRECTORY_SEPARATOR . 'err.txt';
            file_put_contents($f, $code);
            $p = proc_open(array_merge([PHP_BINARY], $ini, [$f]), [0 => ['pipe', 'r'], 1 => ['file', $o, 'w'], 2 => ['file', $e, 'w']], $pipes, null, $env);
            if (!is_resource($p)) {
                return [-1, '', 'proc_open failed'];
            }
            fclose($pipes[0]);
            $rc = proc_close($p);
            return [$rc, (string) @file_get_contents($o), (string) @file_get_contents($e)];
        };
        $child = <<<'CHILD'
<?php
require getenv('SF_FILE');
secret_filter_install();
secret_filter_install();
$v = getenv('SF_PLANT');
echo 'BW_' . 'SESSION=' . $v . "\n";
printf("printf %s\n", 'tok' . 'en=' . $v);
print_r(['k' => $v]);
var_dump('x' . $v);
fwrite(STDOUT, 'fwrite-out BW_' . 'SESSION=' . $v . "\n");
fwrite(STDERR, 'fwrite-err BW_' . 'SESSION=' . $v . "\n");
echo 'partial ' . $v;
echo "\n";
fwrite(STDOUT, 'fw-partial ' . $v);
fflush(STDOUT);
fwrite(STDOUT, "\n");
passthru(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg("echo 'passthru ', getenv('SF_PLANT'), PHP_EOL;"));
echo 'bare env value: ' . getenv('MY_SERVICE_TOKEN') . "\n";
echo getenv('SF_PEM') . "\n";
trigger_error('warned tok' . 'en=' . $v, E_USER_WARNING);
echo 'ob_end_flush=' . var_export(@ob_end_flush(), true) . ' level=' . ob_get_level() . "\n";
echo 'after BW_' . 'SESSION=' . $v . "\n";
fwrite(STDOUT, 'no newline at the end ' . $v);
exit((int) getenv('SF_EXIT'));
CHILD;
        $throws = "<?php\nrequire getenv('SF_FILE');\nsecret_filter_install();\nthrow new RuntimeException('boom tok' . 'en=' . getenv('SF_PLANT'));\n";
        $own = "<?php\nrequire getenv('SF_FILE');\nsecret_filter_install();\nset_error_handler(function () { return false; });\n"
            . "trigger_error('own handler tok' . 'en=' . getenv('SF_PLANT'), E_USER_WARNING);\necho \"done\\n\";\n";
        $setups = [
            'this php.ini' => [],
            'display_errors=stderr and the log on the terminal' => ['-d', 'display_errors=stderr', '-d', 'log_errors=1', '-d', 'error_log='],
            'display_errors=1, no log' => ['-d', 'display_errors=1', '-d', 'log_errors=0'],
            // PHP falls back to stderr when it cannot open error_log (TIER2 L197: XAMPP's php.ini on PHP 8.5)
            'the log to an error_log PHP cannot open' => ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d',
                'error_log=' . $tmp . DIRECTORY_SEPARATOR . 'no-such-folder' . DIRECTORY_SEPARATOR . 'php_error.log'],
        ];
        foreach ($setups as $setup => $ini) {
            [$rc, $out, $err] = $run($child, $ini);
            $both = $out . $err;
            $check("[$setup] an installed script prints no planted secret through echo, printf, print_r, var_dump, fwrite, passthru or a warning, and keeps its exit code",
                $rc === 3 && !str_contains($both, $bw) && substr_count($both, '<redacted:') >= 10,
                "rc=$rc leaked=" . var_export(str_contains($both, $bw), true));
            $check("[$setup] nothing is lost: the partial lines, passthru's line and the warning all appear",
                str_contains($out, 'no newline at the end') && str_contains($out, 'fw-partial') && str_contains($out, 'passthru ')
                && str_contains($both, 'warned') && str_contains($both, 'Warning'));
            $check("[$setup] the PEM block, the environment secret and ob_end_flush",
                !str_contains($both, $pemLines[1]) && str_contains($both, '<redacted:private-key>')
                && !str_contains($both, $plainEnv) && str_contains($both, '<redacted:env>')
                && str_contains($out, 'ob_end_flush=false level=1'));
            [$rc, $out, $err] = $run($throws, $ini);
            $check("[$setup] an uncaught exception is shown masked and exits 255",
                $rc === 255 && !str_contains($out . $err, $bw) && str_contains($out . $err, 'Uncaught RuntimeException: boom'),
                "rc=$rc leaked=" . var_export(str_contains($out . $err, $bw), true));
            [$rc, $out, $err] = $run($own, $ini);
            $check("[$setup] a script's own error handler: the warning it hands back is shown masked",
                $rc === 0 && !str_contains($out . $err, $bw) && str_contains($out . $err, 'own handler') && str_contains($out, 'done'),
                "rc=$rc leaked=" . var_export(str_contains($out . $err, $bw), true));
        }
        [$rc, $out, $err] = $run($child, ['-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=1', '-d', 'pcre.recursion_limit=1']);
        $check('a line the rules cannot judge (every regex failing) is masked whole, never printed',
            !str_contains($out . $err, $bw) && str_contains($out . $err, '<redacted:filter-error>'),
            "rc=$rc leaked=" . var_export(str_contains($out . $err, $bw), true));
        $planted = $tmp . DIRECTORY_SEPARATOR . 'profile.txt';
        $clean = $tmp . DIRECTORY_SEPARATOR . 'clean.txt';
        file_put_contents($planted, "alias ll='ls -la'\n" . $named['a shell export of a session key'][0] . "\nexport PATH=\$PATH:/x\n");
        file_put_contents($clean, "alias ll='ls -la'\nexport PATH=\$PATH:/x\n");
        $cli = function (string ...$args) use ($run, $tmp): array {
            $code = "<?php\nrequire getenv('SF_FILE');\nexit(SecretFilterCli::main(" . var_export($args, true) . "));\n";
            return $run($code, []);
        };
        [$rc, $out] = $cli('--scan', $planted);
        $check('--scan names the file and line of a planted secret, exits 1, and never prints the value',
            $rc === 1 && str_contains($out, $planted . ':2:') && !str_contains($out, $bw), "rc=$rc");
        [$rc, $out] = $cli('--scan', $clean);
        $check('--scan of a clean file exits 0', $rc === 0 && str_contains($out, 'scan: 0 line(s)'), "rc=$rc");
        [$rc] = $cli('--scan', $tmp . DIRECTORY_SEPARATOR . 'missing.txt');
        $check('--scan of an unreadable file exits 2', $rc === 2, "rc=$rc");
        [$rc, $out] = $cli('--cat', $planted);
        $check('--cat prints a file masked', $rc === 0 && !str_contains($out, $bw) && str_contains($out, 'alias ll'), "rc=$rc");
        foreach (['child.php', 'out.txt', 'err.txt', 'profile.txt', 'clean.txt'] as $f) {
            @unlink($tmp . DIRECTORY_SEPARATOR . $f);
        }
        @rmdir($tmp);
        echo 'selftest: ' . ($ok ? 'PASS' : 'FAIL') . "\n";
        return $ok ? 0 : 1;
    }
}

}   // class_exists

if (!function_exists('secret_filter_install')) {
    /** Route this script's echo/print output, STDOUT, STDERR and PHP's terminal error lines through the mask. */
    function secret_filter_install(): void
    {
        SecretFilter::install();
    }

    /** $text with every secret-shaped value masked; $found, when an array, collects the kinds masked. */
    function secret_filter_redact($text, ?array &$found = null): string
    {
        return SecretFilter::redact($text, $found);
    }

    function secret_filter_has_secret($text): bool
    {
        return SecretFilter::hasSecret($text);
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === __FILE__) {
    exit(SecretFilterCli::main(array_slice($_SERVER['argv'], 1)));
}
