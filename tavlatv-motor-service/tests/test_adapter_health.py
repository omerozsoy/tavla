"""Task 1 tests: health + auth skeleton."""
import pytest


def test_make_server_rejects_empty_secret():
    import adapter
    with pytest.raises(ValueError):
        adapter.make_server("")


def test_health_no_secret_ok(client):
    r = client.get("/health")
    assert r.status == 200 and r.json()["ok"] is True and r.json()["service"] == "tavlatv"


def test_protected_requires_secret(client):
    r = client.post("/analyze", json={}, headers={})
    assert r.status == 401


def test_wrong_secret_rejected(client):
    r = client.post("/analyze", json={}, headers={"x-gnubg-secret": "nope"})
    assert r.status == 401


def test_engine_imported(client):
    # motor import edildi: modülde xs mevcut ve analyze çağrılabilir.
    import adapter
    assert hasattr(adapter, "xs") and callable(adapter.xs.analyze)
