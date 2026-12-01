"""
tavlatv-motor-service adapter
HTTP shell wrapping TavlaTVMotor behind auth + a global engine lock.

Endpoints (this file, Task 1):
  GET  /health  — no auth, lock-free → {"ok": true, "service": "tavlatv", "version": ...}
  *    *         — requires x-gnubg-secret header; unknown routes → 404

Later tasks add /analyze, /reviewmatch, etc.
"""
import hmac
import json
import os
import sys
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer
from socketserver import ThreadingMixIn

# ---------------------------------------------------------------------------
# Engine import — path comes from TAVLATV_MOTOR_PATH env
# ---------------------------------------------------------------------------
_motor_path = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor_path and _motor_path not in sys.path:
    sys.path.insert(0, _motor_path)

import tavlatv_server as xs  # noqa: E402  (must come after sys.path insert)

# ---------------------------------------------------------------------------
# Global engine lock — all engine calls serialised (health stays lock-free)
# ponytail: global lock, per-request lock if concurrency matters later
# ---------------------------------------------------------------------------
_GLOBAL_LOCK = threading.Lock()

_VERSION = "1.0"


# ---------------------------------------------------------------------------
# HTTP handler
# ---------------------------------------------------------------------------
class Handler(BaseHTTPRequestHandler):

    # injected by make_server
    _secret: str = ""

    def log_message(self, fmt, *args):  # silence default access log
        pass

    # ---- auth ----------------------------------------------------------------

    def _check_auth(self) -> bool:
        """Return True iff x-gnubg-secret header matches the configured secret."""
        provided = self.headers.get("x-gnubg-secret", "")
        return hmac.compare_digest(provided, self.server._secret)

    # ---- helpers -------------------------------------------------------------

    def _send_json(self, code: int, data: dict):
        body = json.dumps(data).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _require_auth(self) -> bool:
        """Send 401 and return False if auth fails; return True if ok."""
        if not self._check_auth():
            self._send_json(401, {"error": "unauthorized"})
            return False
        return True

    # ---- routing (auth runs BEFORE dispatch) ---------------------------------

    def _dispatch_get(self):
        if self.path == "/health":
            self._send_json(200, {"ok": True, "service": "tavlatv", "version": _VERSION})
            return
        # all other GET paths require auth
        if not self._require_auth():
            return
        self._send_json(404, {"error": "not found"})

    def _read_json_body(self) -> dict:
        length = int(self.headers.get("Content-Length", 0) or 0)
        if not length:
            return {}
        return json.loads(self.rfile.read(length) or b"{}")

    def _dispatch_post(self):
        # Auth is centralised here — task 4+ handlers must NOT re-check auth.
        if not self._require_auth():
            return

        if self.path == "/analyze":
            pos = self._read_json_body()
            dice = pos.get("dice") or []
            if len([d for d in dice if d]) >= 2:
                import contract
                with _GLOBAL_LOCK:
                    res = contract.analyze_response(pos)
                self._send_json(200, res)
                return
            # TODO(Task 5): diceless branch → evaluate + cube decision.
            self._send_json(400, {"error": "diceless /analyze not yet implemented"})
            return

        # future endpoints go here (task 6+)
        self._send_json(404, {"error": "not found"})

    def do_GET(self):  # noqa: N802
        self._dispatch_get()

    def do_POST(self):  # noqa: N802
        self._dispatch_post()


# ---------------------------------------------------------------------------
# Server factory
# ---------------------------------------------------------------------------
class _ThreadingHTTPServer(ThreadingMixIn, HTTPServer):
    """Thread-per-request HTTP server bound to 127.0.0.1."""
    daemon_threads = True

    def __init__(self, server_address, handler_class, secret: str):
        super().__init__(server_address, handler_class)
        self._secret = secret


def make_server(secret: str, port: int | None = None) -> _ThreadingHTTPServer:
    if not secret:
        raise ValueError("secret must not be empty")
    if port is None:
        port = int(os.environ.get("TAVLATV_MOTOR_PORT", "8110"))
    return _ThreadingHTTPServer(("127.0.0.1", port), Handler, secret)


# ---------------------------------------------------------------------------
# Entry point
# ---------------------------------------------------------------------------
if __name__ == "__main__":
    _secret = os.environ.get("GNUBG_SECRET", "")
    if not _secret:
        raise SystemExit("GNUBG_SECRET env var is required")
    _port = int(os.environ.get("TAVLATV_MOTOR_PORT", "8110"))
    srv = make_server(_secret, _port)
    print(f"tavlatv-motor-service listening on 127.0.0.1:{_port}")
    srv.serve_forever()
