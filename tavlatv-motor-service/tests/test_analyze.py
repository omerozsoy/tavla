"""Task 4: /analyze diced branch — hint list + steps + played.loss.

Coordinate note (the crux): pos["playedSteps"] arrives in gnubg-STRUCTURED
coordinates — from/to are 0-based structured point *indices* (0..23) or the
literals 'bar'/'off' (confirmed against MatBuilder::applySteps and
MoveNotation::render). They are converted to OWN points with the SAME per-point
mapping structured_to_own uses: white own=i+1, black own=24-i. The on-roll
player's steps become X steps, matched to candidates via board_signature.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

# Engine path from env (adapter does this at runtime; tests mirror it).
_motor = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor and _motor not in sys.path:
    sys.path.insert(0, _motor)

from contract import analyze_response  # noqa: E402


# --- structured opening, turn=white -----------------------------------------
# Derived so structured_to_own yields own X=O={6:5,8:3,13:5,24:2}:
#   white (+) at indices {5,7,12,23}; black (-) at indices {0,11,16,18}.
def _opening_points():
    pts = [0] * 24
    for i, c in {5: 5, 7: 3, 12: 5, 23: 2}.items():
        pts[i] = c
    for i, c in {18: 5, 16: 3, 11: 5, 0: 2}.items():
        pts[i] = -c
    return pts


POS = {"points": _opening_points(), "bar": {"white": 0, "black": 0}, "turn": "white"}

# Suboptimal played move 13/7 13/8 in STRUCTURED (0-based white) indices:
#   own 13 -> index 12, own 7 -> index 6, own 8 -> index 7.
SUBOPTIMAL_STEPS = [{"from": 12, "to": 6}, {"from": 12, "to": 7}]
S = SUBOPTIMAL_STEPS

# Bar-entry position: white has a checker on the bar, turn=white.
BAR_POS = {
    "points": _opening_points(),
    "bar": {"white": 1, "black": 0},
    "turn": "white",
}


def test_analyze_diced_shape_and_sort():
    res = analyze_response({**POS, "dice": [6, 5], "plies": 2})
    h = res["result"]["hint"]
    assert h and all("steps" in c and "move" in c for c in h)
    assert all(h[i]["equity"] >= h[i + 1]["equity"] for i in range(len(h) - 1))
    assert h[0]["eqdiff"] == 0 and all(c["eqdiff"] >= 0 for c in h)
    assert len(h[0]["details"]["probs"]) == 5


def test_probs_cumulative_ordering():
    res = analyze_response({**POS, "dice": [6, 5], "plies": 0})
    probs = res["result"]["hint"][0]["details"]["probs"]
    # gnubg-style cumulative nets: win >= winGammon >= winBG
    assert probs[0] >= probs[1] >= probs[2]


def test_played_loss_money_is_equity_diff():
    res = analyze_response(
        {**POS, "dice": [6, 5], "matchLength": 0, "playedSteps": SUBOPTIMAL_STEPS}
    )
    assert res["played"] is not None
    assert res["played"]["loss"] > 0
    # loss must equal best.equity - that candidate's equity exactly
    hint = res["result"]["hint"]
    played_move = res["played"]["move"]
    cand = next(c for c in hint if c["move"] == played_move)
    assert abs(res["played"]["loss"] - (hint[0]["equity"] - cand["equity"])) < 1e-9


def test_played_loss_match_is_emg_not_raw():
    money = analyze_response(
        {**POS, "dice": [6, 5], "matchLength": 0, "playedSteps": S}
    )["played"]["loss"]
    match = analyze_response(
        {
            **POS,
            "dice": [6, 5],
            "matchLength": 7,
            "score": {"white": 0, "black": 0},
            "playedSteps": S,
        }
    )["played"]["loss"]
    assert match != money  # EMG scale differs from raw money equity


def test_bar_entry_produces_hint():
    res = analyze_response({**BAR_POS, "dice": [6, 5]})
    assert res["result"]["hint"]  # bar-entry moves were generated


def test_no_played_steps_returns_none():
    res = analyze_response({**POS, "dice": [6, 5]})
    assert res["played"] is None


def test_diag_present():
    res = analyze_response({**POS, "dice": [6, 5], "plies": 2})
    assert res["diag"]["plies_used"] == 2
    assert isinstance(res["diag"]["response_ms"], int)
