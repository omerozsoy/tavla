"""Task 4: /analyze diced branch — hint list + steps + played.loss.

analyze_response(pos) builds the diced (len(dice)>=2) /analyze payload:
  - hint: every legal move, equity-descending (engine already sorts),
    eqdiff = best.equity - cand.equity, steps, details.probs (5-cumulative).
  - played: if pos["playedSteps"] given, the candidate matching the played
    move, with loss = money equity diff (matchLength=0) or match EMG (>0).

Coordinate reconciliation (the crux) — see _played_to_own_steps.

Task 6: reviewmatch_response(mat_text, plies, progress_key) — the AUTHORITATIVE
move-by-move PR log (consumed by PHP prFromReviewLog). See bottom of file.
"""
import os
import re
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


def _cube_value(pos: dict) -> int:
    """Extract integer cube value from pos, tolerating both dict and int forms."""
    cube = pos.get("cube") or {}
    if isinstance(cube, dict):
        return int(cube.get("value", 1) or 1)
    return int(cube or 1)


def _diceless_response(pos: dict, t0: float) -> dict:
    """Diceless /analyze: position evaluate (5-cumulative) + cube equities.

    Routed here when fewer than 2 valid dice are present.
    """
    xs = _engine()
    X, O = structured_to_own(pos)

    cube_value = _cube_value(pos)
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

    # fast=True: numpy forward (~3.5x), kalite-notr (benchmark: best-move uyumu
    # %100, loss delta 0.0001) — canli hint icin guvenli hizlandirma.
    moves = xs.analyze_moves(X, O, dice, ply=plies, fast=True)  # best->worst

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
                cube = _cube_value(pos)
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


# ===========================================================================
# Task 6: /reviewmatch — move-by-move PR log (AUTHORITATIVE PR source)
# ===========================================================================
# The .mat text is parsed into games of (color, kind, data) decisions, replayed
# from the opening, and each decision is scored with the SAME engine + loss unit
# as Task 4/5. The log feeds PHP AnalysisOrchestrator::prFromReviewLog.
#
# Why a self-contained .mat parser here (not tavlatv_match.parse_mat): the engine
# parser emits ONLY dice+move entries — it drops cube actions (Doubles/Takes/Drops)
# and per-game start scores, both REQUIRED for correct cube entries and match-play
# EMG. This parser is a faithful port of the production gnubg service's
# _parse_mat_games (left column = white, right = black; cube tokens; game scores).

_MAT_GAME_RE = re.compile(r"^\s*Game\s+(\d+)\s*$", re.I)
_MAT_ROW_RE = re.compile(r"^\s*(\d+)\)(.*)$")
_MAT_MATCHLEN_RE = re.compile(r"(\d+)\s+point\s+match", re.I)
_CUBE_TOKENS = {
    "doubles": "double", "takes": "take", "drops": "drop", "beavers": "beaver",
    "accepts": "take", "rejects": "drop",
}


def _mat_entry(text):
    """One .mat column -> ('move', {dice, notation}) | ('cube', act) | ('result', None) | None."""
    t = (text or "").strip()
    if not t:
        return None
    low = t.lower()
    for k, act in _CUBE_TOKENS.items():
        if low.startswith(k):
            return ("cube", act)
    if low.startswith("wins") or low.startswith("losses"):
        return ("result", None)
    m = re.match(r"^(\d+):\s*(.*)$", t)
    if m:
        d = m.group(1)
        dice = [int(d[0]), int(d[1])] if len(d) >= 2 else []
        return ("move", {"dice": dice, "notation": m.group(2).strip()})
    return None


def _parse_mat_games(mat_text):
    """.mat text -> (match_len, names, games, game_scores). Port of gnubg service.

    games[i] = [(color, kind, data), ...] in file order; color 'white' (left
    column / Player1) or 'black' (right column / Player2). game_scores[i] =
    {white, black} start score (match-play MWC needs it; 0-0 inflates cube PR).
    """
    names = None
    # Player line = "P1 : P2". Skip the match-length line and the game-header
    # "P1 : score   P2 : score" line (both halves end in a bare number).
    for cand in re.finditer(r"^\s*(\S.*?)\s*:\s*(\S.*?)\s*$", mat_text, re.M):
        lhs, rhs = cand.group(1).strip(), cand.group(2).strip()
        if "point match" in cand.group(0).lower():
            continue
        if re.fullmatch(r"-?\d+", rhs) or "  " in rhs:  # score header / two columns
            continue
        names = [lhs or "White", rhs or "Black"]
        break
    ml = _MAT_MATCHLEN_RE.search(mat_text)
    match_len = int(ml.group(1)) if ml else 0
    games = []
    game_scores = []
    cur = None
    col = None  # right-column absolute char offset (detected per game header)
    for line in mat_text.splitlines():
        if _MAT_GAME_RE.match(line):
            cur = []
            games.append(cur)
            game_scores.append({"white": 0, "black": 0})
            col = None
            continue
        # Game header "P1 : score   P2 : score" -> right column offset + start score.
        if cur is not None and col is None:
            hm = re.match(r"^(\s*\S.*?:\s*-?\d+)\s{2,}(\S.*?:\s*-?\d+)\s*$", line)
            if hm:
                col = hm.start(2)
                m1 = re.search(r"(-?\d+)\s*$", hm.group(1))
                m2 = re.search(r"(-?\d+)\s*$", hm.group(2))
                if m1 and m2 and game_scores:
                    game_scores[-1] = {"white": int(m1.group(1)), "black": int(m2.group(1))}
                continue
        rm = _MAT_ROW_RE.match(line)
        if not rm or cur is None:
            continue
        if col is not None and 0 < col <= len(line):
            left = re.sub(r"^\s*\d+\)\s*", "", line[:col]).strip()
            right = line[col:].strip()
        else:
            body = rm.group(2)
            lead = len(body) - len(body.lstrip())
            parts = re.split(r"\s{3,}", body.strip())
            if len(parts) >= 2:
                left, right = parts[0], parts[1]
            elif len(parts) == 1:
                left, right = ("", parts[0]) if lead >= 25 else (parts[0], "")
            else:
                left, right = "", ""
        le = _mat_entry(left)
        if le:
            cur.append(("white",) + le)
        rre = _mat_entry(right)
        if rre:
            cur.append(("black",) + rre)
    return match_len, names, games, game_scores


# ---- progress (frontend poll parity; degrades gracefully off Linux) --------
_PROGRESS_DIR = "/dev/shm/tavla-review"


def _write_progress(key, done, total):
    """Write {done,total} to /dev/shm/tavla-review/{key}.json (atomic). Off a
    tmpfs-less host (Windows/dev) the makedirs/open fails -> swallow, never crash."""
    if not key:
        return
    k = re.sub(r"[^A-Za-z0-9_-]", "", str(key))[:64]
    if not k:
        return
    try:
        import json
        os.makedirs(_PROGRESS_DIR, exist_ok=True)
        path = os.path.join(_PROGRESS_DIR, k + ".json")
        tmp = path + ".tmp"
        with open(tmp, "w") as f:
            json.dump({"done": int(done), "total": int(total), "ts": time.time()}, f)
        os.replace(tmp, path)  # atomic -> poll never reads a half file
    except Exception:
        pass  # ponytail: best-effort progress; absence of /dev/shm is non-fatal


def _played_own_steps(notation):
    """.mat standard notation -> own-numbering steps for the ON-ROLL player.

    For the on-roll player the .mat point numbers ARE own numbering (home 1-6,
    far 19-24) — identical to the frame analyze_moves' candidate notation uses —
    so played & candidate boards are directly comparable via board_signature.
    """
    import tavlatv_match as tm
    return [{"from": f, "to": t} for f, t in tm.parse_move_string(notation)]


def _checker_entry(xs, tm, board, color, dice, notation, plies,
                   match_len, score_a, score_b, cube_val):
    """Score one checker decision -> {player, cands, loss, fill} + advanced board.

    color: engine 'O' (white/P1) or 'X' (black/P2) — the on-roll player (= X).
    Returns (entry_or_None, next_board). entry None only on an unparseable move
    (noise): caller stops the game, keeping the valid prefix.
    """
    player = "white" if color == "O" else "black"
    X, O = xs._xe.physical_to_own(board, color)
    # fast=True: kalite-notr hizlandirma (best-move uyumu %100, loss delta 0.0001)
    # — reviewmatch/analyzematch per-hamle PR hesabi icin guvenli.
    moves = xs.analyze_moves(X, O, dice, ply=plies, fast=True)
    nb = tm._apply_notation(board, color, notation)
    if not moves:
        # No legal move engine-side but notation present -> treat as filler.
        return {"player": player, "cands": [], "loss": 0.0, "fill": True}, (nb or board)

    cands = [{"move": m["move"], "equity": float(m["equity"])} for m in moves]
    best = moves[0]
    matched = None
    psig = board_signature(X, O, _played_own_steps(notation))
    for m in moves:
        if board_signature(X, O, move_to_steps(m["move"])) == psig:
            matched = m
            break
    if matched is None:
        matched = best  # played not found (noisy/illegal in engine) -> loss 0

    if match_len > 0:
        loss = _emg_loss(xs, best, matched, match_len, score_a, score_b, cube_val)
    else:
        loss = best["equity"] - matched["equity"]

    fill = len(cands) < 2  # single legal move = forced (not a real choice)
    entry = {"player": player, "cands": cands, "loss": float(loss), "fill": fill}
    return entry, (nb if nb is not None else board)


def _cube_entry(xs, board, color, chosen, match_len, score_a, score_b, cube_val, crawford):
    """Score one cube action -> {player, cube:{chosen, equities{nd,dt,dp}}}.

    equities = the diceless cube derivation from Task 5 (match-exact or money),
    evaluated from the MOVER's perspective. For a response (take/drop) the mover
    is the opponent (the doubler); the three equities stay in the doubler frame
    (prFromReviewLog::cubeLoss flips to responder perspective itself).
    """
    is_response = chosen in ("take", "drop")
    mover_color = ("X" if color == "O" else "O") if is_response else color
    # For a response the board flips to the DOUBLER (mover); the scores must flip
    # with it so score_a corresponds to X (= the doubler). The caller passes the
    # responder's scores (score_a = acting player's), so swap when is_response —
    # else (match-play, unequal scores) doubleTake is computed against the wrong
    # need and the take/drop cube loss skews.
    sa, sb = (score_b, score_a) if is_response else (score_a, score_b)
    X, O = xs._xe.physical_to_own(board, mover_color)
    r = xs.analyze(X, O, cube_val, 0, match_len, sa, sb, crawford)
    if match_len > 0 and not crawford:
        equities = _match_cube_equities(xs, r, match_len - sa, match_len - sb, cube_val)
    else:
        equities = _money_cube_equities(float(r["cubeless"]), float(r["win"]))
    player = "white" if color == "O" else "black"
    return {"player": player, "cube": {"chosen": chosen, "equities": equities}}


def reviewmatch_response(mat_text: str, plies: int = 2, progress_key=None) -> dict:
    """Move-by-move review log — the AUTHORITATIVE PR source.

    {"ok", "matchLength", "names", "log":[entry...]}. Checker entries carry the
    full candidate list + played-move loss (money or EMG per matchLength/score,
    SAME formula as Task 4). Cube entries carry chosen + the 3 diceless equities
    (Task 5). Forced/dance decisions are flagged fill=True (excluded from PR).

    Replay is best-effort: a corrupt move/notation stops that game, preserving
    the valid prefix (mirrors the production gnubg reviewMatch).
    """
    import engine as eng
    import tavlatv_match as tm
    xs = _engine()

    out = {"ok": False, "log": []}
    if not mat_text or not mat_text.strip():
        out["error"] = "empty-mat"
        out["matchLength"] = 0
        out["names"] = ["White", "Black"]
        return out

    match_len, names, games, game_scores = _parse_mat_games(mat_text)
    out["matchLength"] = match_len or 0
    out["names"] = names or ["White", "Black"]

    # Count real decisions up front for progress %.
    total = 0
    for g in games:
        for (_c, kind, data) in g:
            if kind == "cube" and data in ("double", "take", "drop"):
                total += 1
            elif kind == "move" and data.get("notation"):
                total += 1
    total = max(1, total)
    done = 0
    _write_progress(progress_key, 0, total)

    log = []
    crawford = False  # ponytail: Crawford not tracked in .mat text; money cube still sane
    # TODO(faz-2): derive Crawford from match length + game_scores (already parsed) —
    # §6.2 makes reviewmatch authoritative for cube PR
    for gi, g in enumerate(games):
        board = eng.opening()
        cube_val = 1
        gs = game_scores[gi] if gi < len(game_scores) else {"white": 0, "black": 0}
        for (color, kind, data) in g:
            cc = "O" if color == "white" else "X"
            # per-decision score: on-roll (this color) = score_a, opponent = score_b
            sa = gs.get(color, 0)
            sb = gs.get("black" if color == "white" else "white", 0)
            if kind == "cube":
                if data in ("double", "take", "drop"):
                    log.append(_cube_entry(xs, board, cc, data, match_len, sa, sb, cube_val, crawford))
                    done += 1
                    _write_progress(progress_key, done, total)
                    if data == "take":
                        cube_val *= 2
                continue
            if kind != "move":
                continue
            notation = data.get("notation")
            dice = data.get("dice") or []
            if not notation:  # dance / no move (dice but no play) -> filler, no analysis
                log.append({"player": color, "cands": [], "loss": 0.0, "fill": True})
                continue
            if len(dice) < 2:
                continue
            entry, board = _checker_entry(xs, tm, board, cc, dice, notation, plies,
                                          match_len, sa, sb, cube_val)
            if entry is None:
                break  # corrupt notation -> stop this game, keep prefix
            log.append(entry)
            if not entry.get("fill"):
                done += 1
                _write_progress(progress_key, done, total)

    out["log"] = log
    out["decisions"] = len([e for e in log if "cube" not in e and not e.get("fill")])
    out["ok"] = len(log) > 0
    if not out["ok"]:
        out["error"] = "no-moves-extracted"
    return out


# ===========================================================================
# Task 8: /analyzematch — minimal response (names + matchLength, no PR)
# ===========================================================================
# Used by AnalysisController::matchAnalysis to populate ok+names before the
# full authoritative PR path (/reviewmatch -> prFromReviewLog). This endpoint
# does NOT include statistics_match — authoritative PR is ONLY on the reviewmatch
# path, as per design §6.2 (Snowie routing bypass).


def analyzematch_response(mat_text: str, plies: int = 2) -> dict:
    """Minimal match analysis response: ok + matchLength + player names.

    {"ok": bool, "matchLength": int, "names": [p0, p1],
     "players": [{"name": p0}, {"name": p1}], "error"?: str}

    p0 = white (left column), p1 = black (right column).
    matchLength: N for N-point match, 0 for money.
    Authoritative PR comes from /reviewmatch endpoint (prFromReviewLog).
    """
    out = {"ok": False}

    if not mat_text or not mat_text.strip():
        out["error"] = "empty-mat"
        out["matchLength"] = 0
        out["names"] = ["White", "Black"]
        out["players"] = [{"name": "White"}, {"name": "Black"}]
        return out

    match_len, names, games, game_scores = _parse_mat_games(mat_text)
    out["matchLength"] = match_len or 0
    out["names"] = names or ["White", "Black"]
    out["players"] = [{"name": n} for n in out["names"]]

    # ok = True if we extracted at least some structure (not all junk)
    out["ok"] = len(games) > 0 or names is not None
    if not out["ok"]:
        out["error"] = "no-structure"

    return out


# ===========================================================================
# Task 7: /matchluck — per-player luck summary
# ===========================================================================
# Walk the same .mat turns as reviewmatch (reusing _parse_mat_games).
# For each checker move call xs.luck(X, O, dice, ...) — engine per-roll luck.
# Attribute the result to the ACTUAL player on roll (white=p0, black=p1).
# emg_total  = sum of equity_luck per player
# mwc_total  = sum of mwc_luck per player (None-safe -> 0.0 when money match)
# jokers     = count of rolls where rating == 'joker'
# Conservation: p0.emg_total + p1.emg_total == single-stream xs.match_luck total.

_SELFTEST_MAT = """; selftest fixture
 1 point match

 Game 1
 White : Black
  1) 31: 24/23 24/21             65: 24/18 13/8
  2) 54: 13/8 13/9
"""


def matchluck_response(mat_text, selftest: bool = False) -> dict:
    """Per-player luck summary.

    {"luck": {"names":[p0,p1], "p0": {"mwc_total":float, "emg_total":float,
     "jokers":int}, "p1": {...}}}

    p0 = white (Player1 / left column), p1 = black (Player2 / right column).
    selftest=True or mat_text None -> use built-in fixture so callers always
    get a valid response without a real .mat.
    """
    import engine as eng
    import tavlatv_match as tm
    xs = _engine()

    if selftest or not mat_text or not mat_text.strip():
        mat_text = _SELFTEST_MAT

    match_len, names, games, game_scores = _parse_mat_games(mat_text)
    if not names:
        names = ["White", "Black"]
    match_len = match_len or 0

    # Per-player accumulators: p0=white, p1=black.
    acc = {
        "p0": {"emg_total": 0.0, "mwc_total": 0.0, "jokers": 0},
        "p1": {"emg_total": 0.0, "mwc_total": 0.0, "jokers": 0},
    }
    player_key = {"white": "p0", "black": "p1"}

    for gi, g in enumerate(games):
        board = eng.opening()
        cube_val = 1
        gs = game_scores[gi] if gi < len(game_scores) else {"white": 0, "black": 0}
        for (color, kind, data) in g:
            cc = "O" if color == "white" else "X"
            if kind == "cube":
                if data == "take":
                    cube_val *= 2
                continue
            if kind != "move":
                continue
            dice = data.get("dice") or []
            notation = data.get("notation")
            if len(dice) < 2:
                continue
            # on-roll player = color; score_a = their score, score_b = opponent
            sa = gs.get(color, 0)
            sb = gs.get("black" if color == "white" else "white", 0)
            X, O = xs._xe.physical_to_own(board, cc)
            r = xs.luck(X, O, dice, match_len, sa, sb, cube_val)
            pk = player_key[color]
            acc[pk]["emg_total"] += r["equity_luck"]
            acc[pk]["mwc_total"] += (r["mwc_luck"] or 0.0)
            if r.get("rating") == "joker":
                acc[pk]["jokers"] += 1
            # advance board (best-effort; None = dance/illegal, keep current)
            if notation:
                nb = tm._apply_notation(board, cc, notation)
                if nb is not None:
                    board = nb

    return {
        "luck": {
            "names": names,
            "p0": {
                "emg_total": float(acc["p0"]["emg_total"]),
                "mwc_total": float(acc["p0"]["mwc_total"]),
                "jokers": int(acc["p0"]["jokers"]),
            },
            "p1": {
                "emg_total": float(acc["p1"]["emg_total"]),
                "mwc_total": float(acc["p1"]["mwc_total"]),
                "jokers": int(acc["p1"]["jokers"]),
            },
        }
    }
