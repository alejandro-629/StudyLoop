"""Tests for scripts/demo_smoke.py against a small stand-in for the app.

Run from the repository root: python3 -B -m unittest discover -s scripts/tests
"""

import html
import importlib.util
import io
import json
import sys
import threading
import unittest
from contextlib import redirect_stderr, redirect_stdout
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

SCRIPT = Path(__file__).resolve().parents[1] / "demo_smoke.py"
spec = importlib.util.spec_from_file_location("demo_smoke", SCRIPT)
demo_smoke = importlib.util.module_from_spec(spec)
sys.modules["demo_smoke"] = demo_smoke  # dataclasses look the module up
spec.loader.exec_module(demo_smoke)

PASSWORD = "a-demo-password-of-24ch"
SHA = "0123456789abcdef0123456789abcdef01234567"
CSP = "default-src 'self'; script-src 'self' 'nonce-abc'; frame-ancestors 'none'"


class FakeApp:
    """Behaviour the stand-in server follows; tests change one thing each."""

    def __init__(self) -> None:
        self.health = {
            "status": "ok",
            "checks": {"database": "ok", "cache": "ok"},
            "queue": "redis",
            "version": "1.0.0-rc.1",
            "release": SHA,
            "public_demo": True,
        }
        self.csp = CSP
        self.redirect_after_login = "http://host/dashboard"
        self.logout_ends_session = True
        self.sessions: set[str] = set()
        self.seen_passwords: list[str] = []


def handler_for(app: FakeApp):
    snapshot = json.dumps({"data": {"email": "", "password": ""}, "memo": {"name": "auth.login"}})

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):  # noqa: ANN002
            pass

        def signed_in(self) -> bool:
            cookie = self.headers.get("Cookie", "")
            return any(f"session={s}" in cookie for s in app.sessions)

        def send(self, status: int, body: str = "", headers: dict | None = None) -> None:
            data = body.encode()
            self.send_response(status)
            for name, value in (headers or {}).items():
                self.send_header(name, value)
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)

        def do_GET(self) -> None:  # noqa: N802
            if self.path == "/health":
                self.send(200, json.dumps(app.health), {"Content-Type": "application/json"})
            elif self.path == "/login":
                page = (
                    '<meta name="csrf-token" content="tok">'
                    f'<div wire:snapshot="{html.escape(snapshot)}"></div>'
                )
                headers = {"X-Content-Type-Options": "nosniff", "X-Frame-Options": "DENY"}
                if app.csp:
                    headers["Content-Security-Policy"] = app.csp
                self.send(200, page, headers)
            elif self.path == "/dashboard":
                if not self.signed_in():
                    self.send(302, "", {"Location": "http://host/login"})
                    return
                body = (
                    '<meta name="csrf-token" content="tok2">'
                    "<p>Spring 2027 · Section A</p>"
                    '<a href="http://host/cohorts/1/review">Review</a>'
                )
                self.send(200, body)
            elif self.path == "/cohorts/1/review":
                self.send(200 if self.signed_in() else 302, "review")
            else:
                self.send(404)

        def do_POST(self) -> None:  # noqa: N802
            length = int(self.headers.get("Content-Length", "0"))
            body = self.rfile.read(length).decode()
            if self.path == "/livewire/update":
                payload = json.loads(body)
                password = payload["components"][0]["updates"]["password"]
                app.seen_passwords.append(password)
                effects = {}
                headers = {}
                if password == PASSWORD and app.redirect_after_login:
                    effects["redirect"] = app.redirect_after_login
                    app.sessions.add("s1")
                    headers["Set-Cookie"] = "session=s1; Path=/"
                response = {"components": [{"snapshot": "{}", "effects": effects}]}
                self.send(200, json.dumps(response), headers)
            elif self.path == "/logout":
                if app.logout_ends_session:
                    app.sessions.clear()
                self.send(302, "", {"Location": "http://host/"})
            else:
                self.send(404)

    return Handler


class DemoSmokeTest(unittest.TestCase):
    def setUp(self) -> None:
        self.app = FakeApp()
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), handler_for(self.app))
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.url = f"http://127.0.0.1:{self.server.server_address[1]}"

    def tearDown(self) -> None:
        self.server.shutdown()
        self.server.server_close()

    def run_smoke(self, *args: str, password: str = PASSWORD) -> tuple[int, str]:
        out, err = io.StringIO(), io.StringIO()
        env = {"DEMO_SMOKE_PASSWORD": password} if password else {}
        with redirect_stdout(out), redirect_stderr(err):
            code = demo_smoke.main([self.url, *args], env=env)
        return code, out.getvalue() + err.getvalue()

    def test_every_check_passes_on_a_healthy_demo(self) -> None:
        code, output = self.run_smoke("--expect-version", "1.0.0-rc.1", "--expect-release", SHA)
        self.assertEqual(code, 0, output)
        self.assertIn("demo-smoke: 9/9 checks passed", output)
        self.assertEqual(self.app.sessions, set())

    def test_degraded_health_fails_first(self) -> None:
        self.app.health["checks"]["database"] = "fail"
        code, output = self.run_smoke()
        self.assertEqual(code, 1)
        self.assertIn("FAIL health", output)
        self.assertEqual(self.app.seen_passwords, [])

    def test_wrong_version_or_release_fails(self) -> None:
        code, output = self.run_smoke("--expect-version", "1.0.0")
        self.assertEqual(code, 1)
        self.assertIn("FAIL version", output)
        code, output = self.run_smoke("--expect-release", "f" * 40)
        self.assertEqual(code, 1)
        self.assertIn("FAIL version", output)

    def test_private_site_needs_allow_private(self) -> None:
        self.app.health["public_demo"] = False
        code, output = self.run_smoke()
        self.assertEqual(code, 1)
        self.assertIn("FAIL demo-mode", output)
        code, output = self.run_smoke("--allow-private")
        self.assertEqual(code, 0, output)

    def test_weak_csp_fails_the_headers_check(self) -> None:
        for csp in ("", "script-src 'self' 'unsafe-inline'; frame-ancestors 'none'",
                    "script-src 'self' 'nonce-x'"):
            with self.subTest(csp=csp):
                self.app.csp = csp
                code, output = self.run_smoke()
                self.assertEqual(code, 1)
                self.assertIn("FAIL headers", output)

    def test_wrong_password_fails_the_sign_in(self) -> None:
        code, output = self.run_smoke(password="not-the-demo-password")
        self.assertEqual(code, 1)
        self.assertIn("FAIL sign-in", output)
        self.assertNotIn("not-the-demo-password", output)

    def test_redirect_elsewhere_is_not_a_sign_in(self) -> None:
        self.app.redirect_after_login = "http://host/login"
        code, output = self.run_smoke()
        self.assertEqual(code, 1)
        self.assertIn("FAIL sign-in", output)

    def test_a_session_that_survives_sign_out_fails(self) -> None:
        self.app.logout_ends_session = False
        code, output = self.run_smoke()
        self.assertEqual(code, 1)
        self.assertIn("FAIL sign-out", output)

    def test_unreachable_demo_fails_without_a_traceback(self) -> None:
        self.server.shutdown()
        self.server.server_close()
        code, output = self.run_smoke()
        self.assertEqual(code, 1)
        self.assertIn("FAIL health: /health: no answer", output)
        # tearDown shuts a running server down again.
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), handler_for(self.app))
        threading.Thread(target=self.server.serve_forever, daemon=True).start()


class UsageTest(unittest.TestCase):
    def run_main(self, argv: list[str], env: dict[str, str]) -> tuple[int, str]:
        err = io.StringIO()
        with redirect_stderr(err), redirect_stdout(io.StringIO()):
            code = demo_smoke.main(argv, env=env)
        return code, err.getvalue()

    def test_remote_plain_http_is_refused(self) -> None:
        code, err = self.run_main(["http://demo.example.org"], {"DEMO_SMOKE_PASSWORD": "x"})
        self.assertEqual(code, 2)
        self.assertIn("https", err)

    def test_url_must_be_an_origin(self) -> None:
        for url in ("ftp://demo.example.org", "https://demo.example.org/login", "demo.example.org"):
            with self.subTest(url=url):
                code, _ = self.run_main([url], {"DEMO_SMOKE_PASSWORD": "x"})
                self.assertEqual(code, 2)

    def test_password_is_required(self) -> None:
        code, err = self.run_main(["https://demo.example.org"], {})
        self.assertEqual(code, 2)
        self.assertIn("DEMO_SMOKE_PASSWORD", err)

    def test_loopback_hosts(self) -> None:
        self.assertTrue(demo_smoke.is_loopback("localhost"))
        self.assertTrue(demo_smoke.is_loopback("127.0.0.2"))
        self.assertTrue(demo_smoke.is_loopback("::1"))
        self.assertFalse(demo_smoke.is_loopback("demo.example.org"))
        self.assertFalse(demo_smoke.is_loopback("10.0.0.1"))


if __name__ == "__main__":
    unittest.main()
