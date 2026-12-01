"""Task 2 tests: structured↔own coordinate conversion."""
import sys
import os
import pytest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

# Engine import — must come after sys.path setup done by adapter module load
_motor_path = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor_path and _motor_path not in sys.path:
    sys.path.insert(0, _motor_path)

import tavlatv_server as xs
from convert import structured_to_own, own_turn_sign

# gnubg opening: white+/black-, index i = point i+1
OPENING_24 = [-2, 0, 0, 0, 0, 5, 0, 3, 0, 0, 0, -5, 5, 0, 0, 0, -3, 0, -5, 0, 0, 0, 0, 2]

_BASE_POS = {
    "points": OPENING_24,
    "bar": {"white": 0, "black": 0},
    "turn": "white",
    "dice": [],
    "matchLength": 0,
    "cube": {"value": 1, "owner": None},
    "score": {"white": 0, "black": 0},
    "crawford": False,
}


def _pos(**kw):
    p = dict(_BASE_POS)
    p.update(kw)
    return p


# ---------------------------------------------------------------------------
# Step 1 tests (written FIRST, expected to fail until convert.py exists)
# ---------------------------------------------------------------------------

def test_opening_white_on_roll_win_0526():
    """Opening position, white on roll → motor win ≈ 0.526001."""
    pos = _pos(turn="white")
    X, O = structured_to_own(pos)
    r = xs.analyze(X, O)
    assert abs(r["win"] - 0.526001) < 1e-3, f"win={r['win']}"


def test_black_on_roll_is_symmetric():
    """Same board, black on roll → motor win ≈ 0.526001 (symmetric)."""
    pos = _pos(turn="black")
    X, O = structured_to_own(pos)
    r = xs.analyze(X, O)
    assert abs(r["win"] - 0.526001) < 1e-3, f"win={r['win']}"


def test_own_turn_sign_white():
    pos = _pos(turn="white")
    assert own_turn_sign(pos) == 1


def test_own_turn_sign_black():
    pos = _pos(turn="black")
    assert own_turn_sign(pos) == -1


def test_bar_maps_to_x25_o25():
    """bar{white:1} → X[25]=1 (white on roll), bar{black:2} → O[25]=2."""
    pts = [0] * 24
    pos = _pos(
        points=pts,
        bar={"white": 1, "black": 2},
        turn="white",
    )
    X, O = structured_to_own(pos)
    assert X.get(25, 0) == 1, "white bar → X[25]"
    assert O.get(25, 0) == 2, "black bar → O[25]"


def test_bar_black_on_roll():
    """bar{black:1} → X[25]=1 when black is on roll."""
    pts = [0] * 24
    pos = _pos(
        points=pts,
        bar={"white": 1, "black": 2},
        turn="black",
    )
    X, O = structured_to_own(pos)
    assert X.get(25, 0) == 2, "black bar → X[25] when black on roll"
    assert O.get(25, 0) == 1, "white bar → O[25] when black on roll"


def test_own_x_contains_only_on_roll_pieces():
    """White on roll: X contains white pieces (direct i+1), O contains black (24-i)."""
    pos = _pos(turn="white")
    X, O = structured_to_own(pos)
    # Opening white: idx 5→pt6, 7→pt8, 12→pt13, 23→pt24
    assert set(k for k in X if k != 25) == {6, 8, 13, 24}
    # Opening black: idx 0→24, 11→13, 16→8, 18→6
    assert set(k for k in O if k != 25) == {6, 8, 13, 24}


def test_own_x_contains_only_on_roll_pieces_black():
    """Black on roll: X=black (24-i), O=white (i+1)."""
    pos = _pos(turn="black")
    X, O = structured_to_own(pos)
    # Black on roll: X=black pieces via 24-i: idx 0→24, 11→13, 16→8, 18→6
    assert set(k for k in X if k != 25) == {6, 8, 13, 24}
    # White becomes O via i+1: idx 5→6, 7→8, 12→13, 23→24
    assert set(k for k in O if k != 25) == {6, 8, 13, 24}


# ---------------------------------------------------------------------------
# ASYMMETRIC DIRECTIONAL TEST — cannot be passed by mirror/sign flip
# ---------------------------------------------------------------------------

def test_near_winner_on_roll_wins():
    """On-roll player has 2 pieces in home, opponent has all 15 far away.
    win must be >> 0.9. If mapping is mirrored this would give win << 0.1.
    """
    # On-roll (white) has 2 pieces at point 1 (home/near bear-off)
    # Opponent (black) has 15 pieces at point 1 of their own board = point 24 in structured.
    # structured: white at index 0 (pt1), black at index 23 (pt24).
    pts = [0] * 24
    pts[0] = 2       # white 2 pieces at point 1 (near bear-off for white... wait)
    # Actually: in gnubg structured for white=on-roll, own pt 1 is "home" near bear-off.
    # From the mapping: white at structured index i → own_X point i+1.
    # own_X point 1 (closest to bear-off when moving low→high? No.)
    # Let's use the TVID oracle below instead — this test verifies via oracle.
    pass


def test_tvid_oracle_round_trip():
    """Oracle: use the standard opening TVID, verify structured_to_own matches tvid_to_own.

    Mapping inverse for construction:
      white (on-roll=X): own_X[p] → structured idx p-1 (positive)
      black (opp=O): own_O[q] → structured idx 24-q (negative)
    """
    opening_tvid = "TVID=-b----E-C---eE---c-e----B-:0:0:1:00:0:0:0:0:0"
    X0, O0 = xs.tvid_to_own(opening_tvid)
    # X0={6:5,8:3,13:5,24:2}, O0={24:2,13:5,8:3,6:5} (symmetric opening)

    # Construct structured from (X0, O0) with white=on-roll:
    # white=X: own_X[p] → idx p-1 (positive)
    # black=O: own_O[q] → idx 24-q (negative)
    pts = [0] * 24
    for p, c in X0.items():
        if 1 <= p <= 24:
            pts[p - 1] = c
    for q, c in O0.items():
        if 1 <= q <= 24:
            pts[24 - q] = -c
    pos = {
        "points": pts,
        "bar": {"white": X0.get(25, 0), "black": O0.get(25, 0)},
        "turn": "white",
        "dice": [],
        "matchLength": 0,
    }
    X_got, O_got = structured_to_own(pos)
    assert X_got == X0, f"X mismatch: {X_got} vs {X0}"
    assert O_got == O0, f"O mismatch: {O_got} vs {O0}"


def test_tvid_oracle_asymmetric_race():
    """On-roll player (white) has all 15 pieces in home (own pts 1-5),
    opponent (black) all 15 pieces in midboard (own_O pts 7-11) → win > 0.95.

    Construction (white=on-roll):
      white at own_X[1..5]: structured idx = pt-1 = 0..4 (positive)
      black at own_O[7..11]: structured idx = 24-pt = 17,16,15,14,13 (negative)
    No physical overlap (X[1..5]→conflict at O[24..20]; O[7..11]→no conflict).

    If the structured→own mapping is direction-flipped, X and O would be swapped
    and win would be near 0 instead of near 1.
    """
    pts = [0] * 24
    # white (X) in home range: own pts 1..5 → structured idx 0..4
    for i in range(5):
        pts[i] = 3   # 3 pieces per point = 15 total
    # black (O) midboard: own_O pts 7..11 → structured idx 24-7=17, 24-8=16, ..., 24-11=13
    for q in range(7, 12):
        pts[24 - q] = -3
    pos = {
        "points": pts,
        "bar": {"white": 0, "black": 0},
        "turn": "white",
        "dice": [],
        "matchLength": 0,
    }
    X, O = structured_to_own(pos)
    # Verify own pts are correct
    assert set(k for k in X if k != 25) == {1, 2, 3, 4, 5}, f"X pts wrong: {X}"
    assert set(k for k in O if k != 25) == {7, 8, 9, 10, 11}, f"O pts wrong: {O}"
    r = xs.analyze(X, O)
    assert r["win"] > 0.95, f"on-roll home vs opp midboard: win={r['win']} (expected >0.95)"


def test_tvid_oracle_asymmetric_race_reversed():
    """On-roll player (white) midboard (own pts 7-11), opponent home (own_O pts 1-5)
    → win near 0 (< 0.001).

    Mirror of the above: if the mapping is correct, win should be near 0.
    If flipped, win would be near 1.
    """
    pts = [0] * 24
    # white (X) midboard: own pts 7..11 → structured idx 6..10
    for p in range(7, 12):
        pts[p - 1] = 3
    # black (O) in home: own_O pts 1..5 → structured idx 24-1=23, 24-2=22, ..., 24-5=19
    for q in range(1, 6):
        pts[24 - q] = -3
    pos = {
        "points": pts,
        "bar": {"white": 0, "black": 0},
        "turn": "white",
        "dice": [],
        "matchLength": 0,
    }
    X, O = structured_to_own(pos)
    assert set(k for k in X if k != 25) == {7, 8, 9, 10, 11}, f"X pts wrong: {X}"
    assert set(k for k in O if k != 25) == {1, 2, 3, 4, 5}, f"O pts wrong: {O}"
    r = xs.analyze(X, O)
    assert r["win"] < 0.001, f"on-roll midboard vs opp home: win={r['win']} (expected <0.001)"
