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
