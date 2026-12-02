"""
fast=True (numpy forward) kalite regresyon kalkani.

70-poz benchmark (bench/benchmark_quality) olcumu: fast=True vs fast=False
(bit-exact) best-move uyumu %100, mean played-loss delta 0.0001, yerel ~3.5x.
Bu test o sonucu birkac cesitli pozisyonda kilitler: fast=True DAIMA fast=False
ile ayni en-iyi hamleyi secer ve equity ~1e-3 icinde kalir (PR-notr).

Calistir:
  TAVLATV_MOTOR_PATH=C:/Users/Master/Desktop/yenimodel pytest tavlatv-motor-service/tests/test_fast_forward.py -v
"""
import os
import sys

import pytest

MOTOR_PATH = os.environ.get("TAVLATV_MOTOR_PATH", r"C:\Users\Master\Desktop\yenimodel")
sys.path.insert(0, MOTOR_PATH)

import tavlatv_server as _xsrv  # noqa: E402

# Cesitli pozisyonlar (own-numbering, X=zar atan): acilis, orta-oyun, bear-off.
_POSITIONS = [
    ({6: 5, 8: 3, 13: 5, 24: 2}, {6: 5, 8: 3, 13: 5, 24: 2}, [3, 1]),   # acilis 3-1
    ({6: 5, 8: 3, 13: 5, 24: 2}, {6: 5, 8: 3, 13: 5, 24: 2}, [6, 5]),   # acilis 6-5
    ({8: 2, 6: 3, 13: 4, 4: 2, 2: 1}, {6: 4, 13: 3, 8: 2, 24: 2}, [5, 2]),  # orta
    ({3: 2, 2: 2, 1: 3}, {4: 2, 3: 1, 1: 2}, [6, 4]),                    # bear-off
    # yuksek-dallanma (fast=True icin en stres bolge: cok aday + 2-ply 21-zar ort.)
    ({6: 5, 8: 3, 13: 5, 24: 2}, {6: 5, 8: 3, 13: 5, 24: 2}, [5, 5]),    # cift zar (dev fan-out)
    ({6: 4, 8: 3, 13: 3, 11: 2, 24: 2}, {6: 4, 8: 3, 13: 3, 11: 2, 24: 2}, [6, 3]),  # orta-contact silahli
]


@pytest.mark.parametrize("X,O,dice", _POSITIONS)
def test_fast_matches_slow_best_move(X, O, dice):
    """fast=True en-iyi hamle = fast=False en-iyi hamle; equity ~1e-3 icinde."""
    slow = _xsrv.analyze_moves(X, O, dice, ply=2, fast=False)
    fast = _xsrv.analyze_moves(X, O, dice, ply=2, fast=True)

    assert slow and fast, "iki yolda da hamle donmeli"
    assert slow[0]["move"] == fast[0]["move"], (
        f"en-iyi hamle sapti: slow={slow[0]['move']} fast={fast[0]['move']}"
    )
    assert abs(slow[0]["equity"] - fast[0]["equity"]) < 1e-3, (
        f"equity sapmasi: {slow[0]['equity']} vs {fast[0]['equity']}"
    )


def test_fast_default_is_slow():
    """Varsayilan (fast arg yok) = fast=False (muhafazakar bit-exact)."""
    X, O, dice = {6: 5, 8: 3, 13: 5, 24: 2}, {6: 5, 8: 3, 13: 5, 24: 2}, [4, 2]
    default = _xsrv.analyze_moves(X, O, dice, ply=2)
    slow = _xsrv.analyze_moves(X, O, dice, ply=2, fast=False)
    assert len(default) == len(slow)
    for a, b in zip(default, slow):
        assert abs(a["equity"] - b["equity"]) < 1e-12
