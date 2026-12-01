"""
pytest fixtures: starts real adapter server on an ephemeral port,
returns a thin http.client wrapper.
"""
import os
import sys
import json
import threading
import http.client
import pytest

# Make the service dir importable
sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))


class _Client:
    def __init__(self, port: int):
        self.port = port

    def _request(self, method: str, path: str, body=None, headers: dict | None = None):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=5)
        hdrs = {"Content-Type": "application/json"}
        if headers:
            hdrs.update(headers)
        encoded = json.dumps(body).encode() if body is not None else b""
        conn.request(method, path, body=encoded, headers=hdrs)
        resp = conn.getresponse()
        raw = resp.read()
        resp._body = raw

        def _json():
            return json.loads(raw)

        resp.json = _json
        return resp

    def get(self, path, headers: dict | None = None):
        return self._request("GET", path, headers=headers)

    def post(self, path, json=None, headers: dict | None = None):
        return self._request("POST", path, body=json, headers=headers)


@pytest.fixture(scope="session")
def client():
    import socket
    import adapter

    # pick an ephemeral port
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        port = s.getsockname()[1]

    secret = os.environ.get("GNUBG_SECRET", "test-secret")
    srv = adapter.make_server(secret, port=port)
    t = threading.Thread(target=srv.serve_forever, daemon=True)
    t.start()
    yield _Client(port)
    srv.shutdown()
