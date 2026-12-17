#!/usr/bin/env python3
"""Outside-in smoke test of a deployed StudyLoop demo.

Read-only apart from one sign-in and sign-out of the demo learner. Every
check goes through the public origin, the way a visitor's browser does:

 1. health      `/health` answers 200 with database and cache ok
 2. version     it reports the expected version (and release SHA if given)
 3. demo-mode   it runs as the public demo (unless --allow-private)
 4. headers     the sign-in page has an enforced nonce CSP, nosniff, DENY and,
                over HTTPS, HSTS
 5. guarded     `/dashboard` sends a signed-out visitor to `/login`
 6. sign-in     the demo learner signs in through the Livewire form
 7. dashboard   the dashboard shows the learner's demo cohort
 8. review      the learner's review page for that cohort opens
 9. sign-out    signing out ends the session (`/dashboard` → `/login` again)

The password comes from the environment (DEMO_SMOKE_PASSWORD), never from
the command line. Remote URLs must be HTTPS; plain HTTP only for loopback.

    DEMO_SMOKE_PASSWORD=... python3 -B scripts/demo_smoke.py https://demo.example.org \\
        [--expect-version 1.0.0-rc.1] [--expect-release <40-char sha>]

Exit codes: 0 every check passed, 1 a check failed, 2 usage error.
Only the standard library is used.
"""

from __future__ import annotations

import argparse
import html
import http.cookiejar
import ipaddress
import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass

LEARNER = "learner@studyloop.test"
COHORT = "Spring 2027 · Section A"
USER_AGENT = "studyloop-demo-smoke/1"
TIMEOUT = 15

SNAPSHOT = re.compile(r'wire:snapshot="([^"]*)"')
CSRF = re.compile(r'<meta name="csrf-token" content="([^"]+)"')
REVIEW_LINK = re.compile(r'href="([^"]*/cohorts/(\d+)/review)"')


class CheckFailed(Exception):
    pass


@dataclass
class Response:
    status: int
    headers: dict[str, str]
    body: str
    url: str


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):  # noqa: ANN001
        return None


class Client:
    def __init__(self, base: str) -> None:
        self.base = base.rstrip("/")
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.jar), NoRedirect()
        )

    def request(
        self,
        path: str,
        *,
        data: bytes | None = None,
        headers: dict[str, str] | None = None,
    ) -> Response:
        url = self.base + path
        req = urllib.request.Request(url, data=data, method="POST" if data is not None else "GET")
        req.add_header("User-Agent", USER_AGENT)
        for name, value in (headers or {}).items():
            req.add_header(name, value)
        try:
            with self.opener.open(req, timeout=TIMEOUT) as res:
                return Response(res.status, _headers(res.headers), _text(res.read()), url)
        except urllib.error.HTTPError as err:
            return Response(err.code, _headers(err.headers), _text(err.read()), url)
        except (urllib.error.URLError, TimeoutError, OSError) as err:
            reason = getattr(err, "reason", err)
            raise CheckFailed(f"{path}: no answer ({type(reason).__name__})") from None


def _headers(raw) -> dict[str, str]:  # noqa: ANN001
    return {k.lower(): v for k, v in raw.items()} if raw is not None else {}


def _text(raw: bytes) -> str:
    return raw.decode("utf-8", errors="replace")


def redirect_path(res: Response) -> str:
    location = res.headers.get("location", "")
    return urllib.parse.urlsplit(location).path


def csrf_token(page: Response) -> str:
    match = CSRF.search(page.body)
    if not match:
        raise CheckFailed("no CSRF token on the page")
    return html.unescape(match.group(1))


def login_snapshot(page: Response) -> str:
    for raw in SNAPSHOT.findall(page.body):
        snapshot = html.unescape(raw)
        try:
            name = json.loads(snapshot).get("memo", {}).get("name")
        except ValueError:
            continue
        if name == "auth.login":
            return snapshot
    raise CheckFailed("the sign-in form is not on /login")


# --- checks -----------------------------------------------------------------


def check_health(client: Client, state: dict) -> str:
    res = client.request("/health", headers={"Accept": "application/json"})
    if res.status != 200:
        raise CheckFailed(f"/health answered {res.status}")
    try:
        body = json.loads(res.body)
    except ValueError:
        raise CheckFailed("/health did not answer JSON") from None
    if body.get("status") != "ok" or body.get("checks") != {"database": "ok", "cache": "ok"}:
        raise CheckFailed(f"/health reports {body.get('status')!r} {body.get('checks')!r}")
    state["health"] = body
    return "database and cache ok"


def check_version(client: Client, state: dict, args: argparse.Namespace) -> str:
    body = state["health"]
    version = body.get("version")
    if not isinstance(version, str) or not version:
        raise CheckFailed("/health reports no version")
    if args.expect_version and version != args.expect_version:
        raise CheckFailed(f"version {version!r}, expected {args.expect_version!r}")
    release = body.get("release") or ""
    if args.expect_release and release != args.expect_release:
        raise CheckFailed(f"release {release[:12]!r}, expected {args.expect_release[:12]!r}")
    return f"{version} {release[:12]}".strip()


def check_demo_mode(state: dict, args: argparse.Namespace) -> str:
    public = state["health"].get("public_demo") is True
    if not public and not args.allow_private:
        raise CheckFailed("the site is not running as the public demo")
    return "public demo" if public else "not a public demo (allowed)"


def check_headers(client: Client, state: dict) -> str:
    res = client.request("/login")
    if res.status != 200:
        raise CheckFailed(f"/login answered {res.status}")
    state["login_page"] = res
    csp = res.headers.get("content-security-policy", "")
    problems = []
    script_src = next(
        (d.strip() for d in csp.split(";") if d.strip().startswith("script-src ")), ""
    )
    if "'nonce-" not in script_src or "'unsafe-inline'" in script_src:
        problems.append("script-src without a nonce or with 'unsafe-inline'")
    if "frame-ancestors 'none'" not in csp:
        problems.append("no frame-ancestors 'none'")
    if res.headers.get("x-content-type-options", "").lower() != "nosniff":
        problems.append("no nosniff")
    if res.headers.get("x-frame-options", "").upper() != "DENY":
        problems.append("X-Frame-Options is not DENY")
    if client.base.startswith("https://") and "max-age=" not in res.headers.get(
        "strict-transport-security", ""
    ):
        problems.append("no HSTS over HTTPS")
    if problems:
        raise CheckFailed("; ".join(problems))
    return "CSP, nosniff, DENY" + (", HSTS" if client.base.startswith("https://") else "")


def check_guarded(client: Client, _state: dict) -> str:
    res = client.request("/dashboard")
    if res.status not in (302, 303) or redirect_path(res) != "/login":
        raise CheckFailed(f"signed out /dashboard answered {res.status} → {redirect_path(res)!r}")
    return "signed out → /login"


def check_sign_in(client: Client, state: dict, password: str) -> str:
    page = state["login_page"]
    token = csrf_token(page)
    payload = {
        "_token": token,
        "components": [
            {
                "snapshot": login_snapshot(page),
                "updates": {"email": LEARNER, "password": password},
                "calls": [{"path": "", "method": "login", "params": []}],
            }
        ],
    }
    res = client.request(
        "/livewire/update",
        data=json.dumps(payload).encode(),
        headers={
            "Content-Type": "application/json",
            "Accept": "application/json",
            "X-Livewire": "1",
            "X-CSRF-TOKEN": token,
        },
    )
    if res.status != 200:
        raise CheckFailed(f"sign-in request answered {res.status}")
    try:
        effects = json.loads(res.body)["components"][0]["effects"]
    except (ValueError, KeyError, IndexError, TypeError):
        raise CheckFailed("sign-in answer is not a Livewire response") from None
    redirect = effects.get("redirect") if isinstance(effects, dict) else None
    if not isinstance(redirect, str) or urllib.parse.urlsplit(redirect).path != "/dashboard":
        raise CheckFailed("the demo learner could not sign in (wrong password or reset pending?)")
    return f"{LEARNER} signed in"


def check_dashboard(client: Client, state: dict) -> str:
    res = client.request("/dashboard")
    if res.status != 200:
        raise CheckFailed(f"/dashboard answered {res.status} after sign-in")
    if html.escape(COHORT) not in res.body and COHORT not in res.body:
        raise CheckFailed("the dashboard does not show the demo cohort")
    state["dashboard"] = res
    return f"shows {COHORT!r}"


def check_review(client: Client, state: dict) -> str:
    match = REVIEW_LINK.search(state["dashboard"].body)
    if not match:
        raise CheckFailed("the dashboard has no review link")
    path = urllib.parse.urlsplit(html.unescape(match.group(1))).path
    res = client.request(path)
    if res.status != 200:
        raise CheckFailed(f"{path} answered {res.status}")
    return f"{path} opens"


def check_sign_out(client: Client, state: dict) -> str:
    token = csrf_token(state["dashboard"])
    res = client.request(
        "/logout",
        data=urllib.parse.urlencode({"_token": token}).encode(),
        headers={"Content-Type": "application/x-www-form-urlencoded"},
    )
    if res.status not in (302, 303):
        raise CheckFailed(f"/logout answered {res.status}")
    after = client.request("/dashboard")
    if after.status not in (302, 303) or redirect_path(after) != "/login":
        raise CheckFailed("the session still works after signing out")
    return "session ended"


# --- runner -----------------------------------------------------------------


def is_loopback(host: str | None) -> bool:
    if host is None:
        return False
    if host == "localhost":
        return True
    try:
        return ipaddress.ip_address(host).is_loopback
    except ValueError:
        return False


def parse_args(argv: list[str] | None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("url", help="public origin of the demo, e.g. https://demo.example.org")
    parser.add_argument("--expect-version", help="version /health must report")
    parser.add_argument("--expect-release", help="commit SHA /health must report")
    parser.add_argument(
        "--allow-private",
        action="store_true",
        help="do not require public demo mode (a local or staging check)",
    )
    return parser.parse_args(argv)


def main(argv: list[str] | None = None, env: dict[str, str] | None = None) -> int:
    args = parse_args(argv)
    env = os.environ if env is None else env

    parts = urllib.parse.urlsplit(args.url)
    if parts.scheme not in ("http", "https") or not parts.hostname or parts.path not in ("", "/"):
        print("demo-smoke: the URL must be an origin like https://demo.example.org",
              file=sys.stderr)
        return 2
    if parts.scheme == "http" and not is_loopback(parts.hostname):
        print("demo-smoke: remote demos must be checked over https", file=sys.stderr)
        return 2
    password = env.get("DEMO_SMOKE_PASSWORD", "")
    if not password:
        print("demo-smoke: set DEMO_SMOKE_PASSWORD", file=sys.stderr)
        return 2

    client = Client(f"{parts.scheme}://{parts.netloc}")
    state: dict = {}
    checks = [
        ("health", lambda: check_health(client, state)),
        ("version", lambda: check_version(client, state, args)),
        ("demo-mode", lambda: check_demo_mode(state, args)),
        ("headers", lambda: check_headers(client, state)),
        ("guarded", lambda: check_guarded(client, state)),
        ("sign-in", lambda: check_sign_in(client, state, password)),
        ("dashboard", lambda: check_dashboard(client, state)),
        ("review", lambda: check_review(client, state)),
        ("sign-out", lambda: check_sign_out(client, state)),
    ]

    passed = 0
    for name, check in checks:
        try:
            detail = check()
        except CheckFailed as exc:
            # Later checks build on earlier ones; stop at the first failure.
            print(f"FAIL {name}: {exc}")
            print(f"demo-smoke: {passed}/{len(checks)} checks passed")
            return 1
        print(f"ok   {name}: {detail}")
        passed += 1

    print(f"demo-smoke: {passed}/{len(checks)} checks passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
