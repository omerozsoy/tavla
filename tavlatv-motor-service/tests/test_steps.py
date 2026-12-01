"""Task 3 tests: move notation → steps + board_signature.

Engine notation observed (fmt_move from engine.py):
  '24/18 18/13'   — combined two-step move (space-separated)
  'bar/22 13/11'  — bar entry
  '6/off 6/2'     — bear-off
  hit example:    'frm/to*' (asterisk appended to target, NO space before *)

board_signature: internal adapter tool — deterministic, collision-free for distinct boards.
Two notations reaching the same resulting board must produce the SAME signature.
"""
import sys
import os
import pytest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from convert import move_to_steps, board_signature


# ---------------------------------------------------------------------------
# move_to_steps
# ---------------------------------------------------------------------------

def test_parse_two_step_move():
    """'24/18 18/13' → [{from:24,to:18},{from:18,to:13}]"""
    steps = move_to_steps("24/18 18/13")
    assert steps == [{"from": 24, "to": 18}, {"from": 18, "to": 13}]


def test_parse_bar_entry():
    """'bar/22' → [{from:'bar',to:22}]"""
    steps = move_to_steps("bar/22")
    assert steps == [{"from": "bar", "to": 22}]


def test_parse_bear_off():
    """'6/off' → [{from:6,to:'off'}]"""
    steps = move_to_steps("6/off")
    assert steps == [{"from": 6, "to": "off"}]


def test_parse_hit():
    """'24/18* 18/13' — asterisk stripped, same step structure."""
    steps = move_to_steps("24/18* 18/13")
    assert steps == [{"from": 24, "to": 18}, {"from": 18, "to": 13}]


def test_parse_hit_target_only():
    """'bar/22*' — bar entry with hit."""
    steps = move_to_steps("bar/22*")
    assert steps == [{"from": "bar", "to": 22}]


def test_parse_combined_single_string():
    """'24/13' — engine can emit combined move as single token with implied intermediate."""
    # This is a single /24/13 move: one step from 24 to 13 directly
    steps = move_to_steps("24/13")
    assert steps == [{"from": 24, "to": 13}]


# Real engine notation observed: bar/22 13/11
def test_parse_bar_entry_real_engine():
    """Real engine notation: 'bar/22 13/11'."""
    steps = move_to_steps("bar/22 13/11")
    assert steps == [{"from": "bar", "to": 22}, {"from": 13, "to": 11}]


# Real engine notation observed: 6/off 6/2
def test_parse_bearoff_real_engine():
    """Real engine notation: '6/off 6/2'."""
    steps = move_to_steps("6/off 6/2")
    assert steps == [{"from": 6, "to": "off"}, {"from": 6, "to": 2}]


# ---------------------------------------------------------------------------
# board_signature
# ---------------------------------------------------------------------------

def _opening_X():
    return {6: 5, 8: 3, 13: 5, 24: 2}


def _opening_O():
    return {6: 5, 8: 3, 13: 5, 24: 2}


def test_same_board_different_notations_same_signature():
    """'24/13' vs '24/18 18/13' reach identical board → same signature."""
    X = _opening_X()
    O = _opening_O()

    steps_combined = move_to_steps("24/13")
    steps_split = move_to_steps("24/18 18/13")

    sig1 = board_signature(X, O, steps_combined)
    sig2 = board_signature(X, O, steps_split)
    assert sig1 == sig2, f"combined={sig1!r} split={sig2!r}"


def test_different_moves_different_signature():
    """'24/18 13/8' and '24/18 18/13' are distinct moves → different signatures."""
    X = _opening_X()
    O = _opening_O()

    sig1 = board_signature(X, O, move_to_steps("24/18 13/8"))
    sig2 = board_signature(X, O, move_to_steps("24/18 18/13"))
    assert sig1 != sig2


def test_signature_deterministic():
    """Same inputs always produce the same string."""
    X = _opening_X()
    O = _opening_O()
    steps = move_to_steps("24/18 18/13")
    assert board_signature(X, O, steps) == board_signature(X, O, steps)


def test_hit_sends_opponent_to_bar():
    """A hit step removes opponent blot from point and increments O[bar]."""
    # X blot on 20, O blot on 20 — X hits it
    X = {20: 1, 8: 3, 13: 4, 6: 5}
    O = {20: 1, 8: 3, 13: 4, 6: 5}

    # X plays 24/20* (hitting), represented as step {from:24,to:20} — hit implicit from board
    # Actually here X doesn't have 24, so use a step X has: 20 isn't a source; let's use a hit step:
    # X has checker on 23, O blot on 20 — X plays 23/20*
    X2 = {23: 1, 8: 3, 13: 4, 6: 5}
    O2 = {20: 1, 8: 3, 13: 4, 6: 5}
    steps = [{"from": 23, "to": 20}]  # hits O blot on 20
    sig = board_signature(X2, O2, steps)

    # After hit: O[20] gone, O[bar] = 1
    # Verify by computing expected sig manually
    X_exp = dict(X2)
    X_exp[23] = X_exp.get(23, 0) - 1
    if X_exp[23] == 0:
        del X_exp[23]
    X_exp[20] = X_exp.get(20, 0) + 1
    O_exp = dict(O2)
    del O_exp[20]  # hit
    O_exp[25] = O_exp.get(25, 0) + 1  # sent to bar (key 25)

    expected_sig = board_signature(X_exp, O_exp, [])
    assert sig == expected_sig, f"hit sig={sig!r} expected={expected_sig!r}"


def test_bar_entry_step():
    """Step from 'bar' removes from X[25], adds to X[target]."""
    X = {25: 1, 8: 3, 13: 4, 6: 5}
    O = {6: 5, 8: 3, 13: 5, 24: 2}
    steps = [{"from": "bar", "to": 22}]
    sig = board_signature(X, O, steps)

    X_exp = {8: 3, 13: 4, 6: 5, 22: 1}  # bar cleared, 22 added
    sig_exp = board_signature(X_exp, O, [])
    assert sig == sig_exp


def test_bearoff_step():
    """Step to 'off' removes piece from X board (no addition needed)."""
    X = {1: 2, 2: 3, 3: 3, 4: 2, 5: 3, 6: 2}
    O = {6: 5, 8: 3, 13: 5, 24: 2}
    steps = [{"from": 6, "to": "off"}]
    sig = board_signature(X, O, steps)

    X_exp = {1: 2, 2: 3, 3: 3, 4: 2, 5: 3, 6: 1}
    sig_exp = board_signature(X_exp, O, [])
    assert sig == sig_exp
