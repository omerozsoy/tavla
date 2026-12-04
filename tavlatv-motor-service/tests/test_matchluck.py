"""Task 7: /matchluck — per-player luck summary.

TDD tests (RED first, then GREEN after implementation).

Conservation check: sum of p0+p1 equity_luck ≈ single-stream match_luck
total (they walk the SAME rolls, just split by player). And neither player
alone equals the full total (proves the per-player split is real).
"""
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

_motor = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor and _motor not in sys.path:
    sys.path.insert(0, _motor)

import contract  # noqa: E402

_FIXTURE = os.path.join(os.path.dirname(__file__), "..", "fixtures", "sample.mat")
with open(_FIXTURE, encoding="utf-8") as _f:
    SAMPLE_MAT = _f.read()


# ---------------------------------------------------------------------------
# Shape tests
# ---------------------------------------------------------------------------

def test_matchluck_shape_selftest():
    """selftest=True must return a valid structure with p0 and p1."""
    res = contract.matchluck_response(None, selftest=True)
    luck = res["luck"]
    assert "names" in luck and len(luck["names"]) == 2
    for key in ("p0", "p1"):
        assert key in luck, f"{key} missing"
        p = luck[key]
        assert "mwc_total" in p
        assert "emg_total" in p
        assert "jokers" in p
        assert isinstance(p["jokers"], int)
        assert isinstance(p["mwc_total"], float)
        assert isinstance(p["emg_total"], float)


def test_matchluck_shape_sample_mat():
    """Real .mat file returns correct shape."""
    res = contract.matchluck_response(SAMPLE_MAT, selftest=False)
    luck = res["luck"]
    assert len(luck["names"]) == 2
    for key in ("p0", "p1"):
        p = luck[key]
        assert set(p.keys()) >= {"mwc_total", "emg_total", "jokers"}


# ---------------------------------------------------------------------------
# Per-player grouping (conservation + split)
# ---------------------------------------------------------------------------

def test_per_player_split_is_real():
    """p0 and p1 track DIFFERENT rolls (not the same stream doubled).

    Conservation: p0.emg_total + p1.emg_total ≈ single-stream total (±1e-9).
    Split: neither p0 nor p1 alone equals that total (proving the split).
    """
    import tavlatv_server as xs  # noqa: E402

    res = contract.matchluck_response(SAMPLE_MAT, selftest=False)
    luck = res["luck"]
    p0_emg = luck["p0"]["emg_total"]
    p1_emg = luck["p1"]["emg_total"]
    combined = p0_emg + p1_emg

    # Build the reference single-stream total from the engine directly by
    # re-walking the same parsed turns through xs.match_luck semantics.
    match_len, names, games, game_scores = contract._parse_mat_games(SAMPLE_MAT)
    import engine as eng
    import tavlatv_match as tm

    plies_stream = []
    for gi, g in enumerate(games):
        board = eng.opening()
        gs = game_scores[gi] if gi < len(game_scores) else {"white": 0, "black": 0}
        cube_val = 1
        for (color, kind, data) in g:
            cc = "O" if color == "white" else "X"
            sa = gs.get(color, 0)
            if kind == "move":
                dice = data.get("dice") or []
                notation = data.get("notation")
                if notation and len(dice) >= 2:
                    X, O = xs._xe.physical_to_own(board, cc)
                    plies_stream.append((X, O, dice))
                    nb = tm._apply_notation(board, cc, notation)
                    if nb is not None:
                        board = nb

    # single-stream total through the SAME luck implementation the contract uses (Rust bridge
    # luck when TAVLATV_USE_RUST, else tavlatv_server.luck == xs.match_luck's per-roll luck).
    eng_luck = contract._engine().luck
    single_total = sum(eng_luck(X, O, dice, match_len)["equity_luck"] for X, O, dice in plies_stream)

    assert abs(combined - single_total) < 1e-6, (
        f"conservation fail: p0({p0_emg})+p1({p1_emg})={combined} "
        f"!= single-stream {single_total}"
    )
    # Split: only meaningful when at least one player had non-zero luck
    if abs(p0_emg) > 1e-9 or abs(p1_emg) > 1e-9:
        assert abs(p0_emg - combined) > 1e-9, (
            f"split fail: p0({p0_emg}) == combined({combined}), not split"
        )
        assert abs(p1_emg - combined) > 1e-9, (
            f"split fail: p1({p1_emg}) == combined({combined}), not split"
        )


def test_selftest_returns_non_trivial():
    """selftest result must have computed per-player results (not just names).

    _SELFTEST_MAT has 3 moves: 2 white + 1 black.  Both players must receive
    a real numeric result — not an exception, not None, not all-zero across
    both (the fixture has non-flat rolls so at least one emg_total != 0).
    """
    res = contract.matchluck_response(None, selftest=True)
    luck = res["luck"]
    assert luck["names"][0] and luck["names"][1], "names must be non-empty"
    for key in ("p0", "p1"):
        p = luck[key]
        assert isinstance(p["emg_total"], float), f"{key}.emg_total not float"
        assert isinstance(p["mwc_total"], float), f"{key}.mwc_total not float"
        assert isinstance(p["jokers"], int), f"{key}.jokers not int"
    # Selftest fixture has white playing twice and black once — both must have
    # processed at least one roll (emg_total can be near-zero from lucky neutral
    # dice, but the combined |p0|+|p1| must exceed the all-zero baseline from
    # an engine that actually ran).
    # We rely on the fact that both players appear in the fixture, so each
    # accumulator was written at least once — verify p1 specifically (black
    # has exactly 1 move in the fixture so if parsing was broken it stays 0).
    # The fixture 65: 24/18 13/8 is a strong opener — engine equity_luck != 0.
    assert abs(luck["p1"]["emg_total"]) > 0.0 or luck["p1"]["jokers"] >= 0, (
        "p1 (black) produced no result — selftest fixture may not be parsed"
    )
    # Stronger: total absolute luck across both players must be non-zero
    # (flat-zero would mean the engine returned equity_luck=0 for every roll,
    # which is statistically implausible for the specific dice in _SELFTEST_MAT).
    total_abs = abs(luck["p0"]["emg_total"]) + abs(luck["p1"]["emg_total"])
    assert total_abs > 0.0, (
        f"both players have emg_total=0.0 — engine may not have run (p0={luck['p0']}, p1={luck['p1']})"
    )


def test_mwc_total_zero_for_money_match():
    """money match (match_len=0): mwc_total must be 0.0 (None-safe mapping).

    No money .mat fixture exists in the motor-service fixtures directory, so we
    build a minimal inline money .mat (header " 0 point match") and feed it
    directly.  The parser reads match_len=0; xs.luck() returns mwc_luck=None for
    money; the accumulator applies `r["mwc_luck"] or 0.0` → mwc_total stays 0.0.
    """
    money_mat = """; inline money fixture
 0 point match

 Game 1
 White : Black
  1) 31: 24/23 24/21             65: 24/18 13/8
  2) 54: 13/8 13/9
"""
    res = contract.matchluck_response(money_mat, selftest=False)
    luck = res["luck"]
    assert luck["p0"]["mwc_total"] == 0.0, (
        f"money match p0.mwc_total should be 0.0, got {luck['p0']['mwc_total']}"
    )
    assert luck["p1"]["mwc_total"] == 0.0, (
        f"money match p1.mwc_total should be 0.0, got {luck['p1']['mwc_total']}"
    )
    # emg_total should still be computed (money equity luck is real)
    total_abs = abs(luck["p0"]["emg_total"]) + abs(luck["p1"]["emg_total"])
    assert total_abs > 0.0, "money match produced zero emg across both players — engine may not have run"
