"""Task 6: /reviewmatch — move-by-move log that is the AUTHORITATIVE PR source.

The log entries are consumed by PHP AnalysisOrchestrator::prFromReviewLog to
produce checker_pr / cube_pr. This test ships a FAITHFUL Python port of that
PHP method (pr_from_review_log) and asserts the motor-adapter's reviewmatch log
feeds it to the expected PR on a fixed fixture (parity guard).

EXPECTED_WHITE_PR derivation (documented, reproducible):
  fixtures/sample.mat is a 1-point match. White (Alice) plays the opening 3-1
  as a splitting blunder (24/23 24/21) instead of making the 5-point (8/5 6/5);
  at gnubg plies=2 (= motor ply 3, match-EMG ranking) that is an EMG loss of 0.12771.
  Her 2nd move (13/8 13/9 on a 5-4) loses 0.00212 to 23/18 18/14. Both are real
  (>=2 cands, spread >= OBVIOUS, loss <= CHK_LOSS_MAX) so chkDec=2:
      PR = (0.12771 + 0.00212) / 2 * 500 = 32.46
  (2026-12-04: was 31.64 before the XG-oracle engine fixes + ply/EMG mapping.)
  Plausible: one clear opening blunder on an otherwise clean 2-decision game
  lands in the ~30 PR range (intermediate). Bob has one tiny error (0.0162),
  PR ~8 (expert) — not asserted here, white is the parity anchor.
"""
import math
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

_CUBE_FIXTURE = os.path.join(os.path.dirname(__file__), "..", "fixtures", "sample_cube_score.mat")
with open(_CUBE_FIXTURE, encoding="utf-8") as _f:
    CUBE_SCORE_MAT = _f.read()

EXPECTED_WHITE_PR = 32.46


# ---------------------------------------------------------------------------
# FAITHFUL port of AnalysisOrchestrator::prFromReviewLog + ::cubeLoss (PHP).
# Constants verbatim from the PHP class (OBVIOUS/CHK_LOSS_MAX/CUBE_EQ_SANE/
# CUBE_LOSS_MAX/MIN_CUBE_DECISIONS). This is the PR parity oracle.
# ---------------------------------------------------------------------------
OBVIOUS = 0.001
CHK_LOSS_MAX = 3.0
CUBE_EQ_SANE = 3.0
CUBE_LOSS_MAX = 3.0
MIN_CUBE_DECISIONS = 1


def _cube_loss(chosen, no_double, double_take, double_pass):
    """Port of AnalysisOrchestrator::cubeLoss -> [loss, countsForPR]."""
    if chosen in ("double", "no-double"):
        double_val = min(double_take, double_pass)  # opponent optimal response
        best = max(no_double, double_val)
        worst = min(no_double, double_val)
        chosen_val = double_val if chosen == "double" else no_double
    else:  # take / drop -> responder perspective
        take_val = -double_take
        pass_val = -1.0
        best = max(take_val, pass_val)
        worst = min(take_val, pass_val)
        chosen_val = take_val if chosen == "take" else pass_val
    return max(0.0, best - chosen_val), abs(best - worst) >= OBVIOUS


def pr_from_review_log(review_log, player):
    """Faithful port of AnalysisOrchestrator::prFromReviewLog.

    Returns dict matching the PHP shape (pr/checker_pr/cube_pr/...).
    """
    chk_loss = 0.0
    chk_dec = 0
    cube_loss_sum = 0.0
    cube_dec = 0
    for e in review_log:
        if e.get("player") != player:
            continue
        # CUBE decision (double/no-double/take/drop)
        cube = e.get("cube")
        if isinstance(cube, dict) and cube.get("chosen") is not None:
            eq = cube.get("equities")
            if not isinstance(eq, dict) or not {"noDouble", "doubleTake", "doublePass"} <= set(eq):
                continue
            nd = float(eq["noDouble"])
            dt = float(eq["doubleTake"])
            dp = float(eq["doublePass"])
            # ÇÖP KALKANI: non-finite / |.|>CUBE_EQ_SANE = corrupt gnubg -> skip
            if (not math.isfinite(nd) or not math.isfinite(dt) or not math.isfinite(dp)
                    or abs(nd) > CUBE_EQ_SANE or abs(dt) > CUBE_EQ_SANE or abs(dp) > CUBE_EQ_SANE):
                continue
            lv, counts = _cube_loss(str(cube["chosen"]), nd, dt, dp)
            lv = min(lv, CUBE_LOSS_MAX)  # defensive cap
            if counts:
                cube_loss_sum += lv
                cube_dec += 1
            continue
        # CHECKER move: fill (turn-order filler / dance) + forced (one cand) skip
        if e.get("fill"):
            continue
        cands = e.get("cands")
        if not isinstance(cands, list) or len(cands) < 2:
            continue  # one legal move = forced -> not counted
        eqs = [float(c.get("equity", 0)) for c in cands]
        if (max(eqs) - min(eqs)) < OBVIOUS:
            continue  # obvious -> not counted
        cl = max(0.0, float(e.get("loss", 0)))
        if not math.isfinite(cl) or cl > CHK_LOSS_MAX:
            continue  # ÇÖP KALKANI: corrupt eval -> skip
        chk_loss += cl
        chk_dec += 1
    pool_loss = chk_loss + cube_loss_sum
    pool_dec = chk_dec + cube_dec
    return {
        "pr": (pool_loss / pool_dec) * 500 if pool_dec > 0 else 0.0,
        "checker_pr": (chk_loss / chk_dec) * 500 if chk_dec > 0 else None,
        "cube_pr": (cube_loss_sum / cube_dec) * 500 if cube_dec >= MIN_CUBE_DECISIONS else None,
        "equity_lost": pool_loss,
        "decisions": pool_dec,
        "checker_decisions": chk_dec,
        "cube_decisions": cube_dec,
    }


# ---------------------------------------------------------------------------
# Tests (brief Step 1)
# ---------------------------------------------------------------------------
def test_reviewmatch_ok_shape():
    res = contract.reviewmatch_response(SAMPLE_MAT, plies=2, progress_key=None)
    assert res["ok"] and res["matchLength"] >= 0 and len(res["names"]) == 2
    assert all("player" in e for e in res["log"])
    assert set(e["player"] for e in res["log"]) <= {"white", "black"}


def test_checker_entries_have_cands_and_loss():
    log = contract.reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    chk = [e for e in log if "cube" not in e and not e.get("fill")]
    assert chk and all(len(e["cands"]) >= 1 and "loss" in e for e in chk)


def test_cube_entries_have_equities():
    log = contract.reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    cubes = [e for e in log if "cube" in e]
    for e in cubes:
        assert {"noDouble", "doubleTake", "doublePass"} <= set(e["cube"]["equities"])


def test_cands_equity_descending():
    log = contract.reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    for e in log:
        if "cube" in e or e.get("fill"):
            continue
        eqs = [c["equity"] for c in e["cands"]]
        assert eqs == sorted(eqs, reverse=True)


def test_pr_from_review_log_matches_expected():
    log = contract.reviewmatch_response(SAMPLE_MAT, 2, None)["log"]
    pr = pr_from_review_log(log, "white")["pr"]
    assert abs(pr - EXPECTED_WHITE_PR) < 0.5, f"white PR={pr} expected~{EXPECTED_WHITE_PR}"


def test_cube_response_uses_doubler_score_frame():
    """REGRESSION: a cube RESPONSE (take/drop) must evaluate the equities in the
    DOUBLER's match-score frame, not the responder's.

    sample_cube_score.mat game 2 starts at white=2, black=0 (needs 3 vs 5). White
    doubles, Black takes. The engine builds the doubler's board for both the
    offer and the response, so the three doubler-perspective equities MUST be
    identical — the responder's own score must not leak in. Pre-fix the take
    passed the responder's (0,2) scores into analyze/_match_cube_equities while
    flipping the board to the doubler, skewing doubleTake (0.07561 vs 0.10454).
    """
    log = contract.reviewmatch_response(CUBE_SCORE_MAT, 2, None)["log"]
    offers = [e for e in log if e.get("cube", {}).get("chosen") == "double"]
    takes = [e for e in log if e.get("cube", {}).get("chosen") == "take"]
    assert offers and takes, f"expected a double+take in log; got {log}"
    off_eq = offers[0]["cube"]["equities"]
    take_eq = takes[0]["cube"]["equities"]
    # Same position + same doubler frame => identical doubler-perspective equities.
    assert math.isclose(take_eq["doubleTake"], off_eq["doubleTake"], abs_tol=1e-6), (
        f"take doubleTake={take_eq['doubleTake']} must match offer "
        f"doubleTake={off_eq['doubleTake']} (doubler's score frame)")
    assert math.isclose(take_eq["noDouble"], off_eq["noDouble"], abs_tol=1e-6)
    # Anchor to gnubg at the doubler's TRUE frame (white 2-0 to 5, needs 3): gnubg 1.08 0-ply on this
    # exact position gives DT -0.667 / ND -0.026 (cubeful: Black owns the 2-cube and recube-vigs);
    # ours (gnubg Cl2CfMatch port, 2-ply probs) -0.678 / -0.014. (Dead-cube era anchor was > 0.09.)
    assert abs(take_eq["doubleTake"] - (-0.667)) < 0.05, (
        f"doubleTake={take_eq['doubleTake']} looks like the responder's frame")


def test_progress_key_degrades_without_devshm(tmp_path):
    # On Windows/dev /dev/shm is absent; passing a key must NOT crash.
    res = contract.reviewmatch_response(SAMPLE_MAT, 2, "sample-key")
    assert res["ok"]
