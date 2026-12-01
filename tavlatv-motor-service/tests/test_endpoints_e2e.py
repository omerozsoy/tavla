"""Task 10: end-to-end HTTP tests for all POST endpoints.

Real socket via conftest client fixture (ephemeral port, session-scoped).
Tests: /analyze (diced + diceless), /reviewmatch, /matchluck, /analyzematch
       + 401 for each without auth.
"""
import http.client
import json
import os
import sys

import pytest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

_SECRET = os.environ.get("GNUBG_SECRET", "test-secret")
_AUTH = {"x-gnubg-secret": _SECRET}


# Local client with 30s timeout — engine calls can take several seconds even
# at plies=0 on Windows (JIT warmup + lock contention across tests).
# Reuses the same server port as the session-scoped conftest client.
class _SlowClient:
    def __init__(self, port: int):
        self.port = port

    def _request(self, method, path, body=None, headers=None):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=60)
        hdrs = {"Content-Type": "application/json"}
        if headers:
            hdrs.update(headers)
        encoded = json.dumps(body).encode() if body is not None else b""
        conn.request(method, path, body=encoded, headers=hdrs)
        resp = conn.getresponse()
        raw = resp.read()
        resp._body = raw
        resp.json = lambda: json.loads(raw)
        return resp

    def get(self, path, headers=None):
        return self._request("GET", path, headers=headers)

    def post(self, path, json=None, headers=None):
        return self._request("POST", path, body=json, headers=headers)


@pytest.fixture(scope="module")
def client(client):  # shadows session client; wraps same server port in slow client
    return _SlowClient(client.port)

_FIXTURE = os.path.join(os.path.dirname(__file__), "..", "fixtures", "sample.mat")
with open(_FIXTURE, encoding="utf-8") as _f:
    _SAMPLE_MAT = _f.read()


# Opening position in STRUCTURED coords (list of 24 ints; white=+, black=-).
# Derived so structured_to_own yields own X=O={6:5,8:3,13:5,24:2} (opening).
def _opening_pos(dice=None):
    pts = [0] * 24
    for i, c in {5: 5, 7: 3, 12: 5, 23: 2}.items():
        pts[i] = c
    for i, c in {18: 5, 16: 3, 11: 5, 0: 2}.items():
        pts[i] = -c
    pos = {
        "points": pts,
        "bar": {"white": 0, "black": 0},
        "turn": "white",
        "matchLength": 0,
        "score": {"white": 0, "black": 0},
        "cube": {"value": 1},
    }
    if dice is not None:
        pos["dice"] = dice
    return pos


# ---------------------------------------------------------------------------
# /analyze — diced
# ---------------------------------------------------------------------------

def test_analyze_diced_200(client):
    # plies=0 for speed — e2e tests wiring not engine depth
    r = client.post("/analyze", json={**_opening_pos([6, 5]), "plies": 0}, headers=_AUTH)
    assert r.status == 200
    body = r.json()
    assert "result" in body and "hint" in body["result"]


def test_analyze_diceless_200(client):
    r = client.post("/analyze", json=_opening_pos(), headers=_AUTH)
    assert r.status == 200
    body = r.json()
    assert "evaluate" in body and "cube" in body


def test_analyze_no_auth_401(client):
    r = client.post("/analyze", json={})
    assert r.status == 401


# ---------------------------------------------------------------------------
# /reviewmatch
# ---------------------------------------------------------------------------

def test_reviewmatch_200(client):
    # plies=0 for speed — e2e test checks wiring, not engine depth
    r = client.post("/reviewmatch", json={"mat": _SAMPLE_MAT, "plies": 0}, headers=_AUTH)
    assert r.status == 200
    body = r.json()
    assert body.get("ok") is True
    assert isinstance(body.get("log"), list)
    assert len(body["log"]) > 0


def test_reviewmatch_no_auth_401(client):
    r = client.post("/reviewmatch", json={"mat": _SAMPLE_MAT})
    assert r.status == 401


def test_reviewmatch_missing_mat_400(client):
    r = client.post("/reviewmatch", json={}, headers=_AUTH)
    assert r.status == 400


# ---------------------------------------------------------------------------
# /matchluck
# ---------------------------------------------------------------------------

def test_matchluck_selftest_200(client):
    r = client.post("/matchluck", json={"selftest": True}, headers=_AUTH)
    assert r.status == 200
    body = r.json()
    luck = body.get("luck", {})
    assert "p0" in luck and "p1" in luck
    assert "emg_total" in luck["p0"] and "emg_total" in luck["p1"]


def test_matchluck_with_mat_200(client):
    r = client.post("/matchluck", json={"mat": _SAMPLE_MAT}, headers=_AUTH)
    assert r.status == 200
    body = r.json()
    luck = body.get("luck", {})
    assert "p0" in luck and "p1" in luck


def test_matchluck_no_auth_401(client):
    r = client.post("/matchluck", json={"selftest": True})
    assert r.status == 401


# ---------------------------------------------------------------------------
# /analyzematch
# ---------------------------------------------------------------------------

def test_analyzematch_200(client):
    r = client.post("/analyzematch", json={"mat": _SAMPLE_MAT}, headers=_AUTH)
    assert r.status == 200
    body = r.json()
    assert body.get("ok") is True
    assert isinstance(body.get("names"), list) and len(body["names"]) == 2


def test_analyzematch_no_auth_401(client):
    r = client.post("/analyzematch", json={"mat": _SAMPLE_MAT})
    assert r.status == 401


def test_analyzematch_missing_mat_400(client):
    r = client.post("/analyzematch", json={}, headers=_AUTH)
    assert r.status == 400
