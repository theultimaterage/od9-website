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
ENGLISH_WORDS = re.compile(r"PASSED|PASSES|(?:BY|COM)PASS(?!W(?:OR)?D)|TOKENI[SZ]E", re.I)


def names_a_secret(name: str) -> bool:
    """True when the name holds a secret word outside the listed English words, in either case."""
    return bool(SECRET_WORD.search(ENGLISH_WORDS.sub("_", name)))

# Template and example files (.example, .sample, .dist, .template) are scanned like any other
# file (TIER2 L49, 2026-12-07). Until then a file named so was skipped WHOLE, vendor shapes
# included, so a real password in .env.template or a real token in config.example.php passed.
# Now the value shapes always apply there, and the name rules apply with the placeholder
# exemptions every file gets (an empty value, your-..., changeme, <...>, ${...}).

PLACEHOLDER = re.compile(
    r"(?:^$|^\$|^`|your[_-]|^my[_-]|generate|match[_-]the|change[_-]?me|example|placeholder"
    r"|replace|todo|^xxx|dummy|sample|fake|^none$|^null$|getenv|\$_ENV|\$_SERVER|\$GLOBALS"
    r"|\$\{|\$\(|process\.env|os\.environ|<.+>|\.\.\.|\{|^test|mock|abc123|deadbeef|123456"
    # `^test` is anchored, so it missed sq0csp-test-secret in SquareOAuthTest.php — a
    # fixture the gate would have blocked every commit to. Match test/fake markers
    # anywhere in the value, which is where they actually appear in seeded credentials.
    r"|[-_]test[-_]|test[-_]secret|[-_]fake[-_]|not[-_]a[-_]real"
    # A value that says it is not used (the engine's SquareOAuth.php hands the SDK a required token
    # argument on the OAuth path, where no access token exists). TIER2 L49's first old-against-new run.
    r"|^unused[-_])", re.I)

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
NAMES_A_THING_CAMEL = re.compile(r"(?<=[a-z0-9])(?:Name|Field|Header|Param|Cookie|Prefix|Label|Status|Log)$")
NAMES_A_STATE = re.compile(r"_(?:STATUS|LOG)$", re.I)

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
MYSQL_LINE = re.compile(r"\b(?:mysql|mariadb|mysqldump|mariadb-dump)\b", re.I)
# Space before -p, so `--platform` and `-platform` do not read as a password flag.
MYSQL_PFLAG = re.compile(r"(?:^|\s)-p['\"]?([^\s'\"]{8,})")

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
UNIVERSAL = [
    ("square production app secret", re.compile(r"\bsq0csp-[A-Za-z0-9_\-]{20,}")),
    ("square sandbox app secret",    re.compile(r"\bsq0csb-[A-Za-z0-9_\-]{20,}")),
    ("square access token",          re.compile(r"\b(?:EAAA[A-Za-z0-9_\-]{25,}|sq0atp-[A-Za-z0-9_\-]{20,})")),
    ("AWS access key id",            re.compile(r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b")),
    ("PEM private key",              re.compile(r"-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----")),
    ("Stripe key",                   re.compile(r"\b[rs]k_(?:live|test)_[0-9a-zA-Z]{16,}\b")),
    ("GitHub token",                 re.compile(r"\bgh[posru]_[0-9A-Za-z]{30,}\b")),
    ("GitHub fine-grained token",    re.compile(r"\bgithub_pat_[A-Za-z0-9_]{20,}")),
    ("GitLab token",                 re.compile(r"\bglpat-[A-Za-z0-9_\-]{20,}")),
    ("Slack token",                  re.compile(r"\bxox[abposr]-[0-9A-Za-z-]{10,}\b")),
    ("Google API key",               re.compile(r"\bAIza[0-9A-Za-z_\-]{35}\b")),
    ("Google OAuth access token",    re.compile(r"\bya29\.[0-9A-Za-z_\-]{20,}")),
    ("Meta access token",            re.compile(r"\bEAA[A-Za-z0-9]{20,}")),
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
CURL_LINE = re.compile(r"\bcurl\b", re.I)
CURL_USER = re.compile(r"""(?:^|(?<=[\s"'=(\[,`]))(?:-[A-Za-z]{0,6}[uU](\s*)|--(?:proxy-)?user(?:\s+|=))"""
                       r"""['"]?([A-Za-z0-9_.@$\-{}]+):([^\s'"\x00-\x1f\x7f\ufffd]+)""")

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
        seen = set()
        for label, rx in rules:
            for m in rx.finditer(line):
                name, val = m.group(1), m.group(2)
                if not names_a_secret(name):
                    continue
                if not val or PLACEHOLDER.search(val) or is_lint_marker(val):
                    continue
                if SHORT_DIGITS.match(val.strip()):
                    continue
                if (label == "env assign" and SHELL_PATH.search(path) and ARRAY_ASSIGN.match(line, m.end(1))
                        and array_of_words(line[m.end(1) + 2:])):
                    continue
                if label == "code assign" and inside_literal(line, m.start(1), line[m.start(2) - 1], val):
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
                # A name the old upper-case rule never read (lower or mixed case), in a test or
                # fixture path, or in prose (a note, a TIER2 line): test files carry made-up values
                # under such names by the dozen (secret = "...", api_key="..." in fifteen fleet
                # test files) and notes put a quoted sentence after a secret word and a colon. Upper-case names there
                # are judged as before, and vendor shapes and curl -u always. Residue: a real secret
                # with no vendor shape under a lower- or mixed-case name in a tests/ or fixtures/
                # path or in a .md/.txt/.rst file. That is wider than test data: the reviewer counted
                # 126 ordinary source files under matching paths (a seeder class under seeds/, a config
                # under test/), and a --path audit from above a tests/ folder exempts everything under
                # it. The folder name is anchored at a path segment (selftest: src/contest/ is read).
                if name != name.upper() and (FIXTURE_PATH.search(path) or PROSE_PATH.search(path)):
                    continue
                # An unquoted shell value shaped like a call is another language's code inside a shell
                # file (a Python heredoc: token=str(os.getpid())+uuid4().hex). Only in .sh/.bash files;
                # a .env file may hold a password with a parenthesis and is judged as before. Narrowed
                # in the fix round (2026-12-07): it took ANY unquoted paren and said "Residue: none in
                # valid shell", which was false (bash accepts a backslash-escaped paren in an unquoted
                # value, and a heredoc body is not shell at all). Now only the call shape: an
                # identifier, an opening paren, a closing paren later. Residue: a secret that itself
                # starts with letters and an opening paren and holds a closing paren later.
                if (label == "env assign" and SHELL_PATH.search(path) and line[m.start(2) - 1] not in "'\""
                        and CALL_SHAPE.match(val)):
                    continue
                if NAMES_A_THING.search(name) or NAMES_A_THING_CAMEL.search(name) or NAMES_A_STATE.search(name):
                    continue
                if echoes_own_name(name, val) or NAMES_A_VARIABLE.match(val.strip()):
                    continue
                if label == "code assign" and IS_PATH.search(val):
                    continue
                if (name, val) in seen:
                    continue
                seen.add((name, val))
                # No "NAME = " in the finding: the output filter reads that as an assignment and
                # masks the rest of the line, length included.
                secrets.append(f"{path}:{i}: {label} {show_name(name)}, {redact(val)}")

        if MYSQL_LINE.search(line):
            for m in MYSQL_PFLAG.finditer(line):
                val = m.group(1)
                if not PLACEHOLDER.search(val):
                    secrets.append(f"{path}:{i}: mysql -p flag, {redact(val)}")

        for m in CURL_USER.finditer(line):
            glued, user, val = m.group(1) == "", m.group(2), m.group(3)
            if glued and not CURL_LINE.search(line):      # -uUSER:PASS, -suUSER:PASS: a line that names curl
                continue
            if len(user) == 1 and val[:1] in "\\/":        # -u "C:\path": a drive letter, not a user
                continue
            if not PLACEHOLDER.search(val) and not CURL_WORD.match(val):
                secrets.append(f"{path}:{i}: curl -u with a password, {redact(val)}")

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

    # redact() prints no character of a value, under every rule that reports one.
    v = (_HIDDEN * 3)[:14]
    planted = [
        ("env assign", ".env", _J(["DB_PASS", "WORD"]) + "=" + v),
        ("code assign", "a.py", _J(["DB_PASS", "WORD"]) + ' = "' + v + '"'),
        ("php define", "a.php", "define('" + _J(["DB_", "PASS"]) + "', '" + v + "');"),
        ("php putenv", "a.php", "putenv('" + _J(["API_", "TOKEN"]) + "=" + v + "');"),
        ("mysql -p", "a.sh", "mysql -u root -p" + v + " db"),
        ("curl -u", "a.sh", "curl -u admin:" + v + " https://x.invalid"),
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

    # Text with a byte-order mark is read, whatever its encoding; a real binary is not (fix round).
    body = "APP=demo\n" + _J(["DB_PASS", "WORD"]) + "=" + _J(["realvalue", "12345"]) + "\n"
    for enc in ("utf-16", "utf-16-be", "utf-32", "utf-8-sig"):
        raw = body.encode(enc)
        if enc == "utf-16-be":
            raw = b"\xfe\xff" + raw
        text = decode_text(raw)
        check(f"{enc} text is decoded and its plant refused", text is not None and bool(scan(".env", text)[0]))
    check("a binary (a NUL early, no byte-order mark) is skipped", decode_text(b"\x89PNG\r\n\x1a\n\x00\x00") is None)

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


def decode_text(raw: bytes) -> str | None:
    """The text, decoded by its byte-order mark; None for a binary (a NUL in the first 8000 bytes of a
    file with no byte-order mark). Residue: UTF-16 or UTF-32 text with no byte-order mark, and a text
    file holding a stray NUL early on, are taken for binary (counted on the clean line)."""
    for bom, enc in _BOMS:
        if raw.startswith(bom):
            return raw.decode(enc, "replace")
    if b"\0" in raw[:8000]:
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
    elif named:
        paths = named
    else:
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
        sec, pub = scan(p.replace("\\", "/"), text)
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
