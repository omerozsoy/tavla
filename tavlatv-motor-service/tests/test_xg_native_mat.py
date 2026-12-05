"""Regression: XG-native .mat exports capitalise 'Bar'/'Off' and write 'Cannot Move' for a dance.

The authoritative PR parser used to only accept lowercase 'bar'/'off'; int('Bar') raised, which
made _notation_steps throw and _plan_game drop the rest of the game -> wildly low PR on any
XG-exported match (our own MatSerializer emits lowercase, so the 40-match xg2mat harness never
exercised this -> blind spot). These tests lock the fix with no engine dependency.
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from contract import (  # noqa: E402
    _apply_our_steps,
    _initial_pos,
    _mat_entry,
    _notation_steps,
    _parse_mat_games,
    _pt_index,
)


def test_pt_index_accepts_capitalised_bar_off():
    assert _pt_index("white", "Bar") == "bar"
    assert _pt_index("black", "Bar") == "bar"
    assert _pt_index("white", "Off") == "off"
    assert _pt_index("black", "Off") == "off"
    # lowercase still works
    assert _pt_index("white", "bar") == "bar"
    assert _pt_index("white", "off") == "off"


def test_notation_steps_capital_bar_off_no_throw():
    assert _notation_steps("white", "Bar/24 18/13")  # enter from bar
    assert _notation_steps("black", "5/Off 4/Off")   # bear off


def test_mat_entry_cannot_move_is_dance():
    kind, data = _mat_entry("63: Cannot Move")
    assert kind == "move"
    assert data["notation"] == ""  # empty -> _plan_game treats as dance, no analysis, no break


# A two-game XG-native snippet (capital Bar/Off, Cannot Move, Doubles/Takes). Every move must
# replay; before the fix the first 'Bar' broke each game after its opening.
_XG_MAT = """﻿; [Site "Test"]
7 point match

 Game 1
 P1 : 0                                 P2 : 0
  1) 62: 24/18 13/11                    64: 24/14*
  2) 51: Bar/24 18/13                   43: 14/10 13/10
  3) 63: Cannot Move                    33: 8/5(2) 6/3(2)
  4) 54: Bar/20 13/8                    Doubles => 2
  5)  Takes                             51: 13/8 6/5
  6) 65: 20/9                           21: 24/23 13/11
 Game 2
 P1 : 0                                 P2 : 2
  1) 31: 8/5 6/5                        52: 24/22 13/8
  2) 44: 24/20(2) 13/9(2)               66: Cannot Move
  3) 53: 13/8 13/10                     61: 24/18 8/7
"""


def test_xg_native_mat_replays_every_move():
    match_len, _names, games, _scores = _parse_mat_games(_XG_MAT)
    assert match_len == 7
    assert len(games) == 2
    replayed = 0
    for gm in games:
        pos = _initial_pos()
        for color, kind, data in gm:
            if kind != "move":
                continue
            nt = data["notation"]
            if not nt:  # dance
                replayed += 1
                continue
            steps = _notation_steps(color, nt)  # must not raise on capital Bar/Off
            pts, bar = _apply_our_steps(pos["points"], pos["bar"], steps, color)
            pos["points"], pos["bar"] = pts, bar
            replayed += 1
    # G1 = 10 moves (incl. the Cannot-Move dance), G2 = 6 -> 16 total. Before the fix each game
    # broke at its first capital 'Bar', scoring only a 2-4 move prefix.
    assert replayed == 16
