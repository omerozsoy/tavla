"""gnubg Cl2CfMoney port (contract._money_cubeful): textbook money cube anchors."""
import os, sys
sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import contract as c  # noqa: E402


def test_money_cube_model():
    m = dict(win=0.7, gammon=0.0, bg=0.0, opp_gammon=0.0, opp_bg=0.0)
    # gammonless race, centered, x=1 (fully live): TP=.2 CP=.8 -> p=.7 interior: -1+2*(.5/.6)=0.6667
    assert abs(c._money_live(1, 1, .7, 0) - (-1 + 2 * .5 / .6)) < 1e-12
    # x=0 -> cubeless 2p-1
    assert abs(c._money_cubeful(m, 0, 0.0) - 0.4) < 1e-12
    eq = c._money_cube_equities_cf(dict(win=0.72, gammon=0.0, bg=0.0, opp_gammon=0.0, opp_bg=0.0), 0, 0.68)
    assert eq["doubleTake"] > eq["noDouble"] and eq["doubleTake"] < 1.0
    eq = c._money_cube_equities_cf(dict(win=0.60, gammon=0.0, bg=0.0, opp_gammon=0.0, opp_bg=0.0), 0, 0.68)
    assert eq["doubleTake"] < eq["noDouble"], eq   # 60%: no double
    eq = c._money_cube_equities_cf(dict(win=0.85, gammon=0.0, bg=0.0, opp_gammon=0.0, opp_bg=0.0), 0, 0.68)
    assert eq["doubleTake"] > 1.0, eq              # 85%: pass


def test_cube_model_matches_gnubg_0ply():
    """gnubg 1.08 0-ply diceless /analyze (125898 g0, contact, centered cube 1):
    (probs rounded to 3dp -> tol 5e-3; full-precision probe worst 5e-4) probs 0.800 0.046 0.001 - 0.200 0.017 0.000 -> 3pt 0-0: ND .927 DT 1.358; money (Jacoby): ND .904 DT 1.108."""
    r = dict(win=0.800, gammon=0.046, bg=0.001, opp_gammon=0.017, opp_bg=0.0)
    m = c._match_cube_equities(None, r, 3, 3, 1, 0, 0.76)
    assert abs(m["noDouble"] - 0.927) < 5e-3 and abs(m["doubleTake"] - 1.358) < 5e-3, m
    if c._MONEY_JACOBY:
        mo = c._money_cube_equities_cf(r, 0, 0.76)
        assert abs(mo["noDouble"] - 0.904) < 5e-3 and abs(mo["doubleTake"] - 1.108) < 5e-3, mo
