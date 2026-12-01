"""Task 4: /analyze diced branch — hint list + steps + played.loss.

analyze_response(pos) builds the diced (len(dice)>=2) /analyze payload:
  - hint: every legal move, equity-descending (engine already sorts),
    eqdiff = best.equity - cand.equity, steps, details.probs (5-cumulative).
  - played: if pos["playedSteps"] given, the candidate matching the played
    move, with loss = money equity diff (matchLength=0) or match EMG (>0).

Coordinate reconciliation (the crux) — see _played_to_own_steps.
"""
import time

from convert import board_signature, move_to_steps, structured_to_own

TAVLATV_MOTOR_PATH = None  # set by adapter via sys.path; import is lazy below


def _engine():
    import tavlatv_server as xs  # noqa: E402 — path inserted by adapter/tests
    return xs


def _played_to_own_steps(played_steps, turn):
    """Convert gnubg-STRUCTURED played steps to OWN-numbering steps.

    played_steps from/to are 0-based structured point indices (0..23) or the
    literals 'bar'/'off' — the exact frame MatBuilder::applySteps / the move
    recorder use. They belong to the on-roll player (= turn), which becomes X.

    The per-point index->own-point mapping is IDENTICAL to structured_to_own:
      white turn -> own = i + 1
      black turn -> own = 24 - i
    'bar'/'off' pass through unchanged (board_signature handles them).
    """
    white = turn == "white"

    def conv(x):
        if x in ("bar", "off"):
            return x
        i = int(x)
        return i + 1 if white else 24 - i

    return [{"from": conv(s["from"]), "to": conv(s["to"])} for s in played_steps]


def _emg_loss(xs, best, played, match_len, score_a, score_b, cube):
    """Match-play EMG loss, mirroring tavlatv_server.analyze_match exactly."""
    import met

    need_a = match_len - score_a
    need_b = match_len - score_b
    best_mwc = xs._move_mwc(best, need_a, need_b, cube)
    played_mwc = xs._move_mwc(played, need_a, need_b, cube)
    mwc_loss = best_mwc - played_mwc
    mwc_win = met.mwc_from_score(score_a + cube, score_b, match_len)
    mwc_lose = met.mwc_from_score(score_a, score_b + cube, match_len)
    denom = mwc_win - mwc_lose
    if denom > 1e-9:
        return 2.0 * mwc_loss / denom
    return best["equity"] - played["equity"]  # degenerate: fall back to money


# ---------------------------------------------------------------------------
# Task 5: diceless /analyze — evaluate + cube equities
# ---------------------------------------------------------------------------

# engine cube_decision string -> gnubg "proper" phrase BotMoveService parses.
_PROPER = {
    "no-double": "no double",
    "double-take": "double, take",
    "double-pass": "double, pass",
    "too-good": "too good",
}


def _match_cube_equities(xs, r, need_a, need_b, V):
    """Three doubler-perspective EMG equities for MATCH play, from the engine's
    OWN cube machinery (x_mwc at V and 2V, plus the no-cube pass MWC).

    cube_decision_match compares these three match-winning-chances:
      nd = x_mwc(V)                no-double
      dt = x_mwc(2V)               double/take
      dp = mwc(need_a - V, need_b) double/pass (doubler wins V immediately)
    We convert each to EMG (doubler perspective, pass = +1 cube) via gnubg's
    standard MWC->EMG:  (2*mwc - mwc_win - mwc_lose) / (mwc_win - mwc_lose),
    with mwc_win = mwc(na-V,nb), mwc_lose = mwc(na,nb-V). By construction
    EMG(dp) == +1.0 exactly, which is the scale cubeLoss expects.
    """
    import met
    w, g, bg = r["win"], r["gammon"], r["bg"]
    og, obg = r["opp_gammon"], r["opp_bg"]
    flag = 1 if (need_a == 1 or need_b == 1) else 0
    nd_mwc = xs._xa.x_mwc(w, g, bg, og, obg, need_a, need_b, V)
    dt_mwc = xs._xa.x_mwc(w, g, bg, og, obg, need_a, need_b, 2 * V)
    mwc_win = met.mwc_need_exact(need_a - V, need_b, flag)
    mwc_lose = met.mwc_need_exact(need_a, need_b - V, flag)
    denom = mwc_win - mwc_lose
    if abs(denom) < 1e-12:
        # degenerate (cube can't change the outcome) -> all equal, no double.
        return {"noDouble": 0.0, "doubleTake": 0.0, "doublePass": 0.0}

    def emg(mwc):
        return (2.0 * mwc - mwc_win - mwc_lose) / denom

    return {
        "noDouble": emg(nd_mwc),
        "doubleTake": emg(dt_mwc),
        "doublePass": emg(mwc_win),  # == +1.0 by construction
    }


def _money_cube_equities(cubeless, win):
    """Three doubler-perspective money equities (pass = +1 cube) that REPRODUCE
    cube_decision_money exactly under cubeLoss's logic.

    The engine's money cube uses a scalar live-cube classify: double iff
    cubeless*1.5 > 0.5 (i.e. cubeless > 1/3), take iff win < 0.75. There is no
    native triple of comparable money equities, so we anchor:
      noDouble   = 0.5                 (the double threshold)
      doublePass = +1.0
      doubleTake : piecewise so that
         min(doubleTake, 1) > 0.5  iff  cubeless > 1/3   (double boundary), and
         doubleTake <= 1           iff  win < 0.75        (take point).
    Verified (test + 51k-position fuzz) to agree with cube_decision_money on
    every no-double / double-take / double-pass case.

    ponytail: money noDouble=0.5 is a threshold anchor, not a true position
    equity, so money cube loss magnitude here is a proxy. That is fine: cube_pr
    is derived from the reviewMatch log (match-play EMG), not this /analyze path,
    which feeds the bot's offer/respond DIRECTION (correct) + a fallback.
    """
    base = 1.5 * cubeless
    if base < 0.5:
        dt = base                 # no-double (min(dt,1) < 0.5)
    elif win >= 0.75:
        dt = max(base, 1.0001)    # double/pass
    else:
        dt = min(base, 0.9999)    # double/take
    return {"noDouble": 0.5, "doubleTake": dt, "doublePass": 1.0}


def _diceless_response(pos: dict, t0: float) -> dict:
    """Diceless /analyze: position evaluate (5-cumulative) + cube equities.

    Routed here when fewer than 2 valid dice are present.
    """
    xs = _engine()
    X, O = structured_to_own(pos)

    cube = pos.get("cube") or {}
    cube_value = int(cube.get("value", pos.get("cube", 1)) or 1) if isinstance(cube, dict) else 1
    match_len = int(pos.get("matchLength", 0) or 0)
    turn = pos.get("turn", "white")
    opp = "black" if turn == "white" else "white"
    score = pos.get("score") or {}
    score_a = int(score.get(turn, 0) or 0)
    score_b = int(score.get(opp, 0) or 0)
    crawford = bool(pos.get("crawford", False))

    r = xs.analyze(X, O, cube_value, 0, match_len, score_a, score_b, crawford)

    # evaluate = 5-cumulative [win, winGammon, winBG, loseGammon, loseBG]
    evaluate = [
        float(r["win"]), float(r["gammon"]), float(r["bg"]),
        float(r["opp_gammon"]), float(r["opp_bg"]),
    ]

    if match_len > 0 and not crawford:
        equities = _match_cube_equities(
            xs, r, match_len - score_a, match_len - score_b, cube_value)
    else:
        # money OR crawford (cube unusable -> no-double; equities still sane).
        equities = _money_cube_equities(float(r["cubeless"]), float(r["win"]))

    return {
        "gnubgid": pos.get("gnubgid"),
        "evaluate": evaluate,
        "cube": {
            "proper": _PROPER.get(r["cube_decision"], "no double"),
            "equities": equities,
        },
        "diag": {"response_ms": int((time.monotonic() - t0) * 1000)},
    }


def analyze_response(pos: dict) -> dict:
    """/analyze payload. Diced (>=2 dice) -> hint+played; else diceless
    evaluate + cube equities."""
    t0 = time.monotonic()
    dice_in = pos.get("dice") or []
    if len([d for d in dice_in if d]) < 2:
        return _diceless_response(pos, t0)

    xs = _engine()

    X, O = structured_to_own(pos)
    dice = pos["dice"]
    plies = int(pos.get("plies", 2))

    moves = xs.analyze_moves(X, O, dice, ply=plies)  # best->worst

    best_eq = moves[0]["equity"] if moves else 0.0
    hint = []
    for m in moves:
        hint.append({
            "move": m["move"],
            "equity": m["equity"],
            "eqdiff": best_eq - m["equity"],
            "steps": move_to_steps(m["move"]),
            # engine nets are gnubg-style cumulative: win>=gammon>=bg
            "details": {"probs": [
                m["win"], m["gammon"], m["bg"], m["opp_gammon"], m["opp_bg"],
            ]},
        })

    played = None
    played_steps = pos.get("playedSteps")
    if played_steps and moves:
        turn = pos.get("turn", "white")
        own_steps = _played_to_own_steps(played_steps, turn)
        played_sig = board_signature(X, O, own_steps)
        match = None
        for m in moves:
            if board_signature(X, O, move_to_steps(m["move"])) == played_sig:
                match = m
                break
        if match is not None:
            match_len = int(pos.get("matchLength", 0) or 0)
            if match_len > 0:
                score = pos.get("score") or {}
                cube = int(pos.get("cube", 1) or 1)
                # score_a = on-roll (X=turn) player's score, score_b = opponent
                opp = "black" if turn == "white" else "white"
                loss = _emg_loss(
                    xs, moves[0], match, match_len,
                    int(score.get(turn, 0) or 0),
                    int(score.get(opp, 0) or 0), cube,
                )
            else:
                loss = moves[0]["equity"] - match["equity"]
            played = {"move": match["move"], "loss": loss}

    return {
        "gnubgid": pos.get("gnubgid"),
        "result": {"hint": hint},
        "played": played,
        "diag": {
            "plies_used": plies,
            "response_ms": int((time.monotonic() - t0) * 1000),
        },
    }
