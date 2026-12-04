"""Task 9: OFFLINE gnubg fixture diff gate — the independent cross-engine anchor.

Reads the COMMITTED fixtures/analyze_corpus.json (real gnubg values captured
locally via gnubg-cli — see capture_fixtures.py) and diffs the adapter's
analyze_response(pos) against each gnubg record FIELD BY FIELD. Runs with NO
gnubg (pure offline, CI-friendly); needs only TAVLATV_MOTOR_PATH for the engine.

WHY THIS CATCHES COORDINATE BUGS
--------------------------------
gnubg and TavlaTVMotor are DIFFERENT engines (the motor is a bit-exact clone of
XG/TavlaTVMotor, not of gnubg — see INTEGRATION.md). So raw win/gammon/bg
probabilities will NOT agree to a tight tolerance across engines. What a
mirror/direction bug in the structured->own conversion DOES break, and what two
honest engines still AGREE on, is:

  * the BEST MOVE (as a board outcome, notation-independent) for a diced pos;
  * the top-3 best moves as a set of board outcomes;
  * the cube DIRECTION (double vs no-double);
  * the win probability within a loose cross-engine band, AND the motor's own
    bit-exact opening win=0.526001 as a hard regression anchor.

A coordinate flip turns "white plays 8/5 6/5" into a black-perspective move or a
far-side move — the best-move board signature stops matching gnubg's. That is
the anchor. Exact engine-vs-engine equity parity is NOT asserted (it would be
false); see TOL_WIN_CROSS_ENGINE below.
"""
import json
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

_motor = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor and _motor not in sys.path:
    sys.path.insert(0, _motor)

import pytest  # noqa: E402

from contract import analyze_response  # noqa: E402
from convert import board_signature, move_to_steps, structured_to_own  # noqa: E402

FIXTURE = os.path.join(os.path.dirname(__file__), "..", "fixtures", "analyze_corpus.json")

# --- tolerances --------------------------------------------------------------
# Cross-engine win band: two different nets rarely agree below ~0.02 on win;
# 0.06 flags a genuine orientation/contract break while tolerating net drift.
TOL_WIN_CROSS_ENGINE = 0.06
# The motor's OWN bit-exact anchor (INTEGRATION.md) — a hard same-engine gate.
MOTOR_OPENING_WIN = 0.526001
TOL_MOTOR_ANCHOR = 1e-4

# Positions where the motor's bearoff net is known to diverge wildly from gnubg
# on an artificial fully-stacked symmetric race (motor reports win~gammon~0.9998;
# gnubg ~0.669). This is a cross-ENGINE divergence, not a coordinate bug: the
# conversion round-trips bit-exact via the motor's own TVID oracle. Win-band is
# skipped for these; best-move/direction checks still run.
# (2026-12-04: bos. race-white-ahead-diceless'in "motor win~0.9998" farki motor hatasiydi —
# XG oracle ile duzeltildi, artik win 0.669 = XG = gnubg.)
KNOWN_ENGINE_DIVERGENCE: set = set()

# Cube-DIRECTION cross-engine disagreements that are NOT coordinate bugs: a
# borderline match cube where the two engines' cube machinery honestly differ.
# opening-white-match-5-2: gnubg says no-double (margin only -0.045, a near-toss
# cube), the motor's MET-based cube_decision says double. Asserting cross-engine
# agreement on a coin-flip cube is fragile; the adapter's cube equity MAGNITUDE
# is already a documented proxy (contract._money_cube_equities). Direction is
# still asserted on the CLEAR cases (opening no-double, diced race).
# race-white-ahead-diceless: 15'e 15 simetrik bearoff, win 0.669 (XG=gnubg); gnubg DT .477 vs
# ND .473 (marj 0.004) -> yazi-tura kup; eskiden "net double" sayiliyordu cunku motor yaris
# hatasiyla win~1 goruyordu.
KNOWN_CUBE_DIVERGENCE = {"opening-white-match-5-2-diceless", "race-white-ahead-diceless"}


def _load():
    with open(FIXTURE) as f:
        return json.load(f)


def _records():
    return _load()


def _gnubg_move_to_steps(notation):
    """gnubg hint notation -> [{from,to}] (own-numbering, on-roll player).

    Handles chained sub-moves ('bar/21*/15' = bar->21, 21->15) and the hit '*'.
    convert.move_to_steps only splits single 'a/b' tokens, so chaining is
    expanded here. For the on-roll player gnubg's point numbers ARE own-numbering
    (home 1-6, far 19-24), directly comparable to the adapter's candidate steps.
    """
    steps = []
    for token in notation.split():
        token = token.replace("*", "")
        parts = token.split("/")
        for i in range(len(parts) - 1):
            frm = parts[i]
            to = parts[i + 1]
            frm = frm if frm == "bar" else int(frm)
            to = to if to == "off" else int(to)
            steps.append({"from": frm, "to": to})
    return steps


def _sig_of_gnubg_move(X, O, notation):
    return board_signature(X, O, _gnubg_move_to_steps(notation))


def _sig_of_adapter_move(X, O, notation):
    return board_signature(X, O, move_to_steps(notation))


# ---------------------------------------------------------------------------
# Per-record diced + diceless diffs
# ---------------------------------------------------------------------------
DICED = [r for r in _records() if "hint" in r["gnubg"]]
DICELESS = [r for r in _records() if "evaluate" in r["gnubg"]]


def test_corpus_present_and_has_asymmetric():
    recs = _records()
    assert recs, "analyze_corpus.json is empty — run capture_fixtures.py"
    assert sum(1 for r in recs if r.get("asymmetric")) >= 3, \
        "corpus must include asymmetric positions (mirror bugs only show there)"
    assert all("error" not in r["gnubg"] for r in recs), \
        "some gnubg captures errored: " + \
        ",".join(r["label"] for r in recs if "error" in r["gnubg"])


@pytest.mark.parametrize("rec", DICED, ids=[r["label"] for r in DICED])
def test_diced_best_move_matches_gnubg_by_board(rec):
    """Coordinate anchor: adapter's BEST move == gnubg's best move as a BOARD
    outcome (notation-independent). A mirror/direction bug breaks this."""
    pos = rec["pos"]
    X, O = structured_to_own(pos)
    a = analyze_response(pos)
    a_hint = a["result"]["hint"]
    g_hint = rec["gnubg"]["hint"]
    assert a_hint and g_hint, f"{rec['label']}: empty hint list"

    a_best_sig = _sig_of_adapter_move(X, O, a_hint[0]["move"])
    g_best_sig = _sig_of_gnubg_move(X, O, g_hint[0]["move"])
    assert a_best_sig == g_best_sig, (
        f"{rec['label']}: best-move board differs — "
        f"adapter {a_hint[0]['move']} ({a_best_sig}) vs "
        f"gnubg {g_hint[0]['move']} ({g_best_sig})"
    )


@pytest.mark.parametrize("rec", DICED, ids=[r["label"] for r in DICED])
def test_diced_top3_board_overlap(rec):
    """The top-3 best moves (as board outcomes) overlap strongly: at least 2 of
    gnubg's top-3 appear in the adapter's top-3. Guards against a subtler ranking
    skew that a pure best-move check could miss."""
    pos = rec["pos"]
    X, O = structured_to_own(pos)
    a_hint = analyze_response(pos)["result"]["hint"][:3]
    g_hint = rec["gnubg"]["hint"][:3]
    a_sigs = {_sig_of_adapter_move(X, O, c["move"]) for c in a_hint}
    g_sigs = {_sig_of_gnubg_move(X, O, c["move"]) for c in g_hint}
    overlap = len(a_sigs & g_sigs)
    assert overlap >= min(2, len(g_sigs)), (
        f"{rec['label']}: top-3 board overlap {overlap} < 2 — "
        f"adapter {[c['move'] for c in a_hint]} vs gnubg {[c['move'] for c in g_hint]}"
    )


@pytest.mark.parametrize("rec", DICELESS, ids=[r["label"] for r in DICELESS])
def test_diceless_win_within_cross_engine_band(rec):
    """Win probability agrees within the cross-engine band (except the documented
    bearoff-net divergence). gammon/bg are engine-specific nets and NOT asserted."""
    if rec["label"] in KNOWN_ENGINE_DIVERGENCE:
        pytest.skip("documented motor-vs-gnubg bearoff-net divergence")
    a_eval = analyze_response(rec["pos"])["evaluate"]
    g_eval = rec["gnubg"]["evaluate"]
    dw = abs(a_eval[0] - g_eval[0])
    assert dw < TOL_WIN_CROSS_ENGINE, (
        f"{rec['label']}: win Δ={dw:.4f} exceeds cross-engine band "
        f"{TOL_WIN_CROSS_ENGINE} (adapter {a_eval[0]:.4f} vs gnubg {g_eval[0]:.4f}) "
        f"— suspect coordinate/contract break"
    )


@pytest.mark.parametrize("rec", DICELESS, ids=[r["label"] for r in DICELESS])
def test_diceless_cube_direction_matches(rec):
    """Cube DIRECTION parity: if gnubg's proper action is a no-double, the adapter
    must also not-double, and vice-versa. (Equity MAGNITUDES are a documented
    adapter proxy — see contract._money_cube_equities — so magnitudes are NOT
    diffed against gnubg; direction is the contract-meaningful invariant.)"""
    if rec["label"] in KNOWN_CUBE_DIVERGENCE:
        pytest.skip("documented borderline match-cube cross-engine disagreement")
    proper = (rec["gnubg"]["cube"].get("proper") or "").lower()
    if not proper:
        pytest.skip("no gnubg proper-action captured")
    gnubg_doubles = proper.startswith("double") or proper.startswith("redouble") \
        or proper.startswith("too good")
    a_proper = (analyze_response(rec["pos"])["cube"]["proper"] or "").lower()
    adapter_doubles = a_proper.startswith("double") or a_proper.startswith("too good")
    assert adapter_doubles == gnubg_doubles, (
        f"{rec['label']}: cube direction differs — adapter '{a_proper}' vs "
        f"gnubg '{proper}'"
    )


def test_motor_opening_win_bit_exact_anchor():
    """Same-engine hard anchor: the motor's opening win is bit-exact 0.526001
    (INTEGRATION.md). This is NOT a gnubg value — it pins the motor itself so a
    silent engine/path regression is caught independently of cross-engine drift."""
    opening = [-2, 0, 0, 0, 0, 5, 0, 3, 0, 0, 0, -5, 5, 0, 0, 0, -3, 0, -5, 0, 0, 0, 0, 2]
    pos = {"points": opening, "bar": {"white": 0, "black": 0}, "turn": "white",
           "matchLength": 0}
    win = analyze_response(pos)["evaluate"][0]
    assert abs(win - MOTOR_OPENING_WIN) < TOL_MOTOR_ANCHOR, \
        f"motor opening win {win} != {MOTOR_OPENING_WIN} (engine/path regression)"


def test_report_summary(capsys):
    """Field-by-field diff report (brief deliverable 2: N passed/failed + max Δ)."""
    recs = _records()
    lines = []
    n_best_ok = n_best = 0
    n_win_ok = n_win = 0
    max_win_delta = 0.0
    for r in recs:
        pos, g = r["pos"], r["gnubg"]
        X, O = structured_to_own(pos)
        a = analyze_response(pos)
        if "hint" in g:
            n_best += 1
            a_sig = _sig_of_adapter_move(X, O, a["result"]["hint"][0]["move"])
            g_sig = _sig_of_gnubg_move(X, O, g["hint"][0]["move"])
            ok = a_sig == g_sig
            n_best_ok += ok
            lines.append(f"  [diced]    {r['label']:<34} best-move {'OK' if ok else 'DIFF'}")
        if "evaluate" in g:
            dw = abs(a["evaluate"][0] - g["evaluate"][0])
            if r["label"] not in KNOWN_ENGINE_DIVERGENCE:
                n_win += 1
                ok = dw < TOL_WIN_CROSS_ENGINE
                n_win_ok += ok
                max_win_delta = max(max_win_delta, dw)
                lines.append(f"  [diceless] {r['label']:<34} win_delta={dw:.4f} {'OK' if ok else 'DIFF'}")
            else:
                lines.append(f"  [diceless] {r['label']:<34} win_delta={dw:.4f} (divergence, skipped)")
    report = (
        "\n=== gnubg fixture diff gate ===\n"
        f"diced best-move: {n_best_ok}/{n_best} match gnubg by board\n"
        f"diceless win:    {n_win_ok}/{n_win} within {TOL_WIN_CROSS_ENGINE} band, "
        f"max win_delta={max_win_delta:.4f}\n" + "\n".join(lines) + "\n"
    )
    with capsys.disabled():
        print(report)
    assert n_best_ok == n_best, "a diced best-move diverged — see report above"
    assert n_win_ok == n_win, "a diceless win diverged — see report above"
