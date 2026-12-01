"""Task 5: /analyze diceless branch — evaluate (5-cumulative) + cube equities.

The crux is the three cube equities. They are derived from the engine's OWN
cube machinery so they are CONSISTENT with cube_decision:

  Match play (matchLength>0): the engine's cube_decision_match compares three
    match-winning-chances — nd=x_mwc(V), dt=x_mwc(2V), dp=mwc(need_a-V,need_b).
    We expose exactly those, converted to doubler-perspective EMG via
    gnubg's MWC->EMG: (2*mwc - mwc_win - mwc_lose)/(mwc_win - mwc_lose), with
    mwc_win=mwc(na-V,nb), mwc_lose=mwc(na,nb-V). By construction dp -> +1.0,
    matching the consumer's "pass = +1 cube" scale.

  Money (matchLength<=0): the engine's cube_decision_money uses a scalar
    live-cube classify (cubeless*1.5 vs 0.5) plus a win<0.75 take point. We
    expose doubler-EMG equities (noDouble=0.5 threshold anchor, doublePass=1.0,
    doubleTake piecewise from 1.5*cubeless and the win take-point) reproducing
    that decision exactly.

The consistency test re-derives the decision from the three equities using
AnalysisOrchestrator::cubeLoss's logic and asserts it AGREES with the engine's
cube_decision across several positions.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

_motor = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor and _motor not in sys.path:
    sys.path.insert(0, _motor)

from contract import analyze_response  # noqa: E402


# --- structured opening, turn=white (own X=O={6:5,8:3,13:5,24:2}) -------------
def _opening_points():
    pts = [0] * 24
    for i, c in {5: 5, 7: 3, 12: 5, 23: 2}.items():
        pts[i] = c
    for i, c in {18: 5, 16: 3, 11: 5, 0: 2}.items():
        pts[i] = -c
    return pts


POS = {"points": _opening_points(), "bar": {"white": 0, "black": 0}, "turn": "white"}


# A lopsided racing position where X is far ahead (double territory).
def _ahead_points():
    # X (white) almost home; O (black) far back -> X strongly favored.
    pts = [0] * 24
    # white home board (indices 0..5 own 1..6)
    for i, c in {0: 3, 1: 3, 2: 3, 3: 3, 4: 2, 5: 1}.items():
        pts[i] = c
    # black still on 24/23 (far from home) -> indices 23,22 (own 1,2 for black)
    pts[23] = -8
    pts[22] = -7
    return pts


AHEAD = {"points": _ahead_points(), "bar": {"white": 0, "black": 0}, "turn": "white"}


# ---------------------------------------------------------------------------
# evaluate: 5-cumulative, win>=gammon>=bg
# ---------------------------------------------------------------------------
def test_diceless_evaluate_len5_cumulative():
    res = analyze_response({**POS, "dice": []})
    e = res["evaluate"]
    assert len(e) == 5
    assert e[0] >= e[1] >= e[2]  # win >= winGammon >= winBG (cumulative ordering)
    assert all(isinstance(x, float) for x in e)


# ---------------------------------------------------------------------------
# cube equities present + proper string shape
# ---------------------------------------------------------------------------
def test_cube_equities_present_and_proper():
    res = analyze_response({**POS, "dice": [], "cube": {"value": 1, "owner": None}})
    eq = res["cube"]["equities"]
    assert {"noDouble", "doubleTake", "doublePass"} <= set(eq)
    assert all(isinstance(eq[k], float) for k in ("noDouble", "doubleTake", "doublePass"))
    proper = res["cube"]["proper"]
    assert isinstance(proper, str) and proper


def test_proper_phrase_maps_engine_decision():
    # proper must be one of the four gnubg phrases BotMoveService parses.
    for pos in (POS, AHEAD):
        res = analyze_response({**pos, "dice": []})
        proper = res["cube"]["proper"].lower()
        assert proper in ("no double", "double, take", "double, pass", "too good")


# ---------------------------------------------------------------------------
# crawford: cube unusable -> proper has no active double
# ---------------------------------------------------------------------------
def test_crawford_no_double():
    res = analyze_response({**POS, "dice": [], "matchLength": 3,
                            "score": {"white": 2, "black": 0}, "crawford": True})
    proper = res["cube"]["proper"]
    assert "double" not in proper or "no" in proper.lower()


# ---------------------------------------------------------------------------
# THE CRUX — consistency: re-derive the decision from the three equities using
# cubeLoss's logic and assert it agrees with the engine's cube_decision.
# ---------------------------------------------------------------------------
def _derive_decision(nd, dt, dp, eps=1e-9):
    """Mirror AnalysisOrchestrator::cubeLoss offer logic (strict tie like engine).

    offer doubles iff min(doubleTake,doublePass) > noDouble; then opp takes iff
    doubleTake <= doublePass (equivalently -doubleTake >= -doublePass).
    """
    double_val = min(dt, dp)
    if double_val > nd + eps:
        return "double-take" if dt <= dp + eps else "double-pass"
    return "no-double"


def _engine_decision(pos):
    import convert
    import tavlatv_server as xs
    X, O = convert.structured_to_own(pos)
    r = xs.analyze(
        X, O,
        int((pos.get("cube") or {}).get("value", 1) or 1),
        0,
        int(pos.get("matchLength", 0) or 0),
        int((pos.get("score") or {}).get(pos.get("turn", "white"), 0) or 0),
        int((pos.get("score") or {}).get(
            "black" if pos.get("turn", "white") == "white" else "white", 0) or 0),
        bool(pos.get("crawford", False)),
    )
    return r["cube_decision"]


def test_cube_equities_consistent_with_engine_money():
    # Money positions: an early no-double (opening) and a clear double (ahead).
    for pos in (POS, AHEAD):
        p = {**pos, "dice": []}
        res = analyze_response(p)
        eq = res["cube"]["equities"]
        derived = _derive_decision(eq["noDouble"], eq["doubleTake"], eq["doublePass"])
        engine = _engine_decision(p)
        if engine == "too-good":
            # too-good is carried by `proper`, not re-derivable from equities.
            assert res["cube"]["proper"].lower() == "too good"
            continue
        assert derived == engine, f"money {pos is AHEAD=} derived={derived} engine={engine}"


def test_cube_equities_consistent_with_engine_match():
    # Match play: opening (no-double) and ahead (double) at 5-point, 0-0.
    for pos in (POS, AHEAD):
        p = {**pos, "dice": [], "matchLength": 5,
             "score": {"white": 0, "black": 0}}
        res = analyze_response(p)
        eq = res["cube"]["equities"]
        # doublePass is normalized to +1 cube stake in match play.
        assert abs(eq["doublePass"] - 1.0) < 1e-9
        derived = _derive_decision(eq["noDouble"], eq["doubleTake"], eq["doublePass"])
        engine = _engine_decision(p)
        if engine == "too-good":
            assert res["cube"]["proper"].lower() == "too good"
            continue
        assert derived == engine, f"match {pos is AHEAD=} derived={derived} engine={engine}"


def test_equity_derivation_fuzz_agrees_with_engine():
    """Direct fuzz of the equity-derivation helpers vs the engine's cube_decision
    over thousands of random (win,gammon,bg,...) tuples — covers all four
    decisions incl. double-pass (which is hard to hand-craft as a board).
    """
    import random

    import tavlatv_analyze as xa
    from contract import _match_cube_equities, _money_cube_equities

    rng = random.Random(1234)
    money_bad = match_bad = money_n = match_n = 0
    for _ in range(8000):
        win = rng.random()
        g = rng.random() * min(win, 0.45)
        bg = rng.random() * g * 0.5
        og = rng.random() * min(1 - win, 0.45)
        obg = rng.random() * og * 0.5

        # money
        cl = 2 * win - 1 + g - og + bg - obg
        eng_m = xa.cube_decision_money(win, g, bg, og, obg)
        if eng_m != "too-good":
            money_n += 1
            eq = _money_cube_equities(cl, win)
            if _derive_decision(eq["noDouble"], eq["doubleTake"], eq["doublePass"]) != eng_m:
                money_bad += 1

        # match
        na = rng.randint(1, 11)
        nb = rng.randint(1, 11)
        V = rng.choice([1, 2, 4])
        eng_x = xa.cube_decision_match(win, g, bg, og, obg, na, nb, V)
        if eng_x != "too-good":
            match_n += 1
            r = {"win": win, "gammon": g, "bg": bg, "opp_gammon": og, "opp_bg": obg}
            eq = _match_cube_equities(_StubXs(xa), r, na, nb, V)
            if _derive_decision(eq["noDouble"], eq["doubleTake"], eq["doublePass"]) != eng_x:
                match_bad += 1

    assert money_bad == 0, f"money mismatches: {money_bad}/{money_n}"
    assert match_bad == 0, f"match mismatches: {match_bad}/{match_n}"
    # sanity: the fuzz actually exercised real decisions
    assert money_n > 1000 and match_n > 1000


class _StubXs:
    """Minimal xs stand-in exposing ._xa for _match_cube_equities."""

    def __init__(self, xa):
        self._xa = xa


def test_gnubgid_passthrough_and_no_hint():
    res = analyze_response({**POS, "dice": [], "gnubgid": "abc"})
    assert res["gnubgid"] == "abc"
    assert "evaluate" in res and "cube" in res
