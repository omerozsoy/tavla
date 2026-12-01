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


def analyze_response(pos: dict) -> dict:
    """Diced /analyze payload. Requires pos['dice'] with >=2 entries."""
    t0 = time.monotonic()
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
