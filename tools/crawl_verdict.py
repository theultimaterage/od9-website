#!/usr/bin/env python3
"""What the deploy says when its post-deploy route crawl exits non-zero (TIER2 L365).

route_crawl.py exits 0 clean, 1 when a route returned 5xx (or a fatal no crawled route
explains), 2 when it could not reach its config or the error log, and 3 when it crashed.
Only 1 is a verdict on a route. Until 2026-12-10 tools/prod-deploy.py read EVERY non-zero
code as "A ROUTE IS RETURNING 5xx": that day's deploy ran the crawl under WSL, the crawl
died on its first import (it looked for the secret filter in the WSL home), and the deploy
reported a 5xx that a by-hand crawl found nowhere (CLEAN over 106 routes).

  python tools/crawl_verdict.py --selftest [--crawl PATH/TO/route_crawl.py]

The selftest maps every code, then runs the REAL crawl on a config that makes it crash and
requires the code it exits with to read as "could not run", never as a 5xx.
"""
# progress: none needed; --selftest maps four codes and runs one crawl that crashes at once (a few seconds)
from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path


def crawl_failure(rc: int) -> str | None:
    """The deploy's last words for the crawl's exit code; None when the crawl was clean."""
    if rc == 0:
        return None
    if rc == 1:
        return ("DEPLOYED, BUT A ROUTE IS RETURNING 5xx. The files are already live "
                "— fix forward, or roll back from the backup named above.")
    return ("DEPLOYED, BUT THE ROUTE CRAWL COULD NOT RUN (exit %d): no route was judged, and this is not a "
            "5xx. Read the crawl's own lines above, then run it by hand from the repo root on Windows: "
            "python ~/.claude/skills/route-crawl/route_crawl.py" % rc)


def selftest(crawl: Path) -> int:
    ok = True

    def case(passed, label: str) -> None:
        nonlocal ok
        ok = ok and bool(passed)
        print(("  ok      " if passed else "  FAILED  ") + label)

    case(crawl_failure(0) is None, "exit 0 is clean: nothing to say")
    case("RETURNING 5xx" in (crawl_failure(1) or ""), "exit 1 is the 5xx verdict")
    case(all("COULD NOT RUN" in (crawl_failure(c) or "") and "RETURNING 5xx" not in (crawl_failure(c) or "")
             for c in (2, 3, 120, -9)), "exits 2, 3, 120 and -9 say the crawl could not run, never that a route 5xx'd")
    if not crawl.is_file():
        case(False, f"the real route_crawl.py is at {crawl}")
    else:
        with tempfile.TemporaryDirectory() as td:
            (Path(td) / ".claude").mkdir()
            (Path(td) / ".claude" / "route-crawl-config.json").write_text(
                json.dumps(["a list where an object belongs: the crawl crashes on it"]), encoding="utf-8")
            p = subprocess.run([sys.executable, str(crawl), "--root", td], capture_output=True, text=True,
                               encoding="utf-8", errors="replace", timeout=120, stdin=subprocess.DEVNULL)
        said = crawl_failure(p.returncode) or ""
        case(p.returncode not in (0, 1) and "COULD NOT RUN" in said,
             f"the real crawl, crashing, exits {p.returncode} and the deploy says it could not run")
    print("crawl verdict selftest: " + ("PASS" if ok else "FAIL"))
    return 0 if ok else 1


def main(argv: list[str]) -> int:
    if "--selftest" not in argv:
        print(__doc__)
        return 0
    default = Path(os.environ.get("CLAUDE_SKILLS_DIR") or Path.home() / ".claude" / "skills") / "route-crawl" / "route_crawl.py"
    crawl = Path(argv[argv.index("--crawl") + 1]) if "--crawl" in argv else default
    return selftest(crawl)


if __name__ == "__main__":
    import pathlib  # no script prints a secret (founder, 2026-11-29)
    _sf = [p / "tools" for p in pathlib.Path(__file__).resolve().parents] + [pathlib.Path.home() / ".claude" / "skills" / "tools"]
    _sf += sorted(pathlib.Path("/mnt").glob("*/Users/*/.claude/skills/tools"))  # WSL: the Windows home
    sys.path[:0] = [str(p) for p in _sf if (p / "secret_filter.py").is_file()][:1]
    try:
        import secret_filter; secret_filter.install()
    except ImportError:
        sys.stderr.write("secret_filter.py not found: this script's output is not filtered\n")
    sys.exit(main(sys.argv[1:]))
