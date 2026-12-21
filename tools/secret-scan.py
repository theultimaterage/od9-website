#!/usr/bin/env python
"""secret-scan — refuse to commit credential material. Canonical, fleet-wide.

MERGED 2026-08-12 from two independent implementations that each caught what the other
missed. Keeping both would have been a parallel-implementation problem; picking one would
have thrown away real coverage.

  * OD9-Discord-Bot/scripts/scan_secrets.py — NAME-based. Flags `SOMETHING_PASSWORD =
    "literal"` regardless of the value's shape, which is the only way to catch a
    credential with no recognisable format (the old offda9 DB password, which reached
    config + two skills + git history). Brought over whole: php define()/putenv(), .env
    and shell assignment, generic code assignment, the mysql `-p<pass>` inline flag,
    placeholder/`.example`/filesystem-path exemptions, and value redaction.

  * claude-skills/tools/secret-scan.py — VALUE-based. Flags a token by its provider
    format even when the variable is innocently named. Brought over whole: provider
    patterns, the public-identifier distinction, `--staged` blob reading, and — the part
    neither had — a SELFTEST that runs before every scan and FAILS CLOSED.

Name-based alone misses `foo = "sq0csp-..."`. Value-based alone misses `DB_PASSWORD =
"hunter2islong"`. This does both.

WHAT IT WILL NOT DO
-------------------
Print a secret. A value is shown as its length only, `value hidden (24 chars)`. A gate that echoes what it caught
turns a near-miss into a leak in terminal scrollback and CI logs.

PUBLIC vs SECRET
----------------
Square's application id is the OAuth `client_id`, published in every authorize URL a
merchant sees. Reported, never blocking. A gate that cries wolf gets bypassed, and then
it is not a gate.

FAILS CLOSED
------------
Any scan runs the selftest first and refuses to vouch for a commit if the detector is
broken. "Found nothing" and "cannot find anything" are indistinguishable from the outside,
and that indistinguishability is the failure mode this fleet keeps re-learning.

Usage:
  secret-scan.py --selftest              prove the detector works  (exit 0 = healthy)
  secret-scan.py --staged                scan staged blobs         (exit 1 = secrets)
  printf '%s\\n' a b | secret-scan.py --stdin
  secret-scan.py --path <dir>            walk a tree on disk
  secret-scan.py <file>...  [--working]  named files; --working reads disk not the index
"""
from __future__ import annotations

import bisect
import functools
import os
import re
import subprocess
import sys

for _s in (sys.stdout, sys.stderr):
    if hasattr(_s, "reconfigure"):
        try:
            _s.reconfigure(encoding="utf-8", errors="replace")
        except Exception:
            pass

# --- name-based (from OD9) ------------------------------------------------------------
# A secret word ANYWHERE in a name, in EITHER case (TIER2 L49, 2026-12-07). Until then the rules
# were upper-case only, so `$password = '...'` in PHP and `db_password = "..."` in Python passed,
# while a glued upper-case name (DB + PASSWORD, SMTP + PASS, OPENAI + APIKEY) was caught; the
# substring match is kept so every name the old rule caught is still caught, in either case.
SECRET_WORDS = (r"(?:PASSWORD|PASSWD|PASS|PWD|SECRET|TOKEN|API_?KEY|ACCESS_?KEY"
                r"|CREDENTIAL|PRIVATE_?KEY|AUTH_?KEY)")
# The name starts at the start of a word. Without the look-behind, a mixed-case rule tries every
# position of a long run of word characters (a base64 blob, a minified bundle) and each try runs to
# the end of the run: quadratic, and the first old-against-new run sat on one such file for minutes.
# The selftest times a 200,000-character run.
SECRET_NAME = r"(?<![A-Za-z0-9_])[A-Za-z0-9_]*" + SECRET_WORDS + r"[A-Za-z0-9_]*"   # compiled with re.I below
SECRET_WORD = re.compile(SECRET_WORDS, re.I)

# Ordinary English words that hold a secret word, each from a real fleet file or the L49 line
# (BRANDING_PASSED=0 in a test protocol script), and each with a selftest case. An occurrence
# inside one of these words does not make the name a secret name; a secret word elsewhere in the
# same name still does (CHECKS_PASSED_PASSWORD is still a secret name), and BYPASS/COMPASS glued to
# WORD or WD are not treated as the English word. Residue: a real secret under a name whose ONLY
# secret word sits inside one of these words (CHECKS_PASSED="<a real password>") passes.
#   Added after the first old-against-new run over every tracked fleet file: TOKENIZE (an SQLite
#   FTS option, tokenize='porter unicode61', in the bot) and PASSES ("bulk passes:" in a manifesto
#   tool's comment).
#   Added with the L291 quoted-key form (2026-12-09), whose design measurement met them as JSON and PHP keys:
#   PASSAGE and PASSAGES (the manifesto's evidence files, "passage": "<a quoted source passage>", over 600 lines) and
#   PASSING (od9-web's scorecard data, 'passing' => '<a sentence>'). A secret word elsewhere in the same name is still
#   read (passage_password, passingToken).
ENGLISH_WORDS = re.compile(r"PASSED|PASSES|(?:BY|COM)PASS(?!W(?:OR)?D)|TOKENI[SZ]E|PASSAGES?|PASSING", re.I)


def names_a_secret(name: str) -> bool:
    """True when the name holds a secret word outside the listed English words, in either case."""
    return bool(SECRET_WORD.search(ENGLISH_WORDS.sub("_", name)))

# Template and example files (.example, .sample, .dist, .template) are scanned like any other
# file (TIER2 L49, 2026-12-07). Until then a file named so was skipped WHOLE, vendor shapes
# included, so a real password in .env.template or a real token in config.example.php passed.
# Now the value shapes always apply there, and the name rules apply with the placeholder
# exemptions every file gets (an empty value, your-..., changeme, <...>, ${...}).

# A value that only stands for one is judged WHOLE, never by a piece inside it (band cc2's fix round, 2026-12-09, the
# review's BUG-1). Until then PLACEHOLDER was searched anywhere in the value (_PH_PIECE below, the old text unchanged),
# so a real value that merely held a listed piece passed in every rule that asks it (the name rules since 2026-08-12,
# the seven L290 families, the L291 forms): a generated password holding a brace, a human one holding 123456, mock,
# sample or test (the review let 3,841 of 20,000 random 16-character passwords over letters, digits and 25 symbols go,
# 3,296 by the brace alone). Now a value is a placeholder only when it holds one of those pieces AND it is WHOLLY one
# of the forms below (anchored at both ends; callers strip it), so this gate lets go a subset of what the gate at
# 42c1765 let go and nothing it refused. Each form has a selftest case on both sides:
#  * an expression standing for a value: a variable ($NAME, $1, $name->field, $NAME['key'], $env:NAME, and a path
#    under one, $HOME/.a), ${...}, a command substitution $(...) or `...` (a rule's value may stop inside one), $((...)),
#    Apache's %{...}, a template slot {name} or {{ name }}, anything in angle brackets (<value>), and an environment
#    read (getenv(...), os.environ[...], os.getenv(...), process.env.NAME);
#  * an elided value: an ellipsis with at most twelve characters on either side (sk-..., EAAG...xyz);
#  * none or null;
#  * a phrase: words joined by - _ or . (no space: a passphrase is words joined by spaces), each word in ONE case
#    (lower case, UPPER case or Capitalised, digits allowed, never a mixed run such as Hq7mZ2), one of them a
#    placeholder word, digits allowed after it: your, example(s), placeholder, replace, todo, dummy, sample, fake,
#    mock, test(ing), unused, generate(d), xxx..., abc123, deadbeef, 123456..., changeme or change-me, match-the,
#    not-a-real (sq0csp-test-secret in SquareOAuthTest.php, unused-for-oauth in the engine's SquareOAuth.php,
#    your-password-here); "my" only as the first word (my-password); example, fake, mock, dummy, sample and test also
#    opening a camelCase word whose other humps are a capital and two or more lower-case letters (testPassword).
# Residue: a real value that holds a listed piece and is written whole in one of these forms: a variable or template
# expression, an elided value of at most 27 characters, none or null, a phrase of one-case words joined by - _ or .
# one of which is a placeholder word, or a placeholder word opening a camelCase word of dictionary humps. A value that
# merely holds a brace, 123456, mock, sample or test among other characters is judged as a value.
_PH_PIECE = re.compile(
    r"(?:^$|^\$|^`|your[_-]|^my[_-]|generate|match[_-]the|change[_-]?me|example|placeholder"
    r"|replace|todo|^xxx|dummy|sample|fake|^none$|^null$|getenv|\$_ENV|\$_SERVER|\$GLOBALS"
    r"|\$\{|\$\(|process\.env|os\.environ|<.+>|\.\.\.|\{|^test|mock|abc123|deadbeef|123456"
    r"|[-_]test[-_]|test[-_]secret|[-_]fake[-_]|not[-_]a[-_]real"
    r"|^unused[-_])", re.I)
_PH_WORD = (r"(?i:your|examples?|placeholder|replace|todo|dummy|sample|fake|mock|test(?:ing)?|unused|generated?|x{3,}"
            r"|abc123|deadbeef|1234567?8?9?0?|change[-_.]?me|match[-_.]the|not[-_.]a[-_.]real)[0-9]*")
_PH_CAMEL = r"(?i:example|fake|mock|dummy|sample|test)(?:[A-Z][a-z]{2,})+[0-9]*"
_PH_ONE_CASE = r"(?:[a-z0-9]+|[A-Z][A-Z0-9]*|[A-Z][0-9]*[a-z][a-z0-9]*)"
_PH_PHRASE = (r"(?:" + _PH_ONE_CASE + r"[-_.])*(?:" + _PH_WORD + r"|" + _PH_CAMEL + r")(?:[-_.]" + _PH_ONE_CASE + r")*"
              r"|(?i:my)[-_.]" + _PH_ONE_CASE + r"(?:[-_.]" + _PH_ONE_CASE + r")*")
_PH_VAR = r"\$(?:[A-Za-z_]\w*(?::[A-Za-z_]\w*)?|[0-9@*#?!$-])(?:->\w+|::\w+|\.\w+|\[[^\]\n]*\]|\(\))*(?:/\S*)?"
# Three more, each keyed to a false positive the fix round's design differential met once the pieces were gone: a
# shell array opening with an expansion (zsh's local -a line_tokens=(${(z)line}) in fresh-stream-center), a regular
# expression for a token, a character class with a count in an optional group (([0-9a-f]{64}) in ftb-site's cart check),
# and, after any form, closing punctuation a rule's value class takes from the sentence around it (-p<value>, and
# -p<value>` in the filter's PHP twins, TIER2 and the notes), as CURL_WORD allows. A bcrypt hash under a secret name is
# left to the bcrypt shape (BCRYPT_VALUE, in scan()).
_PH_EXPANSION = r"(?:\$\{[^{}\n]*\}|\$[A-Za-z_]\w*)"
_PH_FORMS = re.compile(
    r"^(?:"
    r"|" + _PH_VAR +
    r"|\$\{[^{}\n]*\}(?:/\S*)?"
    r"|\$\(\([^()\n]*\)\)|\$\([^()\n]*\)?"
    r"|`[^`\n]*`?"
    r"|%\{[^{}\n]*\}"
    r"|\{\{[^{}\n]*\}\}|\{[^{}\n]*\}"
    r"|<[^<>\n]*>"
    r"|(?:os\.(?:environ|getenv)|getenv|process\.env)\s*[\[(.].*"
    r"|[\w+/=-]{0,12}\.\.\.[\w+/=-]{0,12}"
    r"|(?i:none|null)"
    r"|\(" + _PH_EXPANSION + r"\)?"
    r"|\(?\[[^\]\n]+\](?:\{\d+(?:,\d*)?\}|[+*])\)?"
    r"|" + _PH_PHRASE +
    r")[).,;:`]*$")


class _Placeholder:
    """PLACEHOLDER.search(value): the match of the anchored forms when the WHOLE value is one of them and it holds a
    piece the gate at 42c1765 searched for (so nothing that gate refused is let go); None otherwise. The forms are tried
    first: they fail at once on most real values."""
    @staticmethod
    def search(value: str):
        m = _PH_FORMS.match(value)
        return m if m and _PH_PIECE.search(value) else None


PLACEHOLDER = _Placeholder()
# A bcrypt hash is a one-way hash, judged by its own shape in UNIVERSAL (refused outside fixture paths, as the HASH_ONLY
# note says); the name rules leave a value that is wholly one to it. Until the fix round the substring ^$ did that by
# accident for ANY value opening with $ (three hashes under password_hash in shared-platform's sync-snapshot.json).
BCRYPT_VALUE = re.compile(r"^\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}$")

# A string annotation in a Python signature (a def whose secret-named parameter is annotated with
# the quoted union bool | None, in NCZ's preflight.py) is a type, not a value: a union of dotted names, or Optional[...]. Only on a line that starts a def.
# Written so no two adjacent parts can match the same character (fix round, 2026-12-07): the first
# form's class held a space and was followed by \s*, so a union that did not match was tried in
# exponentially many ways (a 143-character def line took 9.6 s; the selftest times that shape). A
# term is a dotted name with an optional bracket that holds no bracket or pipe; terms are joined by
# a mandatory pipe. Residue: a secret spelled like a type union in a def line (the rule in scan()
# says exactly which).
_PY_TERM = r"[A-Za-z_][\w.]*(?:\[[\w., ]*\])?"
PY_ANNOTATION = re.compile(r"^[ \t]*(?:Optional\[[\w., |]*\]|" + _PY_TERM + r"(?:[ \t]*\|[ \t]*" + _PY_TERM + r")+)[ \t]*$")
DEF_LINE = re.compile(r"^\s*(?:async\s+)?def\s")

# Fixture data. A bcrypt hash is a ONE-WAY hash, not a usable credential, and seed files
# carry them by convention (database/seed.sql documents its own password as admin123 on
# the line above). Blocking every repo that ships seed data would get this gate switched
# off within a week — and the hash of a throwaway dev password is not what it exists to
# catch. A hash in ordinary application code still blocks; only fixture paths are exempt.
FIXTURE_PATH = re.compile(
    r"(?:^|/)(?:tests?|fixtures?|seeds?|__tests__)/|(?:^|/)seed[^/]*\.sql$|snapshot[^/]*\.json$", re.I)
# A test-NAMED file (TIER2 L292, 2026-12-09), from the fleet's own conventions as counted over every tracked file that
# day: pytest's test_*.py (523), *_test.py and conftest.py; od9's tests/test_*.php (19); PHPUnit's *Test.php (500);
# the C++ suites' test_*.cpp (14), *_test.cpp and *Tests.cpp (24); jest/vitest *.test.ts|js (7) and *.spec.js|ts.
# Left out on purpose: test-*.php|sh|sql (scripts and seed data: the engine's scripts/test-od9-send-endpoint.php is an
# ad-hoc script, not a test) and *TestCase.php (a base class).
TEST_FILE = re.compile(r"(?:^|/)(?:test_[^/]*\.(?:py|php|cpp)|[^/]+_test\.(?:py|cpp)|[^/]*[a-z0-9]Test\.php"
                       r"|[^/]*[a-z0-9]Tests\.cpp|[^/]+\.(?:test|spec)\.(?:js|jsx|ts|tsx|mjs|cjs)|conftest\.py)$")


def test_file(rel: str) -> bool:
    """A test-named file inside a tests/, fixtures/, seeds/ or __tests__/ folder of its OWN repository: `rel` is the
    path relative to that repository's root (TIER2 L292)."""
    return bool(FIXTURE_PATH.search(rel)) and bool(TEST_FILE.search(rel))


HASH_ONLY = {"bcrypt hash"}
PROSE_PATH = re.compile(r"\.(?:md|markdown|txt|rst)$", re.I)
SHELL_PATH = re.compile(r"\.(?:sh|bash)$", re.I)
CALL_SHAPE = re.compile(r"^[A-Za-z_][\w.]*\(.*\)")

# Names that IDENTIFY a credential rather than hold one: TOKEN_NAME = "csrf_token" is a
# field name, SESSION_COOKIE_NAME is a cookie key. Real in core/CSRF.php, and exactly the
# kind of everyday constant that would make developers stop reading this gate's output.
NAMES_A_THING = re.compile(r"(?:_NAME|_FIELD|_HEADER|_PARAM|_COOKIE|_PREFIX|_LABEL)$", re.I)
# The same suffixes in camelCase, now that mixed-case names are read (TIER2 L49), plus Status and
# Log, which the first old-against-new run met in fleet code ($tokenStatus = 'expiring',
# $passLog = 'logs/...jsonl'); _STATUS and _LOG in either spelling. Residue: a secret held in a
# variable named for a status or a log.
#   With the L291 quoted-key form (2026-12-09) the differential met error-message maps keyed by the state of a token
#   or key, 'CARD_TOKEN_EXPIRED' and 'CARD_TOKEN_USED' => '<a sentence>' (the band's SquarePayment.php and the
#   engine's Payment.php), 'api_key_unavailable' and 'token_unusable' => '<a sentence>' (the engine). A name ending in
#   _EXPIRED, _USED, _UNAVAILABLE or _UNUSABLE names a state, not a value. Residue: a secret held under such a name.
NAMES_A_THING_CAMEL = re.compile(r"(?<=[a-z0-9])(?:Name|Field|Header|Param|Cookie|Prefix|Label|Status|Log)$")
NAMES_A_STATE = re.compile(r"_(?:STATUS|LOG|EXPIRED|USED|UNAVAILABLE|UNUSABLE)$", re.I)

# Lint-suppression markers. Four skills in this very repo declare
# IGNORE_TOKEN = "brand-lint:ignore" — the NAME matches SECRET_NAME (…TOKEN…) so the
# name-based rule fired on all of them. A convention this fleet uses everywhere must not
# read as a credential, or the gate gets switched off within a week.
# Narrowed in the fix round (2026-12-07): `word:word` under any secret name passed, which is the
# user:password shape. A marker's right half is a lower-case directive (ignore, disable-next-line,
# noqa, e501): no upper-case letter and at most one digit. All 40 fleet lines the old form cleared
# still pass. Residue: a password of lower-case letters with at most one digit, after a colon.
LINT_MARKER = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]*:[a-z0-9][a-z0-9._-]*$")


def is_lint_marker(val: str) -> bool:
    return bool(LINT_MARKER.match(val)) and sum(c.isdigit() for c in val.split(":", 1)[1]) <= 1

# A value that is itself the NAME of a credential variable: TOKEN_KEY = "FB_PAGE_TOKEN"
# says which environment variable holds the token; it holds no token. Refused in NCZ on
# 2026-10-01 (the code was renamed to get past it) and refused again the same day in
# claude-config, where a memory note quoted that line. All capitals, words joined by
# underscores, ending in a credential word: no provider issues a secret shaped like that.
NAMES_A_VARIABLE = re.compile(
    r"^[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)*_(?:TOKEN|KEY|SECRET|PASSWORD|PASS|PWD|CREDENTIALS?|WEBHOOK)$")


def echoes_own_name(name: str, val: str) -> bool:
    """True when the value is just the constant's own name in lower snake_case.

    Status-enum constants are written this way all over the fleet —
    GEMINI_NO_CREDENTIALS = "no_credentials", CREDIT_AUTH_ERROR = "auth_error" —
    and the name matches SECRET_NAME (…CREDENTIAL…, …AUTH_KEY…), so the
    name-based rule fires on every one of them. A real credential is never equal
    to a suffix of its own variable name; a vocabulary token almost always is.
    Comparing against SUFFIXES rather than the whole name keeps the rule tight:
    ``API_KEY = "api_key"`` is still let through as an obvious placeholder by
    this rule, while ``API_KEY = "sk-live-..."`` is untouched and still blocks.
    (Written in NCZ on 2026-09-01; merged into the fleet copy on 2026-10-01.)
    """
    v = val.strip().lower()
    if not v or not re.fullmatch(r"[a-z][a-z0-9_]*", v):
        return False
    parts = name.strip().lower().split("_")
    return any("_".join(parts[i:]) == v for i in range(len(parts)))

# A filesystem path is not a secret — e.g. PRIVATE_KEY_PATH = "~/.ssh/id_rsa".
IS_PATH = re.compile(
    r"^[a-zA-Z]:[\\/]|^[/~]|[\\/].+[\\/]|\.(?:pem|key|crt|p12|pfx|exe|sh|py|php|json|ini|cnf)$", re.I)

PHP_RULES = [
    ("php define", re.compile(r"""define\s*\(\s*['"](%s)['"]\s*,\s*['"]([^'"]*)['"]""" % SECRET_NAME, re.I)),
    ("php putenv", re.compile(r"""putenv\s*\(\s*['"](%s)=([^'"]*)['"]""" % SECRET_NAME, re.I)),
]
ENV_RULE = ("env assign", re.compile(
    r"""^\s*(?:export\s+)?(%s)\s*=\s*['"]?([^\s'"#]+)['"]?""" % SECRET_NAME, re.I))
CODE_RULE = ("code assign", re.compile(r"""(%s)\s*[=:]\s*['"]([^'"\n]{8,})['"]""" % SECRET_NAME, re.I))

# --- TIER2 L291 (2026-12-09): the declaration forms the name rules did not read -------------------------------------
# The 12-09 probe table planted a plain value under a secret name in each form: 74 of its rows passed. Each rule below
# is a name rule like the three above: the same secret words, the same exemptions, the tests-and-prose one included.
#  * shell declaration: export, local, readonly, declare and typeset, with or without options, and EVERY name=value
#    pair after them: "declare [-aAfFgiIlnrtux] [-p] [name[=value] ...]", "local [option] name[=value] ...",
#    "readonly [-aAf] [-p] [name[=value]] ...", "export [-fn] [-p] [name[=value]]"
#    (https://www.gnu.org/software/bash/manual/html_node/Bash-Builtins.html and Bourne-Shell-Builtins.html, read
#    2026-12-09). The = is glued to the name, as bash needs it, so TypeScript's `readonly x = ...` is not read; in
#    any file, since a CI step, a Dockerfile and a note hold shell too. A pair ENV_RULE reads as well is reported once.
DECL_HEAD = re.compile(r"^\s*(?:export|local|readonly|declare|typeset)(?:\s+-[A-Za-z]+)*\s+")
DECL_PAIR = re.compile(r"""(?<!\S)(%s)=['"]?([^\s'"#]+)""" % SECRET_NAME, re.I)


class _DeclarationPairs:
    """finditer() over every name=value pair of a shell declaration line; nothing on any other line."""
    @staticmethod
    def finditer(line: str):
        head = DECL_HEAD.match(line)
        return DECL_PAIR.finditer(line, head.end()) if head else iter(())


DECL_RULE = ("shell declaration", _DeclarationPairs())
#  * typed assign: a name, a colon, a type, = and a quoted value: TypeScript, Kotlin and Swift (const NAME: string =
#    "...", val NAME: String = "..."), Python (NAME: str = "...", NAME: Final[str] = "...", str | None), Rust (let
#    NAME: &'static str = "..."); and Go's var NAME string = "..." and const NAME string = "...". The type is one name
#    with dots, an optional [..] or <..> and ?, joined to more by |; no two adjacent parts can take the same character
#    (the def-line union rule ran in exponential time until 12-07; the selftest times a long line of this shape). The
#    value floor is the code rule's: eight characters. A PHP typed property and a C or Java declaration were read.
#    The name does not stand directly after an = or a : (band cc2's fix round, 2026-12-09): there it is a value in a
#    key=value:key=value option string, as in ffmpeg's eof_action=pass:enable='between(t,...)' (NCZ's cut_take_short.py),
#    which no declaration syntax writes. Residue: none for a declaration.
_TYPE = (r"[&*]?(?:'\w+\s+)?[A-Za-z_][\w.]*(?:\[[^\]\n'\"=]*\]|<[^>\n'\"=]*>)?\??"
         r"(?:[ \t]*\|[ \t]*[A-Za-z_][\w.]*(?:\[[^\]\n'\"=]*\])?\??)*")
TYPED_RULE = ("typed assign", re.compile(r"""(?<![=:])(%s)[ \t]*:[ \t]*%s[ \t]*=[ \t]*['"]([^'"\n]{8,})['"]"""
                                         % (SECRET_NAME, _TYPE), re.I))
GO_TYPED_RULE = ("typed assign", re.compile(r"""\b(?:var|const)\s+(%s)\s+%s[ \t]*=[ \t]*['"]([^'"\n]{8,})['"]"""
                                            % (SECRET_NAME, _TYPE), re.I))
#  * Go's short declaration, NAME := "...": the code rule read only = and :.
COLON_EQ_RULE = ("code assign", re.compile(r"""(%s)\s*:=\s*['"]([^'"\n]{8,})['"]""" % SECRET_NAME, re.I))
#  * quoted key: a quoted name, then : (JSON, a Python dict, a JavaScript object), => (a PHP array) or ] = (a
#    subscript write: conf['NAME'] = '...', $_ENV["NAME"] = "..."), then a quoted value of eight characters or more,
#    the code rule's floor. A JSON schema ("password": {"type": ...}), null, a number, a variable and a call are not
#    quoted and are not read. The value's closing quote is not an escaped one (the differential met a junit fixture,
#    'pass': '<testcase classname=\"A\"...', in nightly-suites), and a key inside a string being built is code
#    between two literals, judged as the code rule judges it (inside_literal; the engine's provisioning script
#    writes "'smtp_pass' => " . var_export(...) . "," into a config).
#    Refused on purpose, as the review of 2026-12-09 judged right: a sentence or a rule string under a secret-named
#    quoted key is the exact shape of a real secret, so Laravel's stock lang/en/auth.php line (its password key holding
#    the sentence The provided password is incorrect.), a Laravel validation rule string under that key (required,
#    string, min:8, confirmed joined by pipes) and a prose label under it (Enter your password here) are refused
#    (executor G's differential found none of them in the fleet that day); such a file is changed, not this rule.
QKEY_RULE = ("quoted key", re.compile(r"""['"](%s)['"]\s*(?::|=>|\]\s*=)\s*['"]([^'"\n]{8,})(?<!\\)['"]"""
                                      % SECRET_NAME, re.I))
#  * SetEnv: Apache's "SetEnv env-variable [value]" (https://httpd.apache.org/docs/2.4/mod/mod_env.html, read
#    2026-12-09: "A value beginning with a single or double quote ... is treated as quoted, as with SetEnv"), in any
#    file (.htaccess, a vhost .conf, a note). A %{...} or ${...} value is a placeholder already.
SETENV_RULE = ("SetEnv", re.compile(r"""^\s*SetEnv\s+(%s)\s+['"]?([^\s'"#]+)""" % SECRET_NAME, re.I))
L291_RULES = [DECL_RULE, TYPED_RULE, GO_TYPED_RULE, COLON_EQ_RULE, QKEY_RULE, SETENV_RULE]

# Three values that are not values (TIER2 L49, 2026-12-07), each the narrowest form that clears a
# planted false positive, each with a selftest case on both sides:
#  * a value of one to three digits: a flag, a count, a retry number (TOKEN_RETRIES=3). Residue: a
#    real password of three digits or fewer passes; four digits and up are still refused.
#    A shell statement's `;` after it is not part of the value (pass=0; fail_n=0, in three bot scripts).
SHORT_DIGITS = re.compile(r"^\d{1,3};?$")
#  * a bash array, NAME=( ... ), in a .sh or .bash file: its elements are words, not one value
#    (PASS_LIST=(alpha beta)). Narrowed in the fix round (2026-12-07): it fired on ANY value that
#    opened with a paren in any env-like file, so DB_PASSWORD=(<value> in a .env, a value wrapped in
#    parens in an .ini, and an array holding one secret between plain words all passed. Now only
#    NAME=( with no space (the only form bash reads as an array) on a shell path, and only when every
#    element on that line is a plain word (letters joined by - _ .) or exempt by another rule (a
#    placeholder or $variable, a path, one to three digits, a variable's name). Elements are read as
#    bash reads words: quotes removed, a # at a word start ends the line, an unquoted ) closes the
#    array. Vendor shapes are still judged on every line. Residue: a secret of letters only (joined
#    by - _ . at most) written as an element; elements on continuation lines, which are not read.
ARRAY_ASSIGN = re.compile(r"=\(")
# A flag word counts as plain too (an argument array: args=(--name "$name"), in skills secret.sh; the
# fix round's full differential): one or two dashes before the letters.
PLAIN_WORD = re.compile(r"^-{0,2}[A-Za-z]+(?:[-_.][A-Za-z]+)*$")
_SH_TOKEN = re.compile(r"""\)|#|(?:\\.|"(?:\\.|[^"\\])*"|'[^']*'|[^\s"'\\()])+""")
_SH_UNQUOTE = re.compile(r"""\\(.)|["']""")


def array_of_words(body: str) -> bool:
    """True when every element of the bash array whose body (after the opening paren) is given is a
    plain word or exempt by another rule."""
    for t in _SH_TOKEN.finditer(body):
        w = t.group(0)
        if w in (")", "#"):
            break
        e = _SH_UNQUOTE.sub(lambda x: x.group(1) or "", w)
        if not (PLAIN_WORD.match(e) or PLACEHOLDER.search(e) or SHORT_DIGITS.match(e)
                or IS_PATH.search(e) or NAMES_A_VARIABLE.match(e)):
            return False
    return True
#  * code between two string literals: in "DB_PASS=" . $pass . "\n" the name sits INSIDE the
#    first literal, so the quote after `=` CLOSES that literal and the rule read ` . $pass . ` (the
#    code up to the next literal) as the value. The first old-against-new run found 30 more of
#    this one shape once lower-case names were read ("csrf_token=" + encodeURIComponent(..),
#    '?access_token=' . $t . '&..', "Total tokens: " . number_format(..)). Judged by the line
#    itself: when an odd number of that same quote character stands before the name, the name is
#    inside a literal and the "value" is code. (Superseded the narrower PHP-only form of the
#    previous commit, which cleared the line's plant and none of these.)
#    The count alone was too wide (fix round, 2026-12-07): one stray quote earlier on the line (an
#    apostrophe in an earlier string, an inch mark in a comment, the closing quote of a multi-line
#    string, a literal ending in a doubled backslash) made a complete, real NAME = "value" read as
#    code. So the "value" must also BEGIN the way code between two literals begins: whitespace or a
#    joining operator (. + , | & ~ %) or a closing paren. Only the leading edge is judged: judging the
#    end as well newly refused 5 of the 17 fleet lines this rule clears. Residue: a quoted secret
#    whose first character is whitespace or one of . + , | & ~ % ) AND that stands after an odd
#    number of the same quote on its line.
CODE_BETWEEN_LITERALS = re.compile(r"^[\s.+,|&~%)]")


def inside_literal(line: str, name_start: int, quote: str, val: str = "") -> bool:
    before = line[:name_start]
    if (before.count(quote) - before.count("\\" + quote)) % 2 != 1:
        return False
    return bool(CODE_BETWEEN_LITERALS.match(val))


#  * fetch()'s credentials option: credentials: 'same-origin' | 'include' | 'omit' is a browser
#    mode, not a credential (eleven fleet files). Only that name with exactly those values.
FETCH_CREDENTIALS = re.compile(r"^(?:same-origin|include|omit)$")
# Every MySQL client program that takes -p<password> (TIER2 L290, 2026-12-09: mysqladmin, mysqlimport, mysqlcheck,
# mysqlshow and mysqlslap were not read, while the output filter masks the first four): "-p[password] ... If given,
# there must be no space between --password= or -p and the password following it"
# (https://dev.mysql.com/doc/refman/8.4/en/connection-options.html; the client list is
# https://dev.mysql.com/doc/refman/8.4/en/programs-client.html; MariaDB's page names mariadb and mariadb-dump;
# all read 2026-12-09). A strict superset of the old list, so no line it read is lost.
MYSQL_LINE = re.compile(r"\b(?:mysql|mysqldump|mysqladmin|mysqlimport|mysqlcheck|mysqlshow|mysqlslap|mariadb"
                        r"|mariadb-dump)\b", re.I)
# Space before -p, so `--platform` and `-platform` do not read as a password flag. Two readings (L290, keyed to what
# each clears, 2026-12-09):
#  * anywhere on a line that names a client, as since 2026-08-12, with its floor of eight characters: it is what read
#    `sshpass -p<value> ssh host mysql`, and the floor keeps another tool's option cluster on the same line
#    (`cp -pR a b; mysql ...`) from reading as a password;
#  * inside the client's own command (after the client word, before any | ; or & of the line), three characters or
#    more, unquoted or in quotes that close around it (MYSQL_CMD). The closing quote and the three characters are
#    what keep text ABOUT the flag off: this file's own case labels ("mysqladmin -p", ...) read -p", as a value "," and
#    "cp -pR then mysql", "... cp -pR" read R (the 12-09 commit of this change was refused on four such lines).
#  Neither takes a value that opens with a space after an optional quote, which is how code joins -p to a variable
#  ("mysqladmin -p" + pw; the filter's quoted-value form read 139 such lines of the filter's and this file's own
#  sources in the 12-09 measurement). Residue: a value of one or two characters, one that holds a space, a quote,
#  | ; or &, and one of seven characters or fewer given to -p before the client word on its line.
#  The client's -p is read within 400 characters of the client word (RISK-2, fix round 2026-12-09: an unbounded span
#  re-read the rest of the line from every client word, and `mysql ` repeated over 48,000 characters took 9.5 s).
#  Residue: a -p of seven characters or fewer standing more than 400 characters after its client word.
MYSQL_PFLAG = re.compile(r"(?:^|\s)-p['\"]?([^\s'\"]{8,})")
MYSQL_CMD = re.compile(r"(?<![A-Za-z0-9_.\-])(?i:mysql|mysqldump|mysqladmin|mysqlimport|mysqlcheck|mysqlshow|mysqlslap"
                       r"|mariadb|mariadb-dump)(?i:\.exe)?(?![A-Za-z0-9_\-])[^|;&\n]{0,400}?(?<!\S)-p"
                       r"(?:\"([^\s\"|;&]{3,})\"|'([^\s'|;&]{3,})'|([^\s'\"|;&]{3,}))")

# --- TIER2 L290 (2026-12-09): the rule families the output filter masks by where a value sits -------------------------
# Each reads what secret_filter.py masks under the same tag (url-password, webhook, bearer, basic-auth, netrc, flag),
# with this gate's placeholder and variable exemptions (FAMILY_VALUE_OK below), and is judged in every file, tests
# and prose included, as the curl rule and the vendor shapes are. history_keyscan.py --selftest plants one sample of
# each, which the filter must mask under that tag and this gate must refuse.
# A value that only stands for one: a placeholder or a variable (PLACEHOLDER), the generic word for the thing
# (CURL_WORD: postgres://user:password@host in a doc), an environment variable's name (NAMES_A_VARIABLE), or a run
# of one filler character or a printf/format slot (***, xxx, ---, ___, ???, %s, %(name)s, {name}).
FAMILY_FILLER = re.compile(r"^(?:\*+|x+|-+|_+|\?+|%\(?\w*\)?[sd]|\{\w*\})$", re.I)


def family_value_ok(val: str) -> bool:
    v = val.strip()
    return (not v or bool(PLACEHOLDER.search(v)) or bool(CURL_WORD.match(v)) or bool(NAMES_A_VARIABLE.match(v))
            or bool(FAMILY_FILLER.match(v)))


#  * url-password: scheme://user:value@host, the filter's _URL_PASSWORD (a lower-case scheme, a user with no / : @
#    or space, a value with no @ / or space, then the @). Residue: a scheme written in capitals.
#    The scheme is at most 32 characters (RISK-2, fix round 2026-12-09: `a.` repeated over 80,000 characters took 5.7 s,
#    each word boundary re-reading the run). A longer scheme with a + . or - in its last 32 characters is still read
#    from there. Residue: a URL whose scheme is one run of more than 32 letters and digits.
URL_PASSWORD = re.compile(r"\b[a-z][a-z0-9+.\-]{0,31}://[^/\s:@]+:(?P<val>[^@\s/]+)@")
#  * webhook: a Discord webhook URL's token. "POST /webhooks/{webhook.id}/{webhook.token}"
#    (https://docs.discord.com/developers/resources/webhook, read 2026-12-09); the page names no host, /api prefix or
#    token length, so the host may have any subdomain (ptb., canary.: the match starts at discord, so any host part
#    before it is read without being spelled out; spelling it out cost a scan of every position of a long line) and
#    /api may carry a /v<digits> segment, which can only find more real tokens. Eight or more of letters, digits, - and
#    _, as the filter. Residue: a token shorter than eight characters.
WEBHOOK_URL = re.compile(r"discord(?:app)?\.com/api(?:/v\d+)?/webhooks/\d+/(?P<val>[A-Za-z0-9_\-]{8,})", re.I)
#  * bearer: Bearer and twelve or more token characters, the filter's _BEARER. Prose holds "bearer" before a long
#    word ("stop being bearer instruments. The same day", a test's "401 for bearer tok-from-the-file, sorry"), so a
#    value of lower-case words joined by - _ or . is prose WHEN prose goes on after it: it ends a sentence, or a
#    comma, semicolon, colon, ! ? or ) follows, or a space and a letter (PROSE_AFTER). A token in a header is
#    followed by a quote or the line's end. Residue: a token of lower-case letters only (so joined) with a sentence
#    going on after it.
BEARER = re.compile(r"\b(?:[Bb]earer|BEARER)\s+(?P<val>[A-Za-z0-9._~+/=\-]{12,})")
PROSE_WORDS = re.compile(r"^[a-z]+(?:[-_.][a-z]+)*\.?$")
PROSE_AFTER = re.compile(r"[,;:!?)]| +[A-Za-z]")


def prose_follows(line: str, m: re.Match) -> bool:
    return m.group("val").endswith(".") or bool(PROSE_AFTER.match(line, m.end()))
#  * basic-auth: Basic and twelve or more base64 characters, the filter's _BASIC, counted only when the value
#    decodes to text holding a colon, which every real Basic credential does: the client "constructs the user-pass
#    by concatenating the user-id, a single colon (":") character, and the password" and "obtains the
#    basic-credentials by encoding this octet sequence using Base64 ([RFC4648], Section 4)"
#    (https://www.rfc-editor.org/rfc/rfc7617, section 2, read 2026-12-09). "Basic authentication" and every other
#    word after Basic in the fleet decodes to no such text (192 lines of the 12-09 measurement, none a credential).
#    Residue: none that authenticates; a value that does not decode to user:password is not a Basic credential.
BASIC_AUTH = re.compile(r"\b(?:[Bb]asic|BASIC)\s+(?P<val>[A-Za-z0-9+/]{12,}={0,2})")


def basic_credential(val: str) -> bool:
    import base64
    import binascii
    try:
        text = base64.b64decode(val + "=" * (-len(val) % 4), validate=True).decode("utf-8")
    except (binascii.Error, ValueError):
        return False
    return ":" in text and text.isprintable()


#  * netrc: a password after a machine, login or account pair or after default, and a line that is only
#    "password <value>" (an entry split over lines), the filter's _NETRC and _NETRC_ALONE. "they may be separated
#    by spaces, tabs, or new-lines" (https://www.gnu.org/software/inetutils/manual/html_node/The-_002enetrc-file.html);
#    curl: "Quoted strings are the only way a space character can be used in a username or password"
#    (https://everything.curl.dev/usingcurl/netrc.html; both read 2026-12-09). Prose says "an account whose password
#    the server rejects" and "account missing/inactive, password changed since the", so outside a file named .netrc or
#    _netrc a value of lower-case letters is prose WHEN prose goes on after it: a space and a word that is not a netrc
#    keyword (machine, login, password, account, macdef, default), or a punctuation mark. A netrc entry's password is
#    followed by the line's end or the next keyword. A quoted value counts only when a space or the line's end follows
#    it (code joins "... password " to a variable). Residue: a lower-case-letters password outside a .netrc file
#    followed on its line by a word that is not a netrc keyword.
#    A line that is only "password <lower-case letters>" ("  password required" in a note) is prose outside a .netrc
#    or _netrc file, and a password inside one: a .netrc entry is usually written over several lines, so until the fix
#    round of 2026-12-09 (the review's BUG-2) such a file's lower-case passphrase passed. Residue: outside a file named
#    .netrc or _netrc, an entry split over lines whose password is lower-case letters only.
_NETRC_WORD = r"(?:\"(?:\\.|[^\"\\\n])*\"(?=\s|$)|[^\s\"]\S*)"
NETRC = re.compile(r"(?<!\S)(?:(?:machine|login|account)\s+" + _NETRC_WORD + r"|default)\s+password\s+(?P<val>"
                   + _NETRC_WORD + r")")
NETRC_ALONE = re.compile(r"^\s*password\s+(?![a-z]+\s*$)(?P<val>" + _NETRC_WORD + r")\s*$")
NETRC_ALONE_IN_FILE = re.compile(r"^\s*password\s+(?P<val>" + _NETRC_WORD + r")\s*$")
NETRC_FILE = re.compile(r"(?:^|/)[._]netrc$", re.I)
LOWER_WORD = re.compile(r"^[a-z]+$")
NETRC_PROSE_AFTER = re.compile(r"[,;:.!?)]| +(?!(?:machine|login|password|account|macdef|default)\b)[A-Za-z]")
#  * flag: --<secret name> and its value, after a space or an =, the filter's _FLAG with this gate's secret words
#    (a name's - read as _). Its value is one quoted string, or one unquoted run with no quote, space, paren, comma,
#    bracket or shell operator (a run into code is not a value). Each exemption is keyed to the false positive of the
#    12-09 measurement it clears (with the residue it leaves):
#    - a function word of the sentence the flag sits in ("--email/--password to cover", "--password-file is a JSON
#      file"), or a word naming the flag itself ("a --password flag"): FLAG_PROSE_WORDS only. Residue: a password
#      that is literally one of those words.
#    - digits after a flag whose name ends in a count word (`complete --agent x --tokens 450000`, --max-tokens 4096):
#      COUNT_WORDS. An all-digit value after any other secret-named flag is refused. Residue: an all-digit secret
#      after a flag whose name ends in a count word.
#    - a path or a file name (--password-file creds.json, --token TOKEN.json, --password-file /etc/app/pw): a value
#      that opens like a path or is one file name with a file extension (FLAG_PATH), not any value holding slashes,
#      which a base64 token does. Residue: a secret that opens with / ~/ ./ or a drive, or that ends in one of those
#      extensions.
#    - code between two literals ("--password " + pw + " --host"): a quoted value that opens with a joining operator,
#      after optional spaces (FLAG_CODE). Residue: a quoted secret that opens so.
#    - MySQL's prompting form (`mysql -u root --password mydatabase`: "there must be no space between --password=
#      or -p and the password", the page above): a value after a space, only when a MySQL or MariaDB client is the
#      COMMAND of the flag's segment (in_mysql_command; MYSQL_COMMAND says what counts). Residue: a value after a space
#      given to another program's secret-named flag written inside a MySQL client's own command segment
#      (`mysql ... --api-key <value>`: the client has no such flag); mysql's own --password word is not a password.
#    - a usage line's metavariable ("complete --agent ID [--tokens N]", fleet_ledger.py): a value of one character.
#      Residue: a password of one character.
#    Residue of the rule: a flag in a list of separate arguments (["tool", "--password", "<value>"]).
#    The name is at most 64 characters (the review's RISK-2, fix round 2026-12-09: an unbounded name class re-read a
#    run of name characters from every -- in it, and `_--a` repeated over 64,002 characters took 22.6 s). Residue: a
#    flag whose name is longer than 64 characters is not read.
FLAG = re.compile(r"(?<![A-Za-z0-9])--(?P<name>[A-Za-z][A-Za-z0-9_\-]{0,63})(?P<sep>\s+|=)"
                  r"(?P<val>\"[^\"\n]*\"|'[^'\n]*'|[^\s\"'`;&|<>(),\\\[\]]+)")
DIGITS = re.compile(r"^\d+$")
FLAG_PROSE_WORDS = frozenset({"a", "an", "and", "are", "as", "at", "be", "by", "for", "from", "if", "in", "into", "is",
                              "it", "not", "of", "on", "or", "the", "then", "to", "was", "were", "with",
                              # a word naming the flag itself (the filter's own case label "a --password flag",
                              # met in all seven filter copies by the 12-09 differential; the leader's list adds
                              # value, field and prompt): "the --password flag", "--token option"
                              "flag", "flags", "option", "options", "argument", "arguments", "parameter", "parameters",
                              "switch", "value", "values", "field", "fields", "prompt", "setting", "settings"})
COUNT_WORDS = frozenset({"tokens", "count", "counts", "limit", "budget", "length", "len", "size", "max", "min", "ttl",
                         "timeout", "retries", "seconds", "secs", "minutes", "hours", "days", "rounds", "bits"})
FLAG_PATH = re.compile(r"^(?:[A-Za-z]:[\\/]|~?/|\.{1,2}/)|^[\w.\-]+\.(?:json|txt|pem|key|crt|p12|pfx|ini|cnf|env"
                       r"|ya?ml|toml|cfg|conf)$", re.I)
FLAG_CODE = re.compile(r"^\s*[.+,|&~%)]")


# MySQL's prompting form is judged by the COMMAND of the flag's segment (the review's BUG-3, fix round 2026-12-09): the
# first word after the line start, | ; & ( or a backtick, past leading spaces, quotes, a shell prompt ($ > #), the
# wrappers sudo, env, exec, time, nohup, command and nice, and NAME=value assignments; a path before the client and .exe
# after it are allowed. Until then a client word ANYWHERE earlier in the segment counted, so `aws rds
# create-db-instance --engine mysql ... --master-user-password <value>`, an instance named prod-mysql-1 and
# `./provision.sh --db mariadb --admin-password <value>` passed. Every part is bounded and each segment is judged once
# per line (cached), so a long line costs one pass (the old reading scanned back from every flag).
MYSQL_COMMAND = re.compile(r"[\s\"'`(\[$>#]{0,64}(?:(?:sudo|env|exec|time|nohup|command|nice)\s+"
                           r"|[A-Za-z_]\w{0,63}=\S{0,255}\s+){0,8}(?:[^\s\"'`/\\]{0,255}[/\\]){0,32}"
                           r"(?i:mysql|mysqldump|mysqladmin|mysqlimport|mysqlcheck|mysqlshow|mysqlslap|mariadb|mariadb-dump)"
                           r"(?i:\.exe)?(?=[\s\"'`)\]]|$)")
_COMMAND_CUT = re.compile(r"[|;&(`]")


@functools.lru_cache(maxsize=8)
def _command_cuts(line: str) -> tuple[int, ...]:
    return tuple(m.start() for m in _COMMAND_CUT.finditer(line))


@functools.lru_cache(maxsize=64)
def _mysql_segment(line: str, start: int) -> bool:
    return bool(MYSQL_COMMAND.match(line, start))


def in_mysql_command(line: str, at: int) -> bool:
    """True when a MySQL or MariaDB client is the command of the segment that holds `at` (the text after the last
    | ; & ( or backtick before it)."""
    cuts = _command_cuts(line)
    k = bisect.bisect_left(cuts, at)
    return _mysql_segment(line, cuts[k - 1] + 1 if k else 0)


def _strip_quotes(v: str) -> str:
    return v[1:-1] if len(v) >= 2 and v[0] in "'\"" and v[-1] == v[0] else v

# --- value-based -----------------------------------------------------------------------
# Tails are length-bounded so a bare prefix in prose ("a sq0csp- secret, 50 chars") does
# NOT match. Without the bound the gate fires on its own documentation.
# Since 2026-12-07 (TIER2 L49) every vendor prefix the output filter knows (secret_filter.py
# _PREFIXES) has an entry here: the two had no shared table and
# the gate lacked nvapi-, r8_, github_pat_ and a Discord bot token that the filter masked. The
# parity check in ecosystem-pulse/history_keyscan.py --selftest plants the filter's own samples
# here and fails on a filter shape this list does not catch; a shape left out on purpose is named
# there with its reason (the public ones: Square's sq0idp- application id, Stripe's pk_ key).
# Two keep a vendor's real length where the filter masks shorter runs (GitHub classic tokens are
# 36 characters after the prefix, an sk- key 30 and more): the first old-against-new run found
# the shorter runs only in tests' made-up tokens.
# The two EAA shapes keep the history rule's edges (TIER2 L309, 2026-12-09; gitleaks-fleet.toml says why and cites
# the pages): a base64 run holds EAA and twenty letters by chance after a + or a /, which \b accepts, so a committed
# data:image/png;base64 URI was the same false positive here as in history. Not after a letter, digit, _, + or /,
# and not followed by a letter, digit, + / or = (nor _ or - for Square's class, which reads them): a strict subset of
# the \b form. Residue: a real token written directly after a + or /, or directly before a + / or =.
_EAA_BEFORE = r"(?<![A-Za-z0-9_+/])"
UNIVERSAL = [
    ("square production app secret", re.compile(r"\bsq0csp-[A-Za-z0-9_\-]{20,}")),
    ("square sandbox app secret",    re.compile(r"\bsq0csb-[A-Za-z0-9_\-]{20,}")),
    ("square access token",          re.compile(r"(?:" + _EAA_BEFORE + r"EAAA[A-Za-z0-9_\-]{25,}(?![A-Za-z0-9_\-+/=])"
                                                r"|\bsq0atp-[A-Za-z0-9_\-]{20,})")),
    ("AWS access key id",            re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b")),
    ("PEM private key",              re.compile(r"-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----")),
    ("Stripe key",                   re.compile(r"\b[rs]k_(?:live|test)_[0-9a-zA-Z]{16,}\b")),
    ("GitHub token",                 re.compile(r"\bgh[posru]_[0-9A-Za-z]{30,}\b")),
    ("GitHub fine-grained token",    re.compile(r"\bgithub_pat_[A-Za-z0-9_]{20,}")),
    ("GitLab token",                 re.compile(r"\bglpat-[A-Za-z0-9_\-]{20,}")),
    ("Slack token",                  re.compile(r"\bxox[abposr]-[0-9A-Za-z-]{10,}\b")),
    ("Google API key",               re.compile(r"\bAIza[0-9A-Za-z_\-]{35}\b")),
    ("Google OAuth access token",    re.compile(r"\bya29\.[0-9A-Za-z_\-]{20,}")),
    ("Meta access token",            re.compile(_EAA_BEFORE + r"EAA[A-Za-z0-9]{20,}(?![A-Za-z0-9+/=])")),
    ("Brevo key",                    re.compile(r"\bx(?:key|smtp)sib-[A-Za-z0-9\-]{20,}")),
    ("SendGrid key",                 re.compile(r"\bSG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}")),
    ("NVIDIA key",                   re.compile(r"\bnvapi-[A-Za-z0-9_\-]{20,}")),
    # Two forms (phase 2, 2026-12-07): the one this list always had, and r8_ plus exactly 37 of letters,
    # digits, - and _ with nothing of that class after it. Replicate's page: "They are 40-character strings
    # that always start with r8_" (https://replicate.com/docs/topics/security/api-tokens, read 2026-12-07);
    # trufflehog's detector reads 37 of [A-Za-z0-9_-] after the prefix
    # (https://raw.githubusercontent.com/trufflesecurity/trufflehog/main/pkg/detectors/replicate/replicate.go).
    # No source read says a real token holds - or _, and none says it cannot.
    ("Replicate token",              re.compile(r"\br8_(?:[A-Za-z0-9]{20,}|[A-Za-z0-9_\-]{37}(?![A-Za-z0-9_\-]))")),
    ("Hugging Face token",           re.compile(r"\bhf_[A-Za-z0-9]{20,}")),
    ("npm token",                    re.compile(r"\bnpm_[A-Za-z0-9]{30,}")),
    # First part 23 to 28 characters: the base64 of a 17-digit id is 23 unpadded (phase 2, 2026-12-07; the
    # filter's {23,27} after the first letter missed it). No vendor page read states the token's structure.
    ("Discord bot token",            re.compile(r"\b[MNO][A-Za-z\d_\-]{22,27}\.[A-Za-z\d_\-]{6}\.[A-Za-z\d_\-]{27,}")),
    ("JSON web token",               re.compile(r"\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}")),
    ("openai/anthropic key",         re.compile(r"\bsk-[A-Za-z0-9_\-]{30,}")),
    ("bcrypt hash",                  re.compile(r"\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}")),
    ("bitwarden session",            re.compile(r"BW_SESSION\s*=\s*[\"']?[A-Za-z0-9+/=]{40,}")),
    # Cloudflare's prefixed formats: a prefix, 40 characters and an 8-character checksum.
    # cfk_ Global API Key, cfut_ user token, cfat_ account token, cfast_ Access service
    # token secret. Added 2026-11-22: a cfut_ token able to edit DNS sat in a memory note
    # as "**API token:** `...`" (prose, so no name rule saw it) and was committed nightly
    # for three months because this list had no Cloudflare shape.
    #   https://developers.cloudflare.com/fundamentals/api/get-started/token-formats/ (read 2026-11-22)
    ("Cloudflare API credential",    re.compile(r"\bcf(?:k|ut|at|ast)_[A-Za-z0-9]{40}[0-9a-f]{8}\b")),
]

# The Discord shape alone reads ordinary code (three dotted identifiers of the right lengths: a
# 26-letter name, a six-letter method, a 30-letter name). The first part of a real bot token is the
# base64 of the bot's numeric id (a snowflake, 17 to 20 digits), so a match counts only when that part
# decodes to one (fix round, 2026-12-07). The history rule in gitleaks-fleet.toml cannot decode and
# keeps the looser shape.
def _discord_id_part(m: re.Match) -> bool:
    import base64
    first = m.group(0).split(".", 1)[0]
    try:
        raw = base64.urlsafe_b64decode(first + "=" * (-len(first) % 4))
    except Exception:
        return False
    return raw.isdigit() and 17 <= len(raw) <= 20


VALIDATE = {"Discord bot token": _discord_id_part}

PUBLIC = [
    ("square application id (public client_id)", re.compile(r"\bsq0idp-[A-Za-z0-9_\-]{18,}")),
    ("square sandbox app id (public)",           re.compile(r"\bsandbox-sq0idb-[A-Za-z0-9_\-]{18,}")),
    # Stripe's publishable key ships in every checkout page's JavaScript by design.
    ("Stripe publishable key (public)",          re.compile(r"\bpk_(?:live|test)_[0-9a-zA-Z]{16,}")),
]

# curl's user flag with a password after the colon. Since the fix round (2026-12-07) on EVERY line,
# in every spelling curl itself accepts: -u USER:PASS, glued -uUSER:PASS, bundled with other short
# flags (-su, -sSu), --user USER:PASS, --user=USER:PASS, and the proxy-user flag (-U, --proxy-user).
# Until then it read only lines that named curl and only `-u`/`--user` with a space, so a continuation
# line or a client held in a variable passed, both of which the output filter's _CURL_USER masks; this
# rule refuses everything that one masks and more (the filter itself lacks the bundled, glued, = and
# proxy spellings: reported, not edited here). The value is judged with the placeholder exemptions
# ($VAR, your-..., <...>), so `curl -u "$U:$P"` passes. Up to six flag letters before the u or U
# (bounded, so a long run of letters cannot make the rule quadratic). Residue: a user and password
# held in a list of separate arguments (["curl", "-u", "user:pass"]).
#   A value that is only the generic word for the thing (`curl -u user:password` in prose, the
#   filter's own docstring and sample keys) names the shape, it is not one. Residue: a real
#   password that is literally one of those words.
CURL_WORD = re.compile(r"^(?:pass(?:word|wd)?|pwd|pw|secret|token|api[_-]?key|key|value)[).,;:`]*$", re.I)
#   Narrowed after the differential over every tracked fleet file (fix round, 2026-12-07): reading every
#   line refused 418 lines and none was a credential (date -u +%Y-%m-%dT%H:%M:%SZ in 13 shell scripts,
#   python -u "C:\...", -juce::jmin in C++, regex text, and ASCII-armoured streams in tracked PDFs). So:
#   the flag starts the line or follows whitespace, a quote, =, (, [, a comma or a backtick; the user is
#   letters, digits and _ . @ $ - { } only; the value holds no control or undecodable character; a
#   glued flag (-uUSER:PASS, -suUSER:PASS) is read only on a line that names curl; and a one-letter user
#   before a backslash or slash is a drive path. Residue: a user holding any other character (which is
#   what a date format is; the filter's rule masks it), and the glued spelling on a line that does not
#   say curl.
# The word curl inside the output filter's own mask tag (<redacted:curl-password>) does not make a line a curl line
# (executor F's check of 12-09: a line already filtered once read as naming curl, so a glued -u<word>:<word> on it
# was refused; F fixed the same in the filter).
CURL_LINE = re.compile(r"(?<!redacted:)\bcurl\b", re.I)
CURL_USER = re.compile(r"""(?:^|(?<=[\s"'=(\[,`]))(?:-[A-Za-z]{0,6}[uU](\s*)|--(?:proxy-)?user(?:\s+|=))"""
                       r"""['"]?([A-Za-z0-9_.@$\-{}]+):([^\s'"\x00-\x1f\x7f\ufffd]+)""")

# TIER2 L375 (2026-12-11): the positional PDO and mysqli password argument. The L310 sweep found the band's old
# database password in 44 files and the name rules above read it in 22: in `new PDO($dsn, 'user', '<value>')` the
# password is the THIRD argument and carries no name for a name rule to match (~/.claude/fleet/keyscan-2026-12-10/
# l297_shapes.py: `$testPdo = new PDO($testDsn, '<s>', '<V>', $basicOptions);`). This rule reads that position in
# PDO's constructor (dsn, username, password: https://www.php.net/manual/en/pdo.construct.php) and in mysqli's
# constructor and mysqli_connect (hostname, username, password: https://www.php.net/manual/en/mysqli.construct.php),
# both read 2026-12-11. The first two arguments may be anything without a bare comma (a quoted string, a variable,
# a constant, a concatenation, one call). The third is read only when a quoted literal is the WHOLE argument: a
# variable ($pass), a call (getenv('DB_PASS')), a constant (DB_PASS) and a concatenation ('pre' . $x) are code, not a
# value, and an empty string is a local root login. The value is judged by family_value_ok (a placeholder, the
# generic word, a filler). In every file, tests and prose included: a literal in that position is the exact shape of
# a real password wherever it stands. Residue: a named argument (password: '...'), mysqli_real_connect and
# ->real_connect (other positions), a call nested two deep in the first two arguments, and an argument list broken
# over lines. The bare shapes the sweep also found (a quoted list entry, a Markdown credentials line, an echo) stay
# out on purpose: no name and no call to anchor them, so no rule without noise.
_POS_ARG = r"""(?:'(?:[^'\\\n]|\\.)*'|"(?:[^"\\\n]|\\.)*"|\([^()\n]*\)|[^,()'"\n])*"""
POSITIONAL_DB = re.compile(r"""(?:(?i:\bnew)[ \t]+\\?(?i:PDO|mysqli)|(?<![\w$>:])(?i:mysqli_connect))[ \t]*\("""
                           + _POS_ARG + "," + _POS_ARG + r""",[ \t]*(?P<q>['"])(?P<val>(?:(?!(?P=q))[^\\\n]|\\.)*)"""
                           r"""(?P=q)[ \t]*[,)]""")
# Code in another language that BUILDS such a line is not one: in Python, "new PDO($dsn, 'u', '" + pw + "')" puts
# `" + pw + "` in the third position. A value holding the other quote beside a joining operator (. or +) is that
# (this file's own fixtures were the first eight hits: five open with `" +`, three hold `\" +` or `" + _J(` later).
# A value that holds a quote with no operator beside it is still read (selftest). Residue: a real password holding
# a quote right beside a . or a +.
POSITIONAL_CODE_JOIN = re.compile(r"""["'][ \t]*[.+]|[.+][ \t]*["']""")

# A generic "long high-entropy string" rule was tried here and REMOVED 2026-08-12.
# Measured on real trees it fired almost exclusively on composer.lock hashes and minified
# JS — standard artifacts, on every commit. By this file's own standard ("a gate that
# cries wolf gets bypassed, and then it is not a gate") that rule costs more than it
# catches: anything it would have found with a recognisable format is already covered by
# UNIVERSAL, and anything without one is covered by the NAME-based rules. Neither source
# scanner had it. Do not reintroduce it without a precision measurement on these repos.


# A finding prints the NAME, and a long wrapped line (a base64 blob in an env file holding "pwd"
# somewhere) can make a "name" out of secret text: 31 planted letters were printed (fix round,
# 2026-12-07). The longest secret-word name followed by = or : in the tracked text of every fleet
# checkout is 29 characters (4,366 names, measured 2026-12-07), so a longer one is printed as its
# length only.
NAME_MAX = 30


def show_name(name: str) -> str:
    return name if len(name) <= NAME_MAX else f"a name of {len(name)} chars"


def redact(v: str) -> str:
    """The length, never a character (TIER2 L49, 2026-12-07). It printed the first two characters
    until then: two characters of a short password, in terminal scrollback and every hook log."""
    return f"value hidden ({len(v.strip())} chars)"


def scan(path: str, text: str) -> tuple[list[str], list[str]]:
    """Return (secret findings, public-identifier notes). Values always redacted."""
    secrets: list[str] = []
    publics: list[str] = []
    is_php = path.lower().endswith(".php")
    is_env = bool(re.search(r"(?:^|/)\.env|\.(?:env|sh|bash|ini|cfg|conf|config)$", path, re.I))

    for i, line in enumerate(text.splitlines(), 1):
        rules = list(PHP_RULES) if is_php else []
        if is_env:
            rules.append(ENV_RULE)
        rules.append(CODE_RULE)
        rules.extend(L291_RULES)
        seen = set()
        # Every name rule's name holds a secret word, so a line with none cannot match one: skipped at once (the name
        # rules grew from three to nine with L291, 2026-12-09; most lines of most files hold no secret word).
        named_line = SECRET_WORD.search(line) is not None
        for label, rx in (rules if named_line else ()):
            for m in rx.finditer(line):
                name, val = m.group(1), m.group(2)
                shellish = label in ("env assign", "shell declaration")
                if not names_a_secret(name):
                    continue
                if not val or PLACEHOLDER.search(val.strip()) or is_lint_marker(val):
                    continue
                if BCRYPT_VALUE.match(val.strip()):          # the bcrypt shape judges a hash (UNIVERSAL)
                    continue
                if SHORT_DIGITS.match(val.strip()):
                    continue
                if (shellish and SHELL_PATH.search(path) and ARRAY_ASSIGN.match(line, m.end(1))
                        and array_of_words(line[m.end(1) + 2:])):
                    continue
                if (label in ("code assign", "typed assign", "quoted key")
                        and inside_literal(line, m.start(1), line[m.start(2) - 1], val)):
                    continue
                if name.lower() == "credentials" and FETCH_CREDENTIALS.match(val):
                    continue
                # A quoted type union after the ANNOTATION colon on a def line (the colon was not
                # checked until the fix round, 2026-12-07, so a default value of two words joined by
                # a pipe, NAME="<word>|<word>", passed). Residue: a secret written as two or more
                # identifiers joined by pipes, quoted after a colon on a def line.
                if (label == "code assign" and DEF_LINE.match(line) and ":" in line[m.end(1):m.start(2)]
                        and PY_ANNOTATION.match(val)):
                    continue
                # A name the old upper-case rule never read (lower or mixed case), in a test file or in
                # prose (a note, a TIER2 line): test files carry made-up values under such names by the
                # dozen (secret = "...", api_key="..." in fifteen fleet test files) and notes put a quoted
                # sentence after a secret word and a colon. Upper-case names there are judged as before,
                # and vendor shapes and the place families always. Since TIER2 L292 (2026-12-09) a test
                # file is a test-NAMED file (TEST_FILE) inside a tests/, fixtures/, seeds/ or __tests__/
                # folder of its OWN repository: `path` is repository-relative (the hook's staged paths
                # are; main() makes a --path, named or --stdin path so by the nearest folder above it
                # holding a .git entry), so a folder above the repository root never counts. Until then
                # any file under such a folder was exempt (158 tracked fleet files that day that are not
                # test-named: helpers, harnesses, fixture data, seeders), and a --path audit started above
                # a tests/ folder exempted everything under it. Residue: a real secret with no vendor shape
                # under a lower- or mixed-case name in one of the 1,064 test-named files inside a test
                # folder (counted with test_file() itself over every tracked fleet file, 2026-12-09), or in
                # a .md/.txt/.rst file. The folder name is anchored at a path segment (selftest:
                # src/contest/test_app.py is read).
                if name != name.upper() and (test_file(path) or PROSE_PATH.search(path)):
                    continue
                # An unquoted shell value shaped like a call is another language's code inside a shell
                # file (a Python heredoc: token=str(os.getpid())+uuid4().hex). Only in .sh/.bash files;
                # a .env file may hold a password with a parenthesis and is judged as before. Narrowed
                # in the fix round (2026-12-07): it took ANY unquoted paren and said "Residue: none in
                # valid shell", which was false (bash accepts a backslash-escaped paren in an unquoted
                # value, and a heredoc body is not shell at all). Now only the call shape: an
                # identifier, an opening paren, a closing paren later. Residue: a secret that itself
                # starts with letters and an opening paren and holds a closing paren later.
                if (shellish and SHELL_PATH.search(path) and line[m.start(2) - 1] not in "'\""
                        and CALL_SHAPE.match(val)):
                    continue
                if NAMES_A_THING.search(name) or NAMES_A_THING_CAMEL.search(name) or NAMES_A_STATE.search(name):
                    continue
                if echoes_own_name(name, val) or NAMES_A_VARIABLE.match(val.strip()):
                    continue
                # A path is not a secret (PRIVATE_KEY_PATH = "~/.ssh/id_rsa"). The L291 forms take it as the code
                # rule always has; env assign keeps its old reading (a path there was refused, and still is).
                if label in ("code assign", "shell declaration", "typed assign", "quoted key", "SetEnv") and IS_PATH.search(val):
                    continue
                if (name, val) in seen:
                    continue
                seen.add((name, val))
                # No "NAME = " in the finding: the output filter reads that as an assignment and
                # masks the rest of the line, length included.
                secrets.append(f"{path}:{i}: {label} {show_name(name)}, {redact(val)}")

        if MYSQL_LINE.search(line):
            told = set()
            for m in MYSQL_PFLAG.finditer(line):
                val = m.group(1)
                if not PLACEHOLDER.search(val):
                    told.add(m.start(1))
                    secrets.append(f"{path}:{i}: mysql -p flag, {redact(val)}")
            for m in MYSQL_CMD.finditer(line):                 # inside the client's own command, three and more
                g = next(k for k in (1, 2, 3) if m.group(k) is not None)
                val = m.group(g)
                if m.start(g) not in told and not family_value_ok(val):
                    secrets.append(f"{path}:{i}: mysql -p flag, {redact(val)}")

        for m in CURL_USER.finditer(line):
            glued, user, val = m.group(1) == "", m.group(2), m.group(3)
            if glued and not CURL_LINE.search(line):      # -uUSER:PASS, -suUSER:PASS: a line that names curl
                continue
            if len(user) == 1 and val[:1] in "\\/":        # -u "C:\path": a drive letter, not a user
                continue
            if not PLACEHOLDER.search(val) and not CURL_WORD.match(val):
                secrets.append(f"{path}:{i}: curl -u with a password, {redact(val)}")

        for m in POSITIONAL_DB.finditer(line):                 # TIER2 L375: new PDO($dsn, 'user', '<value>')
            if not family_value_ok(m.group("val")) and not POSITIONAL_CODE_JOIN.search(m.group("val")):
                secrets.append(f"{path}:{i}: positional PDO/mysqli password, {redact(m.group('val'))}")

        # TIER2 L290 (2026-12-09): the families the output filter masks by where a value sits (rules above).
        for m in URL_PASSWORD.finditer(line):
            if not family_value_ok(m.group("val")):
                secrets.append(f"{path}:{i}: password in a URL, {redact(m.group('val'))}")
        for m in WEBHOOK_URL.finditer(line):
            if not family_value_ok(m.group("val")):
                secrets.append(f"{path}:{i}: Discord webhook token, {redact(m.group('val'))}")
        for m in BEARER.finditer(line):
            if not (family_value_ok(m.group("val")) or (PROSE_WORDS.match(m.group("val")) and prose_follows(line, m))):
                secrets.append(f"{path}:{i}: bearer token, {redact(m.group('val'))}")
        for m in BASIC_AUTH.finditer(line):
            if basic_credential(m.group("val")) and not family_value_ok(m.group("val")):
                secrets.append(f"{path}:{i}: basic auth credentials, {redact(m.group('val'))}")
        for rx in (NETRC, NETRC_ALONE_IN_FILE if NETRC_FILE.search(path) else NETRC_ALONE):
            for m in rx.finditer(line):
                val = _strip_quotes(m.group("val"))
                if family_value_ok(val) or (LOWER_WORD.match(val) and not NETRC_FILE.search(path)
                                            and NETRC_PROSE_AFTER.match(line, m.end())):
                    continue
                secrets.append(f"{path}:{i}: netrc password, {redact(val)}")
        for m in FLAG.finditer(line):
            name, sep, raw = m.group("name"), m.group("sep"), m.group("val")
            nm = name.replace("-", "_")
            if not names_a_secret(nm) or NAMES_A_THING.search(nm) or NAMES_A_STATE.search(nm):
                continue
            val = _strip_quotes(raw)
            if raw[:1] in "'\"" and FLAG_CODE.match(val):
                continue                                  # "--password " + pw: code between two literals
            last = re.split(r"[-_]", name.lower())[-1]
            if (len(val) < 2 or family_value_ok(val) or val in FLAG_PROSE_WORDS
                    or (DIGITS.match(val) and last in COUNT_WORDS) or FLAG_PATH.search(val)
                    or (sep != "=" and in_mysql_command(line, m.start())) or any(v == val for _, v in seen)):
                continue
            secrets.append(f"{path}:{i}: password flag --{show_name(name)}, {redact(val)}")

        for label, rx in UNIVERSAL:
            valid = VALIDATE.get(label)
            if (any(valid(m) for m in rx.finditer(line)) if valid else rx.search(line)):
                if label in HASH_ONLY and FIXTURE_PATH.search(path):
                    continue
                secrets.append(f"{path}:{i}: {label} (redacted)")
        for label, rx in PUBLIC:
            if rx.search(line):
                publics.append(f"{path}:{i}: {label}")
    return secrets, publics


# --- selftest ---------------------------------------------------------------------------
# Positives are ASSEMBLED AT RUNTIME from harmless fragments so no complete credential
# literal exists in this file. Written the obvious way, the scanner flags its own fixtures
# and refuses every commit that touches it — and the fix is NOT a path exemption, which
# would be the one place in the repo a real secret could hide from the gate.
_J = "".join


def _b64(s: str) -> str:
    import base64
    return base64.b64encode(s.encode()).decode()


# The L291 cases' names and value, joined from pieces (upper, lower and camel case; a plain 12-character value).
_NU, _NL, _NC = _J(["DB_PASS", "WORD"]), _J(["db_pass", "word"]), _J(["dbPass", "word"])
_V12 = _J(["Hq7mZ2", "kP9wx4"])
# The fix round's (2026-12-09): a nine-character value (the quoted-key floor is eight) and sixteen lower-case letters.
_V9, _LOW16 = _J(["Hq7m", "Z2kP9"]), _J(["kqzvwmxt", "rplhgnbd"])


FIXTURES = [
    # (name, path, body, expect_hit)
    ("provider token",   "a.py",   "client_secret = '" + _J(["sq0", "csp-"]) + "A1b2C3d4E5f6G7h8I9j0K1l2M3n4'", True),
    ("github token",     "a.sh",   "GH=" + _J(["gh", "p_"]) + "b" * 36, True),
    ("aws key",          "a.txt",  _J(["AK", "IA"]) + "IOSFODNN7EXAMPLE", True),
    ("pem key",          "a.txt",  "-----BEGIN " + _J(["OPENSSH PRIVATE", " KEY"]) + "-----", True),
    # The shape that leaked on 2026-11-22: a Cloudflare token in PROSE, in a memory note.
    ("cloudflare in prose", "memory/note.md", "**API token:** `" + _J(["cf", "ut_"]) + "A1b2C3d4E5" * 4 + "0a1b2c3d` (in the vault)", True),
    ("cloudflare account token", "a.json", '{"t": "' + _J(["cf", "at_"]) + "Z9y8X7w6V5" * 4 + '1b2c3d4e"}', True),
    ("cloudflare prefix in prose", "a.md", "New tokens start with `cfut_`, then 40 characters and a checksum.", False),
    ("cloudflare short tail", "a.md", "cfut_tooShortToBeAToken123", False),
    # Name-based positives are assembled too — a plain literal here makes the scanner
    # flag its own fixtures and refuse every commit that touches this file.
    ("named password",   "a.py",   _J(["DB_PASS", "WORD"]) + ' = "' + _J(["hunter2", "islongenough"]) + '"', True),
    ("php define",       "a.php",  "define('" + _J(["DB_", "PASS"]) + "', '" + _J(["realvalue", "12345"]) + "');", True),
    ("php putenv",       "a.php",  "putenv('" + _J(["API_", "TOKEN"]) + "=" + _J(["realvalue", "12345"]) + "');", True),
    ("env assign",       ".env",   _J(["DB_PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]), True),
    ("mysql -p flag",    "a.sh",   "mysql -u root -p" + _J(["hunter2", "islong"]) + " db", True),
    # negatives — each is a real shape from this fleet that must NOT block a commit
    ("prose mention",    "a.md",   "It holds a `sq0csp-` production secret, 50 chars, sha 6962ea07.", False),
    ("placeholder",      "a.py",   'password = "your-password-here"', False),
    ("lint marker",      "a.py",   'IGNORE_TOKEN = "brand-lint:ignore"', False),
    ("user:password",    "a.py",   'IGNORE_TOKEN = "' + _J(["admin:Hq7m", "Z2kP9w"]) + '"', True),
    ("upper case after colon", "a.py", 'IGNORE_TOKEN = "' + _J(["admin:Hqzm", "ZkPwxy7"]) + '"', True),
    ("digits after colon", "a.py",'IGNORE_TOKEN = "' + _J(["admin:hq7m", "z2kp9w"]) + '"', True),
    ("names a thing",    "a.php", """define('TOKEN_NAME', 'csrf_token');""", False),
    ("test fixture val", "a.php",  "putenv('" + _J(["SQUARE_APP", "_SECRET"]) + "=sq0csp-test-secret');", False),
    ("bcrypt in seed",   "database/seed.sql", _J(["$2y", "$10$"]) + "a" * 53, False),
    # ...but the SAME hash in ordinary application code must still block.
    ("bcrypt in app",    "core/Auth.php",     _J(["$2y", "$10$"]) + "a" * 53, True),
    ("env var deref",    "a.py",   'password = "$BW_PASSWORD"', False),
    ("getenv ref",       "a.php",  """define('DB_PASS', getenv('DB_PASS'));""", False),
    ("key PATH not key", "a.py",   'PRIVATE_KEY_PATH = "~/.ssh/id_rsa_automation"', False),
    # Template and example files are scanned (L49): a real value there is refused, a placeholder is not.
    ("example, real",    ".env.example", _J(["DB_PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]), True),
    ("template, real",   ".env.template", _J(["DB_PASS", "WORD"]) + "=" + _J(["Hq7mZ2", "#kP9w!x4"]), True),
    ("example php, real", "config.example.php", "define('" + _J(["DB_", "PASS"]) + "', '" + _J(["realvalue", "12345"]) + "');", True),
    ("example, token",   ".env.example", "FOO=" + _J(["gh", "p_"]) + "b" * 36, True),
    ("sample, pem",      "key.sample", "-----BEGIN " + _J(["RSA PRIVATE", " KEY"]) + "-----", True),
    ("example, placeholder", ".env.example", _J(["DB_PASS", "WORD"]) + "=your-password-here", False),
    ("example, empty",   ".env.example", _J(["DB_PASS", "WORD"]) + "=", False),
    ("example, changeme", "config.example.php", "define('" + _J(["DB_", "PASS"]) + "', 'changeme');", False),
    ("mysql --platform", "a.sh",   "docker run --platform linux/amd64 mysql:8", False),
    ("public clientid",  "a.py",   "client_id = 'sq0idp-HJIx7E5OcNjh9Fy22Y3VSg'", False),
    ("plain code",       "a.py",   "def deploy(host, key):\n    return run(['ssh', host])", False),
    # Status-enum constants — the value IS the constant's own name, lowercased.
    # The name matches SECRET_NAME (…CREDENTIAL…, …AUTH_KEY…), so these blocked
    # every commit touching the Gemini backend on 2026-09-01. A real credential
    # is never equal to a suffix of its own variable name.
    ("status enum",      "a.py",   _J(["GEMINI_NO_CRE", "DENTIALS"]) + ' = "'
                                   + _J(["no_cre", "dentials"]) + '"', False),
    ("status enum 2",    "a.py",   _J(["CREDIT_AUTH", "_ERROR"]) + ' = "'
                                   + _J(["auth", "_error"]) + '"', False),
    # ...but a REAL value under one of those same names must STILL block. Without
    # this case the rule above could quietly degrade into "any constant whose name
    # contains CREDENTIAL is exempt", which is a blind spot, not an allowlist.
    ("enum-named real",  "a.py",   _J(["GEMINI_NO_CRE", "DENTIALS"]) + ' = "'
                                   + _J(["AIzaSyC8n4Kd93mQzR", "0vLpXw7bTfHy2Ee1Uu5Ii"]) + '"', True),
    # A value that NAMES a credential variable is a reference to one (2026-10-01).
    ("names a variable", "a.py",   _J(["TOKEN", "_KEY"]) + ' = "' + _J(["FB_PAGE", "_TOKEN"]) + '"', False),
    ("names a var, md",  "notes.md", "refused on `" + _J(["TOKEN", "_KEY"]) + ' = "' + _J(["IG_PAGE", "_TOKEN"]) + '"` (a name)', False),
    # ...and the same constant holding anything else must still block: a real token, an
    # all-capitals password with no credential word at its end, capitals that end in digits.
    ("var-named real",   "a.py",   _J(["TOKEN", "_KEY"]) + ' = "' + _J(["EAAGm0PX4ZCps", "BAZb8k2LqT9wYxN"]) + '"', True),
    ("caps password",    "a.py",   _J(["DB_PASS", "WORD"]) + ' = "' + _J(["HUNTERTWO", "ISLONG"]) + '"', True),
    ("caps, digit tail", "a.py",   _J(["API_SE", "CRET"]) + ' = "' + _J(["A1B2_C3D4", "_KEY9"]) + '"', True),
    # --- TIER2 L49 (2026-12-07): names in either case, a secret word anywhere in the name ---
    ("lower php var",    "c.php",  "<?php $" + _J(["pass", "word"]) + " = '" + _J(["Hq7mZ2", "#kP9w!x4"]) + "';", True),
    ("lower snake, code", "a.py",  _J(["db_pass", "word"]) + ' = "' + _J(["hunter2", "islongenough"]) + '"', True),
    ("lower name, env",  ".env",   _J(["db_pass", "word"]) + "=" + _J(["realvalue", "12345"]), True),
    ("glued upper, env", ".env",   _J(["SMTP", "PASS"]) + "=" + _J(["realvalue", "12345"]), True),
    ("glued api key",    "a.py",   _J(["OPENAI", "APIKEY"]) + ' = "' + _J(["realvalue", "12345"]) + '"', True),
    ("camel name",       "a.js",   "const db" + _J(["Pass", "word"]) + ' = "' + _J(["hunter2", "islongenough"]) + '";', True),
    # ...but not inside a listed English word (the L49 line's BRANDING_PASSED=0)
    ("word PASSED",      "b.sh",   "BRANDING_" + "PASSED=yes", False),
    ("word BYPASS",      "b.sh",   "BY" + "PASS_CACHE=yes", False),
    ("word COMPASS",     "b.sh",   "COM" + "PASS_HEADING=north", False),
    ("PASSED + secret",  ".env",   "CHECKS_PASSED_" + _J(["PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]), True),
    ("BY + PASSWORD",    ".env",   "BY" + _J(["PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]), True),
    # --- values that are not values ---
    ("line FP: PASSED=0", "brand.sh", "BRANDING_" + "PASSED=0", False),
    ("three digits",     "b.sh",   _J(["TOKEN", "_RETRIES"]) + "=3", False),
    ("four digits",      ".env",   _J(["DB_PASS", "WORD"]) + "=4096", True),
    ("eight digits",     ".env",   _J(["DB_PASS", "WORD"]) + "=" + _J(["3847", "5610"]), True),
    ("quoted ten digits", "a.py",  _J(["DB_PASS", "WORD"]) + ' = "' + _J(["38475", "61029"]) + '"', True),
    ("line FP: array",   "arr.sh", _J(["PASS", "_LIST"]) + "=(alpha beta gamma)", False),
    # Seven characters, under the code rule's eight, so only the env rule can refuse it: the case
    # that proves the array rule is not widened to a quoted value opening with a paren.
    ("quoted paren value", ".env", _J(["DB_PASS", "WORD"]) + '="(' + _J(["Zq7", "wk"]) + ')"', True),
    ("array of paths",   "arr.sh", _J(["TOKEN", "_FILES"]) + '=("$HOME/.a" "$HOME/.b")', False),
    ("array of one word", "arr.sh", _J(["TOKEN", "_TYPES"]) + "=(bearer)", False),
    ("array of flags",   "s.sh",   _J(["pa", "ss"]) + '=(--name "$name")', False),
    ("array, comment",   "arr.sh",_J(["PASS", "_LIST"]) + "=(alpha beta) # (see the notes)", False),
    # ...and the edges: a paren value outside a shell file, an array element that is not a plain word
    # (bare or quoted), a quoted value of letters only that opens with a paren (not an array in bash).
    (".env paren value", ".env",   _J(["DB_PASS", "WORD"]) + "=(" + _J(["Hq7mZ2", "kP9wx4"]), True),
    (".ini paren value", "app.ini", _J(["DB_PASS", "WORD"]) + " = (" + _J(["Hq7mZ2", "kP9wx4"]) + ")", True),
    ("array, one secret", "arr.sh", _J(["API_", "KEYS"]) + "=(alpha " + _J(["Hq7mZ2", "kP9wx4"]) + " gamma)", True),
    ("array, quoted secret", "arr.sh", _J(["API_", "KEYS"]) + '=(alpha "' + _J(["Hq7mZ2", "kP9wx4"]) + '")', True),
    # Five letters, so "(" + value + ")" is seven characters: under the code rule's eight, so only the env
    # rule can refuse it (with ten, the code rule refused it and a widened array rule went unnoticed).
    ("quoted paren, .sh", "arr.sh", _J(["DB_PASS", "WORD"]) + '="(' + _J(["Hqz", "wk"]) + ')"', True),
    ("array, vendor",    "arr.sh",_J(["TOKEN", "_LIST"]) + "=(alpha " + _J(["gh", "p_"]) + "b" * 36 + " gamma)", True),
    ("command subst",    "a.sh",   _J(["DB_PASS", "WORD"]) + "=$(cat /run/x)", False),
    ("line FP: concat",  "w.php",  '$line = "' + _J(["DB_", "PASS"]) + '=" . $pass . "\\n";', False),
    ("concat look-alike", "w.php", "$" + _J(["db_", "pass"]) + ' = ". ' + _J(["realvalue", "12345"]) + ' .";', True),
    # --- shapes the first old-against-new run met in fleet files, each with its look-alike ---
    ("shell counter",    "a.sh",   _J(["pa", "ss"]) + "=0; fail_n=0", False),
    ("digits then ;",    ".env",   _J(["DB_PASS", "WORD"]) + "=4096;", True),
    ("name in literal, js", "a.js", 'body: "csrf_' + _J(["tok", "en"]) + '=" + encodeURIComponent(page) + "&chapter=1"', False),
    ("two literals before", "a.php", "$x = 'a'; $" + _J(["db_", "pass"]) + " = '" + _J(["realvalue", "12345"]) + "';", True),
    ("name in literal, php", "a.php", "echo '  " + _J(["tok", "ens"]) + ": ' . number_format($n) . ' done';", False),
    ("name in literal, args", "a.py", 'log("' + _J(["tok", "en"]) + ': ", token_value, " expires: ", exp)', False),
    ("name in literal, in", "a.py",  'ok = "' + _J(["tok", "en"]) + ': " in line and "x" in line', False),
    # ...and a complete assignment after ONE stray quote is still refused (the fix round's edge cases):
    ("stray apostrophe",  "w.php",  '$msg = "can\'t"; $' + _J(["DB_PASS", "WORD"]) + " = '" + _J(["Hq7mZ2", "kP9wx4"]) + "';", True),
    ("stray inch mark",   "a.py",   '# 27" screen. ' + _J(["DB_PASS", "WORD"]) + ' = "' + _J(["Hq7mZ2", "kP9wx4"]) + '"', True),
    ("doubled backslash", "w.php",  "$dir = 'C:\\\\tmp\\\\'; $" + _J(["DB_PASS", "WORD"]) + " = '" + _J(["Hq7mZ2", "kP9wx4"]) + "';", True),
    ("docstring opener",  "a.py",   '"""Example: ' + _J(["DB_PASS", "WORD"]) + ' = "' + _J(["Hq7mZ2", "kP9wx4"]) + '" is read."""', True),
    ("string closer",     "a.py",   'end of the text"; ' + _J(["DB_PASS", "WORD"]) + ' = "' + _J(["Hq7mZ2", "kP9wx4"]) + '"', True),
    # An escaped quote before the name is not a quote: the count is even, so a code-shaped value is refused.
    ("escaped quote before", "w.php", '$m = "a\\"b"; $' + _J(["db_", "pass"]) + ' = " . ' + _J(["realvalue", "12345"]) + ' .";', True),
    ("fetch credentials", "a.js",  "fetch(u, { " + _J(["creden", "tials"]) + ": 'same-origin' })", False),
    ("credentials real", "a.js",   "const " + _J(["creden", "tials"]) + " = '" + _J(["realvalue", "12345"]) + "';", True),
    ("word TOKENIZE",    "a.py",   _J(["tok", "enize"]) + "='porter unicode61'", False),
    ("word PASSES",      "a.py",   "# from earlier bulk " + _J(["pa", "sses"]) + ": 'researching' was split", False),
    ("camel Status",     "a.php",  "$" + _J(["tok", "en"]) + "Status = 'expiring';", False),
    ("camel, real",      "a.php",  "$" + _J(["tok", "en"]) + "Value = '" + _J(["realvalue", "12345"]) + "';", True),
    ("lower name, tests", "tests/test_x.py", _J(["sec", "ret"]) + ' = "' + _J(["realvalue", "12345"]) + '"', False),
    ("upper name, tests", "tests/test_x.py", _J(["DB_PASS", "WORD"]) + ' = "' + _J(["realvalue", "12345"]) + '"', True),
    ("lower name, note", "n.md",   "the " + _J(["tok", "en"]) + ': "Studio Links can never use it at all"', False),
    ("upper name, note", "n.md",   _J(["DB_PASS", "WORD"]) + ' = "' + _J(["realvalue", "12345"]) + '"', True),
    ("curl in a note",   "n.md",   "no shapes for `curl -u user:" + "pass`, then", False),
    ("type annotation",  "a.py",   "def jobs(" + _J(["tok", "en"]) + '_deployed: "bool | None" = None) -> str:', False),
    ("annotation look-alike", "a.py", "def jobs(" + _J(["tok", "en"]) + '="' + _J(["realvalue", "12345"]) + '"):', True),
    ("default with a pipe", "a.py", "def connect(host, " + _J(["DB_PASS", "WORD"]) + '="' + _J(["Hqzmab", "|kPwxyz"]) + '"):', True),
    ("lower default, pipe", "a.py", "def connect(host, " + _J(["db_pass", "word"]) + '="' + _J(["Hqzmab", "|kPwxyz"]) + '"):', True),
    ("union, not a def",  "a.js",   "const " + _J(["tok", "en"]) + ' = "' + _J(["Hqzmab", " | kPwxyz"]) + '";', True),
    ("unused placeholder", "a.php", "token: '" + "unused-for-oauth" + "',", False),
    ("python in shell",  "x.sh",   _J(["tok", "en"]) + "=str(os.getpid())+uuid4().hex", False),
    ("escaped paren, .sh", "d.sh", _J(["DB_PASS", "WORD"]) + "=" + _J(["Hq7mZ2", "\\(kP9wx4"]), True),
    ("heredoc paren, .sh", "d.sh", "cat > .env <<EOF\n" + _J(["DB_PASS", "WORD"]) + "=" + _J(["Hq7mZ2", "(kP9wx4"]) + "\nEOF", True),
    ("paren in .env",    ".env",  _J(["DB_PASS", "WORD"]) + "=" + _J(["realval(ue", "12345"]), True),
    ("vendor in tests",  "tests/test_x.py", _J(["sec", "ret"]) + ' = "' + _J(["gh", "p_"]) + "b" * 36 + '"', True),
    # --- curl -u user:password ---
    ("curl -u",          "d.sh",   "curl -u admin:" + _J(["hunter2", "abcxyz"]) + " https://x.invalid/api", True),
    ("curl --user, md",  "d.md",   '    curl -s --user "admin:' + _J(["hunter2", "abcxyz"]) + '" https://x.invalid', True),
    ("curl variables",   "d.sh",   'curl -u "$API_USER:$API_PW" https://x.invalid/api', False),
    ("curl user only",   "d.sh",   "curl -u admin https://x.invalid/api", False),
    ("curl upload-file", "d.sh",   "curl --upload-file a:b.txt https://x.invalid/api", False),
    ("curl placeholder", "d.md",   "curl -u user:your-password https://x.invalid", False),
    ("curl shape in prose", "d.md", "masks a URL, curl -u user:" + "password, a query parameter", False),
    ("curl bundled -su",  "d.sh",  "curl -su admin:" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid/api", True),
    ("curl glued -uUSER", "d.sh",  "curl -uadmin:" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid/api", True),
    ("curl --user=",      "d.sh",  "curl --user=admin:" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid/api", True),
    ("curl proxy user",   "d.sh",  "curl --proxy-user admin:" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid", True),
    ("curl -U proxy",     "d.sh",  "curl -U admin:" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid", True),
    ("curl continuation", "d.sh",  "curl -s https://x.invalid/api \\\n  -u admin:" + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("client in a var",   "d.sh",  "$HTTP -u admin:" + _J(["Hq7mZ2", "kP9wx4"]) + " $URL", True),
    ("curl url colon",    "d.sh",  "curl -sS https://x.invalid/a:b -o out.txt", False),
    ("git push -u",       "d.sh",  "git push -u origin HEAD:main", False),
    ("date -u format",    "d.sh",  'ts="$(date -u +%Y-%m-%dT%H:%M:%SZ)"', False),
    ("python -u path",    "d.sh",  'nested = r\'/c "C:\\py.exe -u "C:\\Users\\x\\run.py" --quiet"\'', False),
    ("glued, no client",  "a.cpp", "const float c = -juce::jmin(MAX_CUT, x);", False),
    ("glued, armoured",   "a.pdf", "Hq7m@(-ABcdU:Z&k9a&)", False),
    ("slash after a user", "d.sh", "curl -u admin:" + "/" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid", True),
    ("glued, curl line",  "d.sh", "curl -sSuadmin:" + _J(["Hq7mZ2", "kP9wx4"]) + " https://x.invalid", True),
    ("curl word-like real", "d.sh", "curl -u admin:" + _J(["password", "123"]) + " https://x.invalid", True),
    # --- prefixes the filter knows inside an existing label, and the public one beside them ---
    ("square legacy",    "a.py",   "t = '" + _J(["sq0", "atp-"]) + "Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op" + "'", True),
    ("aws temporary id", "a.ini",  "key_id = " + _J(["AS", "IA"]) + "QWERTYUIOPASDFGH", True),
    ("stripe pk public", "a.js",   "const k = '" + _J(["pk", "_live_"]) + "Ab1Cd2Ef3Gh4Ij5K" + "';", False),

    # --- the fix round's mutant killers (each case fails when its rule is widened or loosened) ---
    ("php define, lower", "a.php", "define('" + _J(["db_", "pass"]) + "', '" + _J(["realvalue", "12345"]) + "');", True),
    ("tests-like folder", "src/contest/app.py", _J(["sec", "ret"]) + ' = "' + _J(["realvalue", "12345"]) + '"', True),
    ("_LOG inside a name", "a.py", _J(["DB_LOGIN_PASS", "WORD"]) + ' = "' + _J(["realvalue", "12345"]) + '"', True),
    ("brevo smtp key",   "a.txt",  _J(["xsmtp", "sib-"]) + "0a1b2c3d4e5f6a7b8c9d-Qw1Er2Ty3Ui4Op5A", True),
    ("unused, no separator", "a.php", "token: '" + _J(["unused", "Hq7mZ2kP9w"]) + "',", True),
    # Replicate's 37-character form with - and _ inside its first 20; a snake_case r8_ name of another length.
    ("replicate, 37 wide", "p.txt", _J(["r8", "_"]) + "Ab1-Cd2_Ef3Gh4Ij5Kl6Mn7Op8Qr9St0Uv1Wx", True),
    ("r8_ snake name",   "p.py",   "r8_scale_factor_for_width = 2", False),
    ("stripe restricted", "a.js", "const k = '" + _J(["rk", "_live_"]) + "Ab1Cd2Ef3Gh4Ij5K" + "';", True),
    ("github, test length", "tests/test_x.py", "t = '" + _J(["gh", "p_"]) + "Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8" + "'", False),
    ("sk- at its length", "a.txt", _J(["sk", "-"]) + "Qw9Er8Ty7Ui6Op5As4Df3Gh2Jk1Lz0", True),
    # A 17-digit id's first part is 23 characters (phase 2); a 23-character first part that decodes to no
    # id is ordinary code.
    ("discord, 17-digit id", "p.txt", _J(["MT", "IzNDU2"]) + "Nzg5MDEyMzQ1Njc" + "." + "Gh3k9L" + "." + "Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9S", True),
    ("23 letters, no id", "p.py","MyVeryLongClassNameForT.format.some_really_long_function_name", False),
    ("call shape in .env", ".env", _J(["DB_PASS", "WORD"]) + "=" + _J(["Hqzmab(kP9w", ")x7"]), True),
    ("union after a colon, js", "a.js", "const o = { " + _J(["tok", "en"]) + ': "' + _J(["Hqzmab", " | kPwxyz"]) + '" };', True),
    ("letters array, .env", ".env", _J(["DB_PASS", "WORD"]) + "=(" + _J(["Hqzw", "kxmv"]), True),

    # --- TIER2 L309 (2026-12-09): the EAA edges. A real-shaped token is found after a quote, an =, a space, a colon,
    # at a line start and beside a data: URI on its line; a run inside base64 after / or + (the leading edge), or at
    # a payload's start and followed by + (the trailing edge), is not. Square's EAAA form the same.
    ("meta after a quote", "p.json", '{"t": "' + _J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8Qw" + '"}', True),
    ("meta after =",      "p.txt",  "x=" + _J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8Qw", True),
    ("meta after a space", "p.txt", "t " + _J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8Qw" + " end", True),
    ("meta after a colon", "p.txt", "t:" + _J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8Qw", True),
    ("meta at a line start", "p.txt", "first\n" + _J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8Qw", True),
    ("meta beside a data URI", "r.json", '{"shot": "data:image/png;base64,iVBORw0KGgo/' + _J(["EA", "AG"])
                                + "m0ZBz1x2Y3c4V5b6N7m8Qw+Zx9=" + '", "t": "' + _J(["EA", "AG"]) + "Qw1Er2Ty3Ui4Op5As6Df7" + '"}', True),
    ("meta in base64 after /", "r.json", '{"shot": "data:image/png;base64,iVBORw0KGgo/' + _J(["EA", "AG"])
                                + "m0ZBz1x2Y3c4V5b6N7m8Qw" + '"}', False),
    ("meta in base64 after +", "r.json", '{"shot": "data:image/png;base64,iVBORw0KGgo+' + _J(["EA", "AG"])
                                + "m0ZBz1x2Y3c4V5b6N7m8Qw" + '"}', False),
    ("meta, base64 goes on", "r.json", '{"shot": "data:image/png;base64,' + _J(["EA", "AG"])
                                + "m0ZBz1x2Y3c4V5b6N7m8Qw+Zx9/" + '"}', False),
    ("square after a quote", "p.json", '{"t": "' + _J(["EA", "AA"]) + "Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9St0" + '"}', True),
    ("square in base64 after /", "r.json", '{"shot": "data:image/png;base64,iVBORw0KGgo/' + _J(["EA", "AA"])
                                + "Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9St0" + '"}', False),
    ("square, base64 goes on", "r.json", '{"shot": "data:image/png;base64,' + _J(["EA", "AA"])
                                + "Ab1Cd2Ef3Gh4Ij5Kl6Mn7Op8Qr9St0/Zx9" + '"}', False),

    # --- TIER2 L290 (2026-12-09): the seven families, each with the value it must clear, a real look-alike at the
    # edge of every exemption, and the plant. "pass"/"word", "web"/"hooks", "Bea"/"rer" are split so no line of this
    # file is itself a finding.
    ("url password",      "d.sh",  "git clone https://deploy:" + _J(["Hq7mZ2", "kP9wx4"]) + "@git.x.invalid/r.git", True),
    ("url password, .env", ".env", "DATABASE_URL=postgres://app:" + _J(["Hq7mZ2", "kP9wx4"]) + "@db.x.invalid:5432/app", True),
    ("url, curl",         "d.sh",  "curl https://admin:" + _J(["Hq7mZ2", "kP9wx4"]) + "@x.invalid/api", True),
    ("url, generic word", "d.md",  "postgres://user:" + _J(["pass", "word"]) + "@localhost/db", False),
    ("url, word-like real", "d.sh", "https://app:" + _J(["pass", "word123"]) + "@db.x.invalid", True),
    ("url, variables",    "d.sh",  "curl https://${API_USER}:${API_PW}@x.invalid/api", False),
    ("url, port then at", "d.sh",  "curl http://localhost:8080/x@y", False),
    ("url, user only",    "d.sh",  "git clone ssh://git@x.invalid:22/r.git", False),
    ("webhook token",     "n.py",  'URL = "https://discord.com/api/web' + "hooks/123456789012345678/"
                                   + _J(["Ab1Cd2Ef3Gh4", "Ij5Kl6Mn7Op8"]) + '"', True),
    ("webhook, v10, ptb", "n.py",  '"https://ptb.discord.com/api/v10/web' + "hooks/123456789012345678/"
                                   + _J(["Ab1Cd2Ef3Gh4", "Ij5Kl6Mn7Op8"]) + '"', True),
    ("webhook, 8 chars",  "n.py",  '"https://discordapp.com/api/web' + "hooks/1234/" + _J(["Zq9x", "K2mW"]) + '"', True),
    ("webhook, doc form", "n.md",  "POST https://discord.com/api/webhooks/{webhook.id}/{webhook.token}", False),
    ("webhook, your token", "n.md", "https://discord.com/api/webhooks/123456789012345678/YOUR_WEBHOOK_TOKEN", False),
    ("bearer header",     "c.sh",  'curl -H "Authorization: ' + _J(["Bea", "rer "]) + _J(["Hq7mZ2", "kP9wx4Ab12"]) + '" https://x.invalid', True),
    ("bearer, prose",     "t.php", ' * not "one user") stop being bearer instruments. The same day', False),
    ("bearer, words",     "h.py",  'scrub("401 for bearer tok-from-the-file, sorry")', False),
    ("bearer, a digit",   "h.py",  'scrub("401 for ' + _J(["bea", "rer "]) + 'tok-from-the-file9x")', True),
    ("bearer, a digit, prose after", "h.py", 'scrub("401 for ' + _J(["bea", "rer "]) + 'tok-from-the-file9x, sorry")', True),
    ("bearer, variable",  "c.sh",  'curl -H "Authorization: Bearer $TOKEN"', False),
    ("bearer, env name",  "c.md",  "Authorization: Bearer YOUR_API_TOKEN", False),
    ("basic credentials", "c.sh",  'curl -H "Authorization: ' + _J(["Ba", "sic "]) + _b64("admin:" + _J(["Hq7mZ2", "kP9wx4"]))
                                   + '" https://x.invalid', True),
    ("basic, prose",      "a.md",  "Basic authentication sends the credentials", False),
    ("basic, no colon",   "a.md",  "Basic " + _b64(_J(["adminHq7mZ2", "kP9wx4"])), False),
    ("netrc line",        ".netrc", "machine x.invalid login admin " + _J(["pass", "word "]) + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("netrc alone",       ".netrc", "  " + _J(["pass", "word "]) + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("netrc, lower in .netrc", ".netrc", "machine x.invalid login admin " + _J(["pass", "word "]) + "hunterxyz", True),
    ("netrc, prose",      "m.py",  'print("refusing to add an account whose ' + _J(["pass", "word "]) + 'the server rejects")', False),
    ("netrc, lower, code", "m.py", "account admin " + _J(["pass", "word "]) + "hunterxyz9", True),
    ("netrc, code join",  "m.py",  '"machine " + host + " login " + user + " ' + _J(["pass", "word "]) + '" + pw', False),
    ("netrc, required",   "x.txt", "  " + _J(["pass", "word "]) + "required", False),
    ("netrc, placeholder", ".netrc", "machine x.invalid login admin " + _J(["pass", "word "]) + "<value>", False),
    ("mysqladmin -p",     "d.sh",  "mysqladmin -u root -p" + _J(["Hq7mZ2", "kP9wx4"]) + " status", True),
    ("mysqlimport -p",    "d.sh",  "mysqlimport -u root -p" + _J(["Hq7mZ2", "kP9wx4"]) + " app rows.csv", True),
    ("mysqlslap, 8 chars", "d.sh", "mysqlslap -p" + _J(["Hq7m", "Z2kP"]) + " --auto-generate-sql", True),
    ("mysqladmin, 7 chars", "d.sh", "mysqladmin -p" + _J(["Hq7m", "Z2k"]) + " status", True),
    ("mysql, a short one", "d.sh", "mysql -u root -p" + _J(["ro", "ot"]) + " db", True),
    ("cp -pR then mysql", "d.sh",  "cp -pR a b; mysql -u root db", False),
    ("-p before the client", "d.sh", "sshpass -p" + _J(["Hq7m", "Z2k"]) + " ssh h mysql db", False),
    ("-p before, eight",  "d.sh",  "sshpass -p" + _J(["Hq7m", "Z2kP"]) + " ssh h mysql db", True),
    ("text about -p",     "n.py",  '("mysqladmin -p",     "d.sh",  "x")', False),
    ("cp -pR in a label", "n.py",  '("cp -pR then mysql", "d.sh",  "cp -pR a b")', False),
    ("mysql, quoted value", "d.sh", 'mysql -u root -p"' + _J(["Hq7mZ2", "kP9wx4"]) + '" db', True),
    ("mysql, three chars", "d.sh", "mysql -u root -p" + _J(["Hq", "7"]) + " db", True),
    ("mysqladmin, code",  "a.py",  'cmd = "mysqladmin -u root -p" + pw + " status"', False),
    ("mysqladmin, var",   "d.sh",  'mysqladmin -u root -p"$DB_PASSWORD" status', False),
    ("flag --password",   "r.sh",  "tool --" + _J(["pass", "word "]) + _J(["Hq7mZ2", "kP9wx4"]) + " --host db", True),
    ("flag --password=",  "r.sh",  "tool --" + _J(["pass", "word="]) + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("flag --api-key",    "r.sh",  "tool --api-" + _J(["ke", "y "]) + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("flag --token=",     "r.sh",  "tool --tok" + _J(["en", "="]) + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("flag, quoted",      "r.sh",  "tool --db-" + _J(["pass", "word "]) + '"' + _J(["Hq7mZ2", "kP9wx4"]) + '"', True),
    ("flag, prose word",  "s.php", '" ($ran checks). Pass --email/--' + _J(["pass", "word "]) + 'to cover the pages"', False),
    ("flag, word, digit", "r.sh",  "tool --" + _J(["pass", "word "]) + "hunterxyz9", True),
    ("flag, a count",     "SKILL.md", "complete --agent x --tok" + _J(["ens", " "]) + "450000 --status done", False),
    ("flag, count, letter", "r.sh", "tool --tok" + _J(["en", " "]) + "450000a", True),
    ("flag, code join",   "a.py",  'cmd = "mysqldump --' + _J(["pass", "word="]) + '" + pw', False),
    ("flag, code between", "a.py", '"--' + _J(["pass", "word "]) + '" + pw + " --host"', False),
    ("flag, mysql prompt", "d.sh", "mysql -u root --" + _J(["pass", "word "]) + "mydatabase", False),
    ("flag, mysql glued", "d.sh",  "mysql -u root --" + _J(["pass", "word="]) + _J(["Hq7mZ2", "kP9wx4"]) + " mydb", True),
    ("flag, path",        "r.sh",  "tool --" + _J(["pass", "word-file "]) + "/etc/app/pw.txt", False),
    ("flag, variable",    "r.sh",  'tool --tok' + _J(["en", ' "$TOKEN"']), False),
    ("flag, usage metavariable", "l.py", "  complete    --agent ID [--tok" + _J(["ens", " N]"]) + " [--status done|failed]", False),
    ("flag, bracketed real", "l.py", "  run [--" + _J(["pass", "word "]) + _J(["Hq7mZ2", "kP"]) + "] now", True),
    # note (a) of the leader, 2026-12-09: each flag exemption keyed to its false positive, a real look-alike at its edge
    ("flag, digits after a password flag", "r.sh", "tool --" + _J(["pass", "word "]) + _J(["3847", "5610"]), True),
    ("flag, digits after --token", "r.sh", "tool --tok" + _J(["en", " "]) + _J(["3847", "5610"]), True),
    ("flag, digits after --max-tokens", "r.sh", "llm --max-tok" + _J(["ens", " "]) + "4096", False),
    ("flag, a lower-case word", "r.sh", "tool --" + _J(["pass", "word "]) + "hunterxyz", True),
    ("flag, a base64 token", "r.sh", "tool --tok" + _J(["en", " "]) + _J(["Zq81Lm/Rt5Vb", "2Nc6Xw9/KpD4sF7gH0"]), True),
    ("flag, a file name", "r.sh",  "publish.py --tok" + _J(["en", " "]) + "TOKEN.json --channel UC", False),
    ("flag, after a mysql command", "d.sh", 'mysql -e "select 1"; tool --' + _J(["pass", "word "]) + _J(["Hq7mZ2", "kP9wx4"]), True),
    ("flag, quoted, opens with a space", "r.sh", "tool --" + _J(["pass", "word "]) + '" ' + _J(["Hq7mZ2", "kP9wx4"]) + '"', True),
    ("flag, two characters", "r.sh", "tool --" + _J(["pass", "word "]) + "x9", True),
    ("bearer, lower token in a header", "c.sh", 'curl -H "Authorization: ' + _J(["Bea", "rer "]) + 'kqzvwmxtrplhgnbd" https://x.invalid', True),
    ("netrc, lower at the end", "m.sh", "machine x.invalid login admin " + _J(["pass", "word "]) + "hunterxyz", True),
    ("netrc, lower then a keyword", "m.sh", "machine x.invalid login admin " + _J(["pass", "word "]) + "hunterxyz machine y.invalid", True),

    # --- TIER2 L291 (2026-12-09): each declaration form planted (upper, lower and camel names), the value it must
    # clear, and a look-alike at the edge of what it clears. ---
    ("local NAME=v",      "deploy.sh", "    local " + _NL + "=" + _V12, True),
    ("local -r NAME=v",   "deploy.sh", "    local -r " + _NU + "=" + _V12, True),
    ("readonly NAME=v",   "deploy.sh", "readonly " + _NU + "=" + _V12, True),
    ("declare -rx NAME=v", "deploy.sh", "declare -rx " + _NL + "=" + _V12, True),
    ("typeset -r NAME=v", "deploy.sh", "typeset -r " + _NU + "=" + _V12, True),
    ("export -n NAME=v",  "deploy.sh", "export -n " + _NL + "=" + _V12, True),
    ("local, second pair", "deploy.sh", "    local user=admin " + _NL + "=" + _V12, True),
    ("local in a CI step", "ci.yml", "        local " + _NU + "=" + _V12, True),
    ("local NAME=$1",     "deploy.sh", '    local ' + _NL + '="$1"', False),
    ("readonly NAME=$(..)", "deploy.sh", "readonly " + _NU + "=$(cat /run/x)", False),
    ("readonly NAME=path", "deploy.sh", "readonly " + _J(["TOK", "EN_FILE"]) + "=/etc/app/x", False),
    ("declare -a words",  "arr.sh", "declare -a " + _J(["PASS", "_LIST"]) + "=(alpha beta)", False),
    ("declare -a secret", "arr.sh", "declare -a " + _J(["API_", "KEYS"]) + "=(alpha " + _V12 + ")", True),
    ("TS readonly field", "a.ts",  "  readonly " + _J(["tok", "en"]) + " = this.config.get('x');", False),
    ("TS const typed",    "app.ts", "const " + _NC + ": string = '" + _V12 + "';", True),
    ("TS class field typed", "app.ts", '  private ' + _NL + ': string = "' + _V12 + '";', True),
    ("Python typed",      "app.py", _NU + ": str = '" + _V12 + "'", True),
    ("Python Final",      "app.py", _NL + ': Final[str] = "' + _V12 + '"', True),
    ("Python union typed", "app.py", _NL + ': str | None = "' + _V12 + '"', True),
    ("Kotlin val",        "App.kt", 'val ' + _NC + ': String = "' + _V12 + '"', True),
    ("Swift let",         "App.swift", 'let ' + _NC + ': String = "' + _V12 + '"', True),
    ("Rust let",          "main.rs", 'let ' + _NU + ": &'static str = \"" + _V12 + '";', True),
    ("Go var typed",      "main.go", 'var ' + _NC + ' string = "' + _V12 + '"', True),
    ("Go const typed",    "main.go", 'const ' + _NU + ' string = "' + _V12 + '"', True),
    ("Go :=",             "main.go", '\t' + _NC + ' := "' + _V12 + '"', True),
    ("typed, a call",     "app.ts", "const " + _J(["tok", "en"]) + ": string = getToken();", False),
    ("typed, environ",    "app.py", _NU + ': str = os.environ["' + _NU + '"]', False),
    ("typed, arrow param", "a.ts", "const f = (" + _J(["tok", "en"]) + ': string) => "Be" + "arer " + t;', False),
    ("typed, placeholder", "app.py", _NU + ': str = "your-password-here"', False),
    ("JSON key",          "config.json", '  "' + _NL + '": "' + _V12 + '",', True),
    ("JSON key, upper",   "config.json", '{"' + _NU + '":"' + _V12 + '"}', True),
    ("JSON key, second",  "config.json", '{"user": "admin", "' + _NC + '": "' + _V12 + '"}', True),
    ("PHP arrow single",  "config.php", "    '" + _NL + "' => '" + _V12 + "',", True),
    ("PHP arrow double",  "config.php", '    "' + _NU + '" => "' + _V12 + '",', True),
    ("Python dict",       "settings.py", "CONF = {'" + _NL + "': '" + _V12 + "'}", True),
    ("subscript write",   "settings.py", "conf['" + _NL + "'] = '" + _V12 + "'", True),
    ("PHP $_ENV write",   "a.php", '$_ENV["' + _NU + '"] = "' + _V12 + '";', True),
    ("JSON schema",       "schema.json", '"' + _NL + '": {"type": "string", "minLength": 12},', False),
    ("JSON null",         "config.json", '"' + _NL + '": null,', False),
    ("JSON empty",        "config.json", '"' + _NL + '": "",', False),
    ("PHP arrow variable", "config.php", "'" + _NL + "' => $pass,", False),
    ("PHP arrow env()",   "config.php", "'" + _NL + "' => env('" + _NU + "'),", False),
    ("JSON label",        "lang.json", '"' + _NL + '": "Password",', False),
    ("subscript compare", "settings.py", "if conf['" + _NL + "'] == '" + _V12 + "':", False),
    ("word PASSAGE",      "evidence.json", '      "passage": "The study found a 92% drop in reported fraud",', False),
    ("word PASSING",      "data.php", "        'passing' => 'A simple check: every claim holds.',", False),
    ("PASSAGE + secret",  "evidence.json", '"passage_' + _J(["pass", "word"]) + '": "' + _V12 + '"', True),
    ("SetEnv quoted",     ".htaccess", 'SetEnv ' + _NU + ' "' + _V12 + '"', True),
    ("SetEnv bare",       ".htaccess", 'SetEnv ' + _NL + ' ' + _V12, True),
    ("SetEnv in a vhost", "site.conf", '    SetEnv ' + _NU + ' ' + _V12, True),
    ("SetEnv %{...}",     ".htaccess", 'SetEnv ' + _NU + ' %{ENV:REDIRECT_' + _NU + '}', False),
    ("SetEnv ${...}",     "site.conf", 'SetEnv ' + _NU + ' ${' + _NU + '}', False),
    ("SetEnvIf",          ".htaccess", 'SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1', False),
    ("SetEnv, no value",  ".htaccess", "SetEnv " + _NU, False),
    # --- the 12-09 L291 differential's false positives, each with its look-alike ---
    ("a --password flag, prose", "f.py", '"a --' + _J(["pass", "word"]) + ' flag": (j("x"), "y"),', False),
    ("key inside a literal", "p.php", '$s = "  \'' + _J(["smtp_", "pass"]) + '\' => " . var_export($p, true) . ",";', False),
    ("key after a stray quote", "p.php", '$m = "can\'t"; $c = [\'' + _J(["smtp_", "pass"]) + "' => '" + _V12 + "'];", True),
    ("escaped quote in a value", "s.py", "cases = {'" + _J(["pa", "ss"]) + "': '<testcase classname=\\\"A\\\"/>'}", False),
    ("state EXPIRED",     "p.php", "'CARD_TOKEN_EXPIRED' => 'Your card token expired. Please try again.',", False),
    ("state USED",        "p.php", "'CARD_TOKEN_USED' => 'This card token was already used.',", False),
    ("state UNAVAILABLE", "p.php", "'api_key_unavailable' => 'The AI service is unavailable now.',", False),
    ("state UNUSABLE",    "p.php", "'token_unusable' => 'the token cannot be used here',", False),
    ("state word, then more", "p.php", "'" + _J(["TOK", "EN_USED_VALUE"]) + "' => '" + _V12 + "',", True),
    ("state word first",  "p.php", "'" + _J(["USED_", "TOKEN"]) + "' => '" + _V12 + "',", True),
    ("the --password option, prose", "d.md", "Pass the --" + _J(["pass", "word"]) + " option, or the prompt asks.", False),
    ("flag, flag-like word", "r.sh", "tool --" + _J(["pass", "word "]) + "Flag2024x", True),
    # the leader's second finding (12-09): the filter's mask tag holds the client's own name
    ("a masked line, no client", "a.cpp", "const float c = -juce::jmin(MAX_CUT, x); // was <redacted:"
                                     + _J(["cu", "rl-password>"]), False),
    ("glued, client and a tag", "d.sh", _J(["cu", "rl -uadmin:"]) + _V12 + " https://x.invalid  # was <redacted:"
                                        + _J(["cu", "rl-password>"]), True),
    # --- TIER2 L292 (2026-12-09): lower- and mixed-case names are let go only in a test-NAMED file inside a test
    # folder of its own repository (the paths here are repository-relative, as the hook's are) ---
    ("seeder under seeds/", "seeds/UserSeeder.php", "$" + _NL + " = '" + _V12 + "';", True),
    ("real test file",    "tests/test_login.py", _NL + ' = "' + _V12 + '"', False),
    ("PHPUnit test file", "tests/Unit/LoginTest.php", "$" + _NL + " = '" + _V12 + "';", False),
    ("contest.py in tests/", "tests/contest.py", _NL + ' = "' + _V12 + '"', True),
    ("latest_config.py in tests/", "tests/latest_config.py", _NL + ' = "' + _V12 + '"', True),
    ("attestation.php in tests/", "tests/attestation.php", "$" + _NL + " = '" + _V12 + "';", True),
    ("helper in tests/",  "tests/support/Harness.php", "$" + _NL + " = '" + _V12 + "';", True),
    ("test-named, no test folder", "src/test_app.py", _NL + ' = "' + _V12 + '"', True),
    ("test-named in contest/", "src/contest/test_app.py", _NL + ' = "' + _V12 + '"', True),

    # --- band cc2's fix round (2026-12-09), the review's BUG-1: a placeholder is judged by the WHOLE value. A real
    # value that holds a former piece (a brace, 123456, mock, sample, fake, todo, an opening test) is refused in the
    # name rules and the families; each anchored form still clears its false positive, with a look-alike at its edge.
    ("ph: env, holding 123456", ".env", _NU + "=" + _J(["Winter", "123456xY7"]), True),
    ("ph: code, holding a brace", "a.py", _NU + ' = "' + _J(["Hq7mZ", "{2kP9wx4"]) + '"', True),
    ("ph: php define, holding mock", "a.php", "define('" + _J(["DB_", "PASS"]) + "', '" + _J(["Mock", "Hq7mZ2kP9"]) + "');", True),
    ("ph: mysql -p, holding sample", "d.sh", "mysql -u root -p" + _J(["Hq7mZ2kP9", "Sample"]) + " db", True),
    ("ph: url, holding a brace", ".env", "DATABASE_URL=postgres://app:" + _J(["Hq7mZ", "{2kP9wx4"]) + "@db.x.invalid/app", True),
    ("ph: flag, opening with test", "r.sh", "tool --" + _J(["pass", "word "]) + _J(["test", "Hq7mZ2kP9w"]) + " --host db", True),
    ("ph: netrc, holding fake", ".netrc", "machine x.invalid login admin " + _J(["pass", "word "]) + _J(["Hq7m", "FakeZ2kP9"]), True),
    ("ph: bearer, holding todo", "c.sh", 'echo "' + _J(["Bea", "rer "]) + _J(["Hq7mZ2kP9w", "Todo4Ab12"]) + '" > h.txt', True),
    ("ph: webhook, holding fake", "n.py", 'HOOK = "https://discord.com/api/web' + "hooks/123456789012345678/"
                                     + _J(["Hq7mZ2kP9w", "Fake4Ab12Cd"]) + '"', True),
    ("ph: quoted key, holding 123456", "config.json", '{"' + _NL + '": "' + _J(["Winter", "123456xY7"]) + '"}', True),
    ("ph: SetEnv, holding a brace", ".htaccess", "SetEnv " + _NU + ' "' + _J(["Hq7mZ", "{2kP9wx4"]) + '"', True),
    ("ph: a variable with a path", "d.sh", _J(["TOK", "EN_DIR"]) + '="$HOME/.cache/app"', False),
    ("ph: $ then a symbol", ".env", _NU + "=$" + _J(["Hq7m", "!Z2kP9w"]), True),
    ("ph: ${...} whole", ".env", _NU + "=${" + _NU + ":-}", False),
    ("ph: ${...} then more", ".env", _NU + "=${X}" + _V12, True),
    ("ph: $(...) then more", ".env", _NU + "=$(x)" + _V12, True),
    ("ph: a template slot", "config.json", '{"' + _NL + '": "{{ vault_db_' + _J(["pass", "word"]) + ' }}"}', False),
    ("ph: a brace pair inside", "config.json", '{"' + _NL + '": "' + _J(["Hq7m{Z2}", "kP9wx4"]) + '"}', True),
    ("ph: angle brackets whole", ".env", _NU + "=<" + _J(["your-db-", "password>"]), False),
    ("ph: angle brackets inside", ".env", _NU + "=" + _J(["Hq7m<Z2>", "kP9wx4"]), True),
    ("ph: an environment read", "r.sh", "tool --tok" + _J(["en ", "process.env.API_TOKEN"]), False),
    ("ph: an elided value", "a.py", _NU + ' = "' + _J(["sk-proj-", "..."]) + '"', False),
    ("ph: an ellipsis in a long value", "a.py", _NU + ' = "' + _J(["Hq7mZ2kP9wx4Ab", "...Cd2Ef3Gh4Ij5"]) + '"', True),
    ("ph: a phrase, test a word", "a.py", _NU + ' = "' + _J(["test_", "password_123"]) + '"', False),
    ("ph: test beside a mixed word", "a.py", _NU + ' = "' + _J(["Hq7mZ2-", "test-kP9wx4"]) + '"', True),
    ("ph: camelCase placeholder", "a.py", _NU + ' = "' + _J(["test", "PasswordHere"]) + '"', False),
    ("ph: camelCase, a mixed tail", "a.py", _NU + ' = "' + _J(["test", "Hq7mZ2kP9"]) + '"', True),
    ("ph: my, the first word", "a.py", _NU + ' = "' + _J(["my-db-", "password"]) + '"', False),
    ("ph: my, a later word", "a.py", _NU + ' = "' + _J(["db-my-", "password9"]) + '"', True),
    # nothing the gate at 42c1765 refused is let go: a form alone is not enough without one of its pieces
    ("ph: your, then a dot", "a.py", _NU + ' = "' + _J(["enter.your.", "password"]) + '"', True),
    ("ph: a prose label under a key", "lang.json", '  "' + _NL + '": "Enter your ' + _J(["pass", "word"]) + ' here",', True),
    ("ph: Laravel's stock lang line", "lang/en/auth.php",
     "    '" + _J(["pass", "word"]) + "' => 'The provided " + _J(["pass", "word"]) + " is incorrect.',", True),
    ("ph: a Laravel validation rule", "app/Http/Requests/LoginRequest.php",
     "    '" + _J(["pass", "word"]) + "' => 'required|string|min:8|confirmed',", True),
    # the false positives the design differential met once the pieces were gone, each with its look-alike
    ("ph: a placeholder, then a comma", "n.md", "Run mysql -u root -p<value>, then", False),
    ("ph: a placeholder, then more", "n.md", "Run mysql -u root -p<value>" + _J(["Hq7m", "Z2kP"]) + " then", True),
    ("bcrypt under a name, seed path", "database/seeds/UserSeeder.php",
     "'" + _J(["pass", "word_hash"]) + "' => '" + _J(["$2y", "$10$"]) + "a" * 53 + "',", False),
    ("bcrypt under a name, app code", "core/User.php",
     "'" + _J(["pass", "word_hash"]) + "' => '" + _J(["$2y", "$10$"]) + "a" * 53 + "',", True),
    ("a short $2y$ value under a name", "database/seeds/UserSeeder.php",
     "'" + _J(["pass", "word_hash"]) + "' => '" + _J(["$2y", "$10$"]) + _V12 + "',", True),
    ("zsh array of an expansion", "f.zsh", "    local -a line_" + _J(["tok", "ens"]) + "=(${(z)line})", False),
    ("an array of a real value", "f.zsh", "    local -a line_" + _J(["tok", "ens"]) + "=(" + _J(["Hq7m{Z2}", "kP9"]) + ")", True),
    ("a token pattern", "check.py", "TOKEN = re.compile(r'window\\.CSRF_" + _J(["TOK", "EN"]) + ' = "([0-9a-f]{64})"' + "')", False),
    ("a token pattern, then more", "check.py", "TOKEN = re.compile(r'CSRF_" + _J(["TOK", "EN"]) + ' = "([0-9a-f]{64})'
                                             + _J(["Hq7", "m"]) + '"' + "')", True),
    ("an ffmpeg option string", "cut.py", "fc.append(f\"[v]overlay=0:0:eof_action=" + _J(["pa", "ss"])
                                        + ":enable='between(t,{s:.3f},{e:.3f})'[o]\")", False),
    ("typed, an attribute after a dot", "app.py", "self." + _NL + ": str = '" + _V12 + "'", True),
    # --- the review's BUG-2: a .netrc entry over several lines with a lower-case password, in the file itself ---
    ("netrc over lines, lower, .netrc", ".netrc", "machine x.invalid\n  login admin\n  " + _J(["pass", "word "]) + _LOW16, True),
    ("netrc over lines, lower, _netrc", "_netrc", "default\n  login bot\n  " + _J(["pass", "word "]) + _LOW16, True),
    ("netrc alone, lower, in a note", "notes.txt", "  " + _J(["pass", "word "]) + _LOW16, False),
    # --- the review's BUG-3: MySQL's prompting form counts only when the client is the segment's command ---
    ("flag, aws rds --engine mysql", "rds.sh", "aws rds create-db-instance --engine mysql --master-user-"
                                             + _J(["pass", "word "]) + _V12, True),
    ("flag, a mysql-named instance", "rds.sh", "aws rds modify-db-instance --db-instance-identifier prod-mysql-1 "
                                             "--master-user-" + _J(["pass", "word "]) + _V12, True),
    ("flag, told --db mariadb", "p.sh", "./provision.sh --db mariadb --admin-" + _J(["pass", "word "]) + _V12, True),
    ("flag, a quoted client name", "p.sh", './provision.sh --db "mysql" --admin-' + _J(["pass", "word "]) + _V12, True),
    ("flag, sudo mysql prompts", "d.sh", "sudo mysql -u root --" + _J(["pass", "word "]) + "mydatabase", False),
    ("flag, mysql in a subshell", "d.sh", "n=$(mysql -u root --" + _J(["pass", "word "]) + "mydatabase -e 'select 1')", False),
    ("flag, mysql in a Python string", "a.py", 'os.system("mysql -u root --' + _J(["pass", "word "]) + 'mydatabase")', False),
    ("flag, a path to the client", "d.sh", "/usr/bin/mysql -u root --" + _J(["pass", "word "]) + "mydatabase", False),
    ("flag, NAME=value, then mysql", "d.sh", "MYSQL_HOST=db mysql -u root --" + _J(["pass", "word "]) + "mydatabase", False),
    # --- the review's RISK-3: one case for each of its surviving mutants M1 to M3 (M4 and M5 are checks below) ---
    ("meta in single quotes", "p.py", "T = '" + _J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8Qw" + "'", True),
    ("url, upper-case base32", ".env", "DATABASE_URL=postgres://app:" + _J(["QX4MZ7KV", "R2TN6WBY"]) + "@db.x.invalid/app", True),
    ("flag, upper-case base32", "r.sh", "tool --tok" + _J(["en ", "QX4MZ7KV", "R2TN6WBY"]) + " --host db", True),
    ("JSON key, nine characters", "config.json", '{"' + _NL + '": "' + _V9 + '"}', True),
    ("PHP arrow, eight characters", "config.php", "'" + _NL + "' => '" + _J(["Hq7m", "Z2kP"]) + "',", True),
    # --- the fix round's mutant run (2026-12-09): an "unused" placeholder passes two layers, the 42c1765 piece
    # ^unused[-_] and the anchored phrase, so each layer gets a look-alike just past its own edge (the run's survivor
    # widened one layer while the other alone still refused the older look-alike) ---
    ("ph: unused, then a dot (42c1765 refused it)", "a.php", "token: '" + _J(["unused.", "for.oauth"]) + "',", True),
    ("ph: unused_, then a mixed word", "a.php", "token: '" + _J(["unused_", "Hq7mZ2kP9w"]) + "',", True),
    # --- TIER2 L375: the positional PDO/mysqli password argument. The first is the L310 sweep's own shape; each
    # look-alike stands at one edge of the rule and is still judged right ---
    ("positional PDO, the sweep's shape", "tests/test_db.php",
     "$testPdo = new PDO($testDsn, 'band', '" + _V12 + "', $basicOptions);", True),
    ("positional PDO, a built dsn", "db.php",
     'new PDO("mysql:host=" . DB_HOST . ";dbname=x", ' + "'band', \"" + _V12 + '");', True),
    ("positional mysqli_connect", "db.php", "$c = mysqli_connect('localhost', 'band', '" + _V12 + "', 'db');", True),
    ("positional new \\mysqli, a call before", "db.php",
     "$c = new \\mysqli('localhost', getenv('DB_USER'), '" + _V12 + "');", True),
    ("positional PDO in a note", "notes.md", "`new PDO($dsn, 'band', '" + _V12 + "')`", True),
    ("positional: a variable", "db.php", "new PDO($dsn, $user, $pass);", False),
    ("positional: getenv() holding a literal", "db.php", "new PDO($dsn, 'band', getenv('" + _V12 + "'));", False),
    ("positional: constants", "db.php", "new mysqli(DB_HOST, DB_USER, " + _J(["DB_", "PASS"]) + ");", False),
    ("positional: empty (local root)", "db.php", "new mysqli('localhost', 'root', '');", False),
    ("positional: a literal, then a concatenation", "db.php", "new PDO($dsn, 'band', '" + _V12 + "' . $pepper);", False),
    ("positional: a placeholder", "db.php", "new PDO($dsn, 'user', 'your_" + _J(["pass", "word"]) + "_here');", False),
    ("positional: the username position only", "db.php", "new PDO($dsn, '" + _V12 + "');", False),
    ("positional: another class, PDOx", "db.php", "new PDOx($dsn, 'band', '" + _V12 + "');", False),
    ("positional: a wrapper, my_mysqli_connect", "db.php", "my_mysqli_connect('h', 'band', '" + _V12 + "');", False),
    ("positional: Python building the line", "mk.py", "php = \"new PDO($dsn, 'band', '\" + pw + \"');\"", False),
    ("positional: a value opening with a quote", "db.php", "new PDO($dsn, 'band', '\"" + _V12 + "');", True),
]

# One plant per UNIVERSAL label that must hit BY THAT LABEL, and a look-alike that must hit nothing
# (a prefix in prose, a short tail, an ordinary word). The selftest fails on a label with no entry,
# so a shape added to UNIVERSAL without a case here is refused. Assembled from pieces at run time.
_T = "Ab1Cd2Ef3Gh4Ij5Kl6Mn7"
LABEL_PLANTS = {
    "square production app secret": (_J(["sq0", "csp-"]) + _T + "Op", "It holds a `sq0csp-` secret, 50 chars."),
    "square sandbox app secret":    (_J(["sq0", "csb-"]) + _T + "Op", "a sq0csb-short value"),
    "square access token":          (_J(["EA", "AA"]) + _T * 2, "the EAAA prefix alone"),
    "AWS access key id":            (_J(["AK", "IA"]) + "IOSFODNN7EXAMPLE", "AKIA keys are 20 characters"),
    "PEM private key":              ("-----BEGIN " + _J(["RSA PRIVATE", " KEY"]) + "-----", "-----BEGIN PUBLIC KEY-----"),
    "Stripe key":                   (_J(["sk", "_live_"]) + "Ab1Cd2Ef3Gh4Ij5K", "sk_live_short"),
    "GitHub token":                 (_J(["gh", "p_"]) + "Zx1Cv2Bn3Mm4Lk5Jh6Gf7Ds8Ab1Cd2Ef3Gh4", "ghp_ tokens are classic"),
    "GitHub fine-grained token":    (_J(["github", "_pat_"]) + "11ABCDEFG0abcdefghijKLMNOP1234",
                                     "Fine-grained tokens start with github_pat_ today."),
    "GitLab token":                 (_J(["gl", "pat-"]) + _T, "glpat-short"),
    "Slack token":                  (_J(["xo", "xb-"]) + "1234567890-abcdEFGHijkl", "xoxb-123"),
    "Google API key":               (_J(["AI", "za"]) + "SyA1b2C3d4E5f6G7h8I9j0K1l2M3n4O5p6Q", "AIza is the prefix"),
    "Google OAuth access token":    (_J(["ya", "29."]) + _T, "ya29.short"),
    "Meta access token":            (_J(["EA", "AG"]) + "m0ZBz1x2Y3c4V5b6N7m8", "EAAGshort1"),
    "Brevo key":                    (_J(["xkey", "sib-"]) + "0a1b2c3d4e5f6a7b8c9d-Qw1Er2Ty3Ui4Op5A", "xkeysib-short"),
    "SendGrid key":                 (_J(["SG", "."]) + "Ab1Cd2Ef3Gh4Ij5K.Lm6No7Pq8Rs9Tu0Vw1Xy2", "SG.short.words"),
    "NVIDIA key":                   (_J(["nv", "api-"]) + _T, "Keys start with `nvapi-` and are long."),
    "Replicate token":              (_J(["r8", "_"]) + _T, "r8_width = 12"),
    "Hugging Face token":           (_J(["hf", "_"]) + _T, "hf_hub_download(repo)"),
    "npm token":                    (_J(["np", "m_"]) + _T + "Op8Qr9St0Uv", "npm_config_cache"),
    # The first part is the base64 of an 18-digit id, as a real token's is; the look-alike is the dotted
    # code that fired before the id was decoded (a 27-letter name, a six-letter method, a 30-letter name).
    "Discord bot token":            (_J(["MT", "IzNDU2"]) + "Nzg5MDEyMzQ1Njc4" + "." + "Gh3k9L" + "." + _T + "Op8Qr9S",
                                     "MyVeryLongClassNameForTests.format.some_really_long_function_name"),
    "JSON web token":               (_J(["ey", "JhbGciOiJIUzI1NiJ9"]) + "." + "eyJzdWIiOiIxMjM0NTY3ODkwIn0" + "."
                                     + "Sf1KxwRJSMeKKF2QT4fwpMeJf36P", "eyJ.short.x"),
    "openai/anthropic key":         (_J(["sk", "-"]) + "proj-" + "Qw9Er8Ty7Ui6" * 3, "sk-learn is a library"),
    "bcrypt hash":                  (_J(["$2y", "$10$"]) + "a" * 53, "a $2y$10$ prefix"),
    "bitwarden session":            (_J(["BW_", "SESSION"]) + "=" + "Zq81Lm/Rt5Vb2Nc6Xw9KpD4sF7gH0jUe3Ty8Ii1OaS5",
                                     "export BW_SESSION=$BW"),
    "Cloudflare API credential":    (_J(["cf", "ut_"]) + "A1b2C3d4E5" * 4 + "0a1b2c3d", "cfut_tooShortToBeAToken123"),
}

# Characters no finding's own words contain (a path, a rule label, a name, a length): a value made of
# them, planted under every rule that reports a value, must leave not one of them in the findings
# (redact() prints the length). Built from code points so this source stays ASCII.
_HIDDEN = "".join(map(chr, (0xA7, 0xB6, 0xA4, 0xB5, 0xDE, 0xF0)))


def selftest(verbose: bool = True) -> bool:
    ok = True
    for name, path, body, want in FIXTURES:
        hits, _ = scan(path, body)
        got = bool(hits)
        good = got == want
        ok &= good
        if verbose:
            print(f"    {'OK  ' if good else 'FAIL'} {name:18} expect={'hit' if want else 'clean':5} "
                  f"got={'hit' if got else 'clean'}" + (f"   [{hits[0]}]" if hits and not good else ""))

    def check(name: str, good: bool) -> None:
        nonlocal ok
        ok &= good
        if verbose:
            print(f"    {'OK  ' if good else 'FAIL'} {name}")

    labels = [label for label, _ in UNIVERSAL]
    check(f"every value shape has a plant ({len(labels)} labels)", set(labels) == set(LABEL_PLANTS))
    for label in labels:
        plant, look = LABEL_PLANTS.get(label, ("", ""))
        path = "core/app.php" if label == "bcrypt hash" else "p.txt"
        hits, _ = scan(path, plant)
        check(f"{label}: its plant hits by its label", any(f": {label} (redacted)" in h for h in hits))
        check(f"{label}: its finding ends at (redacted), no character of the match after it",
              bool(hits) and all(h.endswith("(redacted)") for h in hits if f": {label} " in h))
        check(f"{label}: its look-alike hits nothing", scan("p.md", look) == ([], []))

    # A long run of word characters is judged in linear time (a quadratic rule hangs every commit that
    # stages a minified bundle). Pseudo-random so the run holds secret words now and then, as a blob does.
    import random
    import time
    rng = random.Random(49)
    blob = "".join(rng.choice("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_") for _ in range(200_000))
    t0 = time.monotonic()
    scan("bundle.php", "x = '" + blob + "';\n" + blob + "\n")
    check("a 200,000-character run of word characters is scanned in under 3 seconds", time.monotonic() - t0 < 3)
    # The def-line type-union shape that ran in exponential time (fix round, 2026-12-07): a quoted union
    # of 22 two-letter names ending in a character outside the rule's class took 2.3 s, and each two more
    # names multiplied it by four. Linear now: well under one second.
    line = "def f(" + _J(["tok", "en"]) + ': "' + " | ".join(["ab"] * 22) + ' !" = None):'
    t0 = time.monotonic()
    scan("a.py", line)
    check("a def line holding a 22-name quoted union is scanned in under 1 second", time.monotonic() - t0 < 1)
    # The L291 typed-assignment rule's type is a union too (2026-12-09): a 200-name union with no = after it.
    line = _J(["tok", "en"]) + ": " + " | ".join(["Ab[x]"] * 200) + " !"
    t0 = time.monotonic()
    scan("a.py", line)
    check("a typed line holding a 200-name union with no = is scanned in under 1 second", time.monotonic() - t0 < 1)
    # The review's RISK-2 (band cc2's fix round, 2026-12-09): its crafted lines, now at 64,000 characters, each in under
    # one second (unbounded, the flag-name run took 22.6 s at 64,002, the scheme run 5.7 s at 80,000, the client words
    # 9.5 s at 48,000). Under --selftest only (band cc2 phase 2, 2026-12-09): together they cost about 0.7 s, and with
    # them the pre-scan selftest that runs before EVERY scan grew from about 1.3 s to 2.1 s on one machine. The bounds
    # they time live in this file, so they can only change in a commit of it, and the skills gate runs --selftest on
    # every such commit (the weekly lint runs it too). Every correctness check above and below still runs before a scan.
    if verbose:
        for what, path, line in (("flag-name run", "a.sh", "x " + "_--a" * 16_000),
                                 ("URL-scheme run", "a.txt", "a." * 32_000),
                                 ("run of client words", "a.sh", ("my" + "sql ") * 10_667),
                                 ("client then many password flags", "a.sh",
                                  "my" + "sql " + ("--" + _J(["pass", "word"]) + " xy ") * 4_600)):
            t0 = time.monotonic()
            scan(path, line)
            check(f"a {len(line):,}-character {what} line is scanned in under 1 second", time.monotonic() - t0 < 1)

    # redact() prints no character of a value, under every rule that reports one.
    v = (_HIDDEN * 3)[:14]
    planted = [
        ("env assign", ".env", _J(["DB_PASS", "WORD"]) + "=" + v),
        ("code assign", "a.py", _J(["DB_PASS", "WORD"]) + ' = "' + v + '"'),
        ("php define", "a.php", "define('" + _J(["DB_", "PASS"]) + "', '" + v + "');"),
        ("php putenv", "a.php", "putenv('" + _J(["API_", "TOKEN"]) + "=" + v + "');"),
        ("mysql -p", "a.sh", "mysql -u root -p" + v + " db"),
        ("curl -u", "a.sh", "curl -u admin:" + v + " https://x.invalid"),
        ("positional PDO", "a.php", "new PDO($dsn, 'u', '" + v + "');"),
    ]
    # A "name" longer than any real one (letters of a wrapped secret around a secret word) is printed as
    # its length; a real-length name is printed as it is.
    long_name = "Qz" * 8 + _J(["pw", "d"]) + "Xv" * 8
    hits, _ = scan("k.env", long_name + "==\n")
    check("a name longer than 30 characters is printed as its length only",
          bool(hits) and "QzQz" not in "\n".join(hits) and "XvXv" not in "\n".join(hits)
          and f"a name of {len(long_name)} chars" in hits[0])
    hits, _ = scan(".env", _J(["DB_PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]))
    check("a real-length name is printed as it is", bool(hits) and _J(["DB_PASS", "WORD"]) in hits[0])
    for rule, path, body in planted:
        hits, _ = scan(path, body)
        text = "\n".join(hits)
        check(f"{rule}: refused, and no character of the value is printed",
              bool(hits) and not any(c in text for c in _HIDDEN))
    # Every rule added on 2026-12-09 (L290's families, L291's forms) hides its value too (band cc2's fix round, the
    # review's M5: a password-flag finding that printed the value's last four characters survived, because the check
    # above names six older rules only). An ASCII value, since four of these families read ASCII only: each plant is
    # refused by its own rule, and no four characters in a row of the value (or of its base64) stand in the findings.
    a = _J(["Zq81Lm7R", "t5Vb2Nc6"])
    b = _b64("deploy:" + a)
    planted_new = [
        ("password in a URL", "u.sh", 'psql "postgres://app:' + a + '@db.x.invalid/app"', (a,)),
        ("Discord webhook token", "w.py", 'HOOK = "https://discord.com/api/web' + "hooks/123456789012345678/" + a + '"', (a,)),
        ("bearer token", "b.sh", 'echo "' + _J(["Bea", "rer "]) + a + '" > h.txt', (a,)),
        ("basic auth credentials", "s.sh", 'echo "' + _J(["Ba", "sic "]) + b + '" > h.txt', (a, b)),
        ("netrc password", ".netrc", "machine x.invalid login admin " + _J(["pass", "word "]) + a, (a,)),
        ("netrc password", "_netrc", "  " + _J(["pass", "word "]) + a, (a,)),
        ("mysql -p flag", "m.sh", "mysqladmin -u root -p" + a[:6] + " status", (a[:6],)),
        ("password flag", "f.sh", "tool --" + _J(["pass", "word "]) + a + " --host db", (a,)),
        ("shell declaration", "d.sh", "readonly " + _NU + "=" + a, (a,)),
        ("typed assign", "t.ts", "const " + _NC + ": string = '" + a + "';", (a,)),
        ("typed assign", "g.go", "var " + _NC + ' string = "' + a + '"', (a,)),
        ("code assign", "c.go", _NC + ' := "' + a + '"', (a,)),
        ("quoted key", "k.json", '{"' + _NL + '": "' + a + '"}', (a,)),
        ("SetEnv", ".htaccess", "SetEnv " + _NU + " " + a, (a,)),
    ]
    for label, path, body, values in planted_new:
        hits, _ = scan(path, body)
        text = "\n".join(hits)
        shown = [s[k:k + 4] for s in values for k in range(len(s) - 3) if s[k:k + 4] in text]
        check(f"{label} ({path}): refused by that rule, and no four characters of its value are printed",
              any(h.split(": ", 1)[-1].startswith(label) for h in hits) and not shown)

    # This file's own source gives no finding (12-09: a rule that read its own case labels, -p", as a value, refused
    # the commit that added it; the commit gate scans this file only when it is staged, so the selftest asks too).
    try:
        with open(os.path.abspath(__file__), encoding="utf-8") as fh:
            own_hits, _ = scan("tools/secret-scan.py", fh.read())
    except OSError:
        own_hits = ["could not read this file"]
    check(f"this file's own source gives no finding ({len(own_hits)})", not own_hits)

    # Text with a byte-order mark is read, whatever its encoding; a real binary is not (fix round).
    body = "APP=demo\n" + _J(["DB_PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]) + "\n"
    for enc in ("utf-16", "utf-16-be", "utf-32", "utf-8-sig"):
        raw = body.encode(enc)
        if enc == "utf-16-be":
            raw = b"\xfe\xff" + raw
        text = decode_text(raw)
        check(f"{enc} text is decoded and its plant refused", text is not None and bool(scan(".env", text)[0]))
    check("a binary (a NUL early, no byte-order mark) is skipped", decode_text(b"\x89PNG\r\n\x1a\n\x00\x00") is None)
    # TIER2 L295: binary by the share of NUL bytes, a PDF by its header, UTF-16 with no mark decoded.
    for enc in ("utf-16-le", "utf-16-be"):
        text = decode_text(body.encode(enc))
        check(f"{enc} text with no byte-order mark is decoded and its plant refused",
              text is not None and bool(scan(".env", text)[0]))
    stray = decode_text(("# notes" + chr(0) + "\n" + body + "x = 1\n" * 300).encode("utf-8"))
    check("a text file with one stray NUL is read and its plant refused",
          stray is not None and bool(scan(".env", stray)[0]))
    pdf = b"%PDF-1.7\n1 0 obj\n<< /Length 9 >>\nstream\n" + body.encode("utf-8") + b"endstream\nendobj\n%%EOF\n"
    check("a PDF with no NUL in its first bytes is a binary", decode_text(pdf) is None)
    check("a text file that only opens with the PDF header's letters is still read",
          decode_text(b"%PDF-notes\n" + body.encode("utf-8")) is not None)
    check("a file that is one part in ten NUL is a binary", decode_text((b"abcdefghi" + bytes(1)) * 400) is None)

    if verbose:
        # Fails closed: with the output filter out of reach, a run refuses (exit 2) and prints nothing on
        # stdout. Only under --selftest (a child process is too slow for the silent pre-scan selftest).
        import shutil
        import subprocess
        import tempfile
        with tempfile.TemporaryDirectory() as td:
            lone = os.path.join(td, "bin", "secret-scan.py")
            os.makedirs(os.path.dirname(lone))
            os.makedirs(os.path.join(td, "home"))
            shutil.copyfile(os.path.abspath(__file__), lone)
            env = {k: v for k, v in os.environ.items()
                   if k not in ("HOMEDRIVE", "HOMEPATH", "PYTHONPATH") and not k.startswith("GIT_")}
            env["HOME"] = env["USERPROFILE"] = os.path.join(td, "home")
            try:
                p = subprocess.run([sys.executable, lone, "--stdin"], cwd=td, env=env, input="",
                                   capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=60)
                rc, out = p.returncode, p.stdout
            except Exception:  # noqa: BLE001 - reported as the failing case
                rc, out = None, "?"
        check("with the output filter out of reach a run refuses (exit 2, nothing on stdout)", rc == 2 and not out.strip())

        # A listed file the gate cannot READ is a refusal, never a skip (phase 2, 2026-12-07): in a scratch
        # repository a staged file's blob is removed from the object store, so `git cat-file` fails on it.
        def g(*a, cwd):
            return subprocess.run(["git", *a], cwd=cwd, env=genv, capture_output=True, text=True,
                                  encoding="utf-8", errors="replace", timeout=60)
        genv = {k: v for k, v in os.environ.items() if not k.startswith("GIT_")}
        rc, out = None, ""
        with tempfile.TemporaryDirectory() as td:
            try:
                g("init", "-q", cwd=td)
                with open(os.path.join(td, "a.txt"), "w", encoding="utf-8") as fh:
                    fh.write("hello\n")
                g("add", "a.txt", cwd=td)
                blob = g("rev-parse", ":a.txt", cwd=td).stdout.strip()
                obj = os.path.join(td, ".git", "objects", blob[:2], blob[2:])
                os.chmod(obj, 0o666)
                os.remove(obj)
                p = subprocess.run([sys.executable, os.path.abspath(__file__), "--staged"], cwd=td, env=genv,
                                   capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=60)
                rc, out = p.returncode, p.stdout
            except Exception:  # noqa: BLE001 - reported as the failing case
                rc = None
        check("a staged file that cannot be read refuses the commit (exit 1, the file named), never a skip",
              rc == 1 and "could not be read" in out and "a.txt" in out)

        # TIER2 L292 (2026-12-09): a --path audit judges each file by its path in ITS OWN repository (the nearest
        # folder above it with a .git entry, a folder or a file). A real tree, scanned by this file as a child: a
        # test file and a helper in a repository's tests/ folder, a seeder, a name holding "test" that is not a test,
        # a submodule-style inner checkout (.git is a file) whose tests/ folder counts against ITS root, an inner
        # checkout that sits inside the outer one's tests/ folder (that folder is above its root and does not
        # count), and an audit started above a tests/ folder that holds a whole repository.
        cases = {"outer/tests/test_ok.py": False, "outer/tests/helper.py": True, "outer/seeds/UserSeeder.php": True,
                 "outer/tests/contest.py": True, "outer/libs/inner/tests/test_inner.py": False,
                 "outer/tests/nested/src/test_z.py": True, "audit/tests/repo/app/test_app.py": True}
        out = ""
        # The same files named on the command line and listed on --stdin (band cc2's fix round, 2026-12-09, the
        # review's M4: only --path was driven, so judging those two modes by the path as given survived).
        outs = {"named files": "", "--stdin": ""}
        with tempfile.TemporaryDirectory() as td:
            try:
                for rel in cases:
                    full = os.path.join(td, *rel.split("/"))
                    os.makedirs(os.path.dirname(full), exist_ok=True)
                    with open(full, "w", encoding="utf-8") as fh:
                        fh.write(_NL + ' = "' + _V12 + '"\n')
                for repo in ("outer", "outer/tests/nested", "audit/tests/repo"):
                    os.makedirs(os.path.join(td, *repo.split("/"), ".git"), exist_ok=True)
                with open(os.path.join(td, "outer", "libs", "inner", ".git"), "w", encoding="utf-8") as fh:
                    fh.write("gitdir: ../../.git/modules/inner\n")
                for top in ("outer", "audit"):
                    p = subprocess.run([sys.executable, os.path.abspath(__file__), "--path", os.path.join(td, top)],
                                       cwd=td, env=genv, capture_output=True, text=True, encoding="utf-8",
                                       errors="replace", timeout=120)
                    out += p.stdout
                files = [os.path.join(td, *rel.split("/")) for rel in cases]
                for mode, args, given in (("named files", files, None),
                                          ("--stdin", ["--stdin"], "\n".join(files) + "\n")):
                    p = subprocess.run([sys.executable, os.path.abspath(__file__), *args], cwd=td, env=genv,
                                       input=given, capture_output=True, text=True, encoding="utf-8",
                                       errors="replace", timeout=120)
                    outs[mode] = p.stdout
            except Exception as exc:  # noqa: BLE001 - reported as the failing case
                out = f"? {type(exc).__name__}"
        got = {rel: (rel + ":1:") in out.replace("\\", "/") for rel in cases}
        check("a --path audit judges each file in its own repository: "
              + ", ".join(f"{rel} {'refused' if want else 'let go'}" for rel, want in cases.items()),
              got == cases)
        for mode, text in outs.items():
            got = {rel: (rel + ":1:") in text.replace("\\", "/") for rel in cases}
            check(f"{mode}: each file is judged in its own repository, as --path judges it", got == cases)
    return ok


# --- I/O --------------------------------------------------------------------------------
# The staged list (fix round, 2026-12-07). It was `git diff --cached --name-only --diff-filter=ACM`
# read as text, and three kinds of staged file were skipped with the hook saying clean: a renamed and
# edited file (R is not in ACM), a non-ASCII file name (git quotes and escapes it, so the read of that
# name failed), and UTF-16 text (its NUL bytes read as binary). Now: --raw -z (names are raw bytes,
# never quoted), --no-renames (a rename arrives as its added path), type changes included, gitlinks
# left out by mode, and each blob is read by its id. A file that cannot be read is a refusal.
class Unreadable(Exception):
    pass


def staged_entries() -> list[tuple[str, str]]:
    """(path, blob id) for every staged added, copied, modified or type-changed file."""
    r = subprocess.run(["git", "diff", "--cached", "--raw", "-z", "--no-renames", "--no-abbrev",
                        "--diff-filter=ACMT"], capture_output=True)
    if r.returncode != 0:
        raise Unreadable("git diff --cached failed")
    parts = r.stdout.split(b"\0")
    out = []
    for meta, raw_path in zip(parts[0::2], parts[1::2]):
        f = meta.lstrip(b":").split()
        if len(f) < 5:
            raise Unreadable("git diff --cached gave a line this scanner does not know")
        if f[1] == b"160000":                    # a submodule's commit, not a file
            continue
        out.append((raw_path.decode("utf-8", "replace"), f[3].decode("ascii")))
    return out


_BOMS = ((b"\xff\xfe\x00\x00", "utf-32"), (b"\x00\x00\xfe\xff", "utf-32"), (b"\xef\xbb\xbf", "utf-8-sig"),
         (b"\xff\xfe", "utf-16"), (b"\xfe\xff", "utf-16"))


def _utf16_without_mark(sample: bytes) -> str | None:
    """utf-16-le or utf-16-be when every second byte of the sample is NUL and the others are not."""
    if len(sample) < 8:
        return None
    even, odd = sample[0::2], sample[1::2]
    e, o = even.count(0) / len(even), odd.count(0) / len(odd)
    if o >= 0.9 and e <= 0.05:
        return "utf-16-le"
    if e >= 0.9 and o <= 0.05:
        return "utf-16-be"
    return None


def decode_text(raw: bytes) -> str | None:
    """The text, decoded by its byte-order mark; None for a binary. TIER2 L295 (2026-12-19): a PDF is a
    binary whatever its first bytes hold (its armoured streams read as hundreds of lines of text); UTF-16
    with no mark is decoded when every second byte is NUL; and a file is a binary by the SHARE of NUL
    bytes in its first 8000 (more than one in a thousand, and more than one), so one stray NUL no longer
    hides a text file. Residue: UTF-32 with no mark is still taken for binary (counted on the clean line)."""
    for bom, enc in _BOMS:
        if raw.startswith(bom):
            return raw.decode(enc, "replace")
    sample = raw[:8000]
    if sample.startswith(b"%PDF-") and (b"endobj" in raw or b"%%EOF" in raw[-2048:]):
        return None
    nuls = sample.count(0)
    if nuls:
        enc = _utf16_without_mark(sample[:len(sample) - len(sample) % 2])
        if enc:
            return raw.decode(enc, "replace")
        if nuls > max(1, len(sample) // 1000):
            return None
    return raw.decode("utf-8", "replace")


def read_blob(blob: str) -> str | None:
    r = subprocess.run(["git", "cat-file", "blob", blob], capture_output=True)
    if r.returncode != 0:
        raise Unreadable("git cat-file failed")
    return decode_text(r.stdout)


def read_text(path: str, use_working: bool) -> str | None:
    """None for a binary; raises Unreadable when the file cannot be read at all."""
    if not use_working:
        try:
            r = subprocess.run(["git", "show", f":{path}"], capture_output=True)
            if r.returncode == 0:
                return decode_text(r.stdout)
        except Exception:
            pass
    try:
        with open(path, "rb") as fh:
            return decode_text(fh.read())
    except Exception as exc:
        raise Unreadable(type(exc).__name__) from None


class RepoRelative:
    """The path a file is JUDGED by (TIER2 L292, 2026-12-09): relative to the nearest folder above it that holds a
    .git entry (a folder, or the file a submodule or a worktree has), so the tests exemption and the seed-path
    exemption read the file's place in its OWN repository, and a tests/ folder above that root never counts. Looked
    up on disk with a cache per folder, never by calling git (the hook's staged paths need none). With no repository
    above a file: relative to the --path root, else the path as given."""

    def __init__(self, fallback_root: str | None = None):
        self.fallback = os.path.abspath(fallback_root) if fallback_root else None
        self.cache: dict[str, str | None] = {}

    def root_of(self, folder: str) -> str | None:
        chain, f, found = [], folder, None
        while True:
            if f in self.cache:
                found = self.cache[f]
                break
            chain.append(f)
            if os.path.exists(os.path.join(f, ".git")):
                found = f
                break
            parent = os.path.dirname(f)
            if parent == f:
                break
            f = parent
        for c in chain:
            self.cache[c] = found
        return found

    def __call__(self, path: str) -> str:
        full = os.path.abspath(path)
        root = self.root_of(os.path.dirname(full)) or self.fallback
        if root is None:
            return path.replace("\\", "/")
        return os.path.relpath(full, root).replace("\\", "/")


def main() -> int:
    argv = sys.argv[1:]
    if "--selftest" in argv:
        print("  secret-scan selftest:")
        ok = selftest()
        print("  " + ("healthy" if ok else "BROKEN"))
        return 0 if ok else 2

    if not selftest(verbose=False):
        print("  secret-scan: DETECTOR SELFTEST FAILED — refusing to vouch for this commit.")
        print("  Run: python tools/secret-scan.py --selftest")
        return 2

    working = "--working" in argv
    named = [a for a in argv if not a.startswith("--")]
    blobs = None                                     # staged mode only: path -> blob id

    if "--path" in argv:
        # Audit mode. The hook never uses this — it scans the bounded staged set — but an
        # audit that takes 10 minutes on a large PHP tree does not get run, so skip the
        # things that cannot hold source-controlled credentials: binaries, media, and
        # anything oversized (a 5 MB minified bundle is not where a secret hides, and
        # regexing it dominates the runtime).
        root = argv[argv.index("--path") + 1]
        skip_d = {".git", "__pycache__", "node_modules", ".venv", "vendor", "dist", "build",
                  "logs", "backups", "uploads", "storage", ".idea", ".pytest_cache"}
        skip_x = {".png", ".jpg", ".jpeg", ".gif", ".ico", ".svg", ".webp", ".pdf", ".zip",
                  ".gz", ".tar", ".mp3", ".mp4", ".wav", ".woff", ".woff2", ".ttf", ".otf",
                  ".pyc", ".exe", ".dll", ".so", ".class", ".jar", ".map", ".bin", ".dat"}
        # Suffix matches, because splitext() sees ".js" in "html5-qrcode.min.js" — the
        # reason a minified bundle got scanned (and flagged) in the first measurement.
        skip_suffix = (".min.js", ".min.css", ".lock", "-lock.json", ".bundle.js")
        MAX = 1_000_000
        paths = []
        judged = RepoRelative(fallback_root=root)
        for dp, dns, fns in os.walk(root):  # not a corpus walk: secrets anywhere matter
            dns[:] = [d for d in dns if d not in skip_d]
            for f in fns:
                fl = f.lower()
                if os.path.splitext(fl)[1] in skip_x or fl.endswith(skip_suffix):
                    continue
                fp = os.path.join(dp, f)
                try:
                    if os.path.getsize(fp) > MAX:
                        continue
                except OSError:
                    continue
                paths.append(fp)
        working = True
    elif "--stdin" in argv:
        paths = [l.strip() for l in sys.stdin.read().splitlines() if l.strip()]
        judged = RepoRelative()
    elif named:
        paths = named
        judged = RepoRelative()
    else:
        judged = None                                # staged paths are repository-relative already
        try:
            staged = staged_entries()
        except Unreadable as exc:
            print(f"  secret-scan: the staged list could not be read ({exc}); refusing to vouch for this commit.")
            return 2
        paths = [p for p, _ in staged]
        blobs = dict(staged)

    n_sec = n_pub = n_files = n_binary = n_unread = 0
    for p in paths:
        try:
            text = read_blob(blobs[p]) if blobs is not None else read_text(p, working)
        except Unreadable as exc:
            n_unread += 1
            print(f"  UNREADABLE  {p}: could not be read ({exc}); a file the gate cannot read is not vouched for")
            continue
        if text is None:
            n_binary += 1
            continue
        n_files += 1
        shown = p.replace("\\", "/")
        rel = judged(p) if judged is not None else shown
        sec, pub = scan(rel, text)
        if rel != shown:                             # judged by its repository path, named by the path given
            sec = [shown + s[len(rel):] for s in sec]
            pub = [shown + s[len(rel):] for s in pub]
        for f in sec:
            n_sec += 1
            print(f"  SECRET  {f}")
        for f in pub:
            n_pub += 1
            print(f"  public  {f}  (not blocking)")

    if n_unread and not n_sec:
        print(f"\n  {n_unread} listed file(s) could not be read. COMMIT REFUSED.")
        return 1
    if n_sec:
        print(f"\n  {n_sec} secret(s) in {n_files} scanned file(s)"
              + (f" and {n_unread} unreadable" if n_unread else "") + ". COMMIT REFUSED.")
        print("  Move the value into Bitwarden and reference it via /secret.")
        print("  False positive? Narrow the rule or widen PLACEHOLDER/IS_PATH in this file (with a selftest case) —")
        print("  do NOT reach for --no-verify, which disables the gate for everything.")
        return 1
    print(f"  secret-scan: clean ({n_files} file(s)"
          + (f", {n_binary} skipped as binary" if n_binary else "")
          + (f", {n_pub} public identifier(s)" if n_pub else "") + ")")
    return 0


# progress: --staged, --stdin and named files finish in a second or two and print one line per finding and
# a total; --path over a large tree prints nothing until its total, so run it in the foreground on one repo.
def _install_filter() -> None:
    """No script prints a secret (founder, 2026-11-29). Installed when this file is RUN, never at import:
    history_keyscan.py loads this module for its UNIVERSAL list. The filter is found beside this file (the
    skills master), in a tools/ folder above it, or in ~/.claude/skills/tools; its folder leaves sys.path
    again at once. FAILS CLOSED: a gate whose output cannot be masked refuses (exit 2, the selftest's code
    for "cannot vouch"), so the pre-commit hook refuses the commit instead of printing unmasked."""
    from pathlib import Path
    here = Path(__file__).resolve()
    cands = [p / "tools" for p in here.parents] + [here.parent, Path.home() / ".claude" / "skills" / "tools"]
    found = [str(p) for p in cands if (p / "secret_filter.py").is_file()][:1]
    sys.path[:0] = found
    try:
        import secret_filter
        secret_filter.install()
    except Exception as exc:  # noqa: BLE001 - any failure to mask is a refusal, never a silent pass
        sys.stderr.write(f"  secret-scan: the secret filter could not be loaded ({type(exc).__name__}); "
                         "refusing to vouch for this commit.\n")
        sys.exit(2)
    finally:
        for p in found:
            if p in sys.path:
                sys.path.remove(p)


if __name__ == "__main__":
    _install_filter()
    sys.exit(main())
