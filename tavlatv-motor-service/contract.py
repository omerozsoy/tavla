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
import functools
import os
import re
import time

from convert import board_signature, move_to_steps, structured_to_own


def _gnubg_steps(notation):
    """move_to_steps -> gnubg /analyze step sozlesmesi: 0-TABANLI nokta indeksi + die alani.
    PHP BotMoveService::boardAfter `$pts = array_values($state['points'])` -> 0..23 indeksli;
    nokta P -> index P-1. gnubg 8092 step'leri 0-tabanli ([{from:23,to:12,die:0}]); adaptorun
    move_to_steps'i 1-tabanli (nokta 24) -> $pts[24] TANIMSIZ -> 500. Burada hint icin 0-tabanliya
    cevrilir ('bar'/'off' STRING kalir: PHP $from==='bar' / $to==='off'). `move` alani (1-tabanli
    gosterim) DEGISMEZ. move_to_steps'in KENDISI degismez (ic board_signature 1-tabanli own kullanir)."""
    out = []
    for s in move_to_steps(notation):
        f, t = s["from"], s["to"]
        out.append({
            "from": "bar" if f == "bar" else int(f) - 1,
            "to": "off" if t == "off" else int(t) - 1,
            "die": 0,
        })
    return out

TAVLATV_MOTOR_PATH = None  # set by adapter via sys.path; import is lazy below


def _engine():
    # TAVLATV_USE_RUST=1 → derin checker aramasi (analyze_moves) Rust native motora
    # (tavlatv_rs) gider; kup/MWC/luck Python'a delege. Kapaliyken tam-Python (eski).
    if os.environ.get("TAVLATV_USE_RUST") == "1":
        import rust_bridge  # noqa: E402 — service dizininde, contract ile yan yana
        return rust_bridge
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


# gnubg service money analysis runs with the Jacoby rule (verified: centered-cube ND matches only
# with gammon price 0); set TAVLATV_MONEY_JACOBY=0 if the site's money games drop Jacoby.
_MONEY_JACOBY = os.environ.get("TAVLATV_MONEY_JACOBY", "1") == "1"


def _money_live(rW, rL, p, owner):
    """gnubg eval.c MoneyLive (Janowski live cube). owner 0=center 1=mover -1=opp."""
    if owner == 0:
        tp = (rL - 0.5) / (rW + rL + 0.5)
        cp = (rL + 1.0) / (rW + rL + 0.5)
        if p < tp:
            return -1.0 if _MONEY_JACOBY else -rL + (-1.0 + rL) * p / tp
        if p < cp:
            return -1.0 + 2.0 * (p - tp) / (cp - tp)
        return 1.0 if _MONEY_JACOBY else 1.0 + (rW - 1.0) * (p - cp) / (1.0 - cp)
    if owner == 1:
        cp = (rL + 1.0) / (rW + rL + 0.5)
        if p < cp:
            return -rL + (1.0 + rL) * p / cp
        return 1.0 + (rW - 1.0) * (p - cp) / (1.0 - cp)
    tp = (rL - 0.5) / (rW + rL + 0.5)
    if p < tp:
        return -rL + (-1.0 + rL) * p / tp
    return -1.0 + (rW + 1.0) * (p - tp) / (1.0 - tp)


def _cube_x(X, O):
    """gnubg EvalEfficiency (eval.c, i = ply>=2 ? 0 : 1; the recursive cubeful eval's leaves are
    0-ply -> i=1): contact/crashed 0.76; race 0.60 + 0.0025*pips(on roll), clamped [0.6, 0.8].
    Bearoff classes (both sides within the home board -> gnubg bearoff DBs, OS covers 6pt/15ch)
    0.6. Verified vs gnubg 0-ply cube equities (25 positions, money + 3/5/7pt, incl. non-zero scores).
    ponytail: CLASS_CRASHED uses the contact value (same 0.76 at i=1)."""
    if X and O and max(X) + max(O) > 25:
        return 0.76
    if max(X, default=0) <= 6 and max(O, default=0) <= 6:
        return 0.6
    pips = sum(p * c for p, c in X.items())
    return min(0.8, max(0.6, 0.60 + 0.0025 * pips))


def _money_cubeful(m, owner, x):
    """gnubg Cl2CfMoney: dead*(1-x) + live*x, per-cube-unit money equity from probs dict m."""
    w = float(m["win"])
    g = float(m["gammon"]); b = float(m["bg"]); og = float(m["opp_gammon"]); ob = float(m["opp_bg"])
    gp = 0.0 if (_MONEY_JACOBY and owner == 0) else 1.0   # gnubg arGammonPrice (Jacoby, centered)
    dead = 2.0 * w - 1.0 + gp * (g - og + b - ob)          # gnubg Utility
    if w <= 1e-7 or w >= 1.0 - 1e-7:
        return dead                                        # basically a dead cube
    rW = 1.0 + (g + b) / w
    rL = 1.0 + (og + ob) / (1.0 - w)
    return dead * (1.0 - x) + _money_live(rW, rL, w, owner) * x


def _money_cube_equities_cf(r, owner, x):
    """Money cube triple (doubler frame, per current cube), gnubg 0-ply cubeful model:
    ND = Cl2Cf(owner), DT = 2*Cl2Cf(opponent owns), DP = +1."""
    return {"noDouble": _money_cubeful(r, owner, x),
            "doubleTake": 2.0 * _money_cubeful(r, -1, x), "doublePass": 1.0}


_CHECKER_CUBEFUL = os.environ.get("TAVLATV_CHECKER_CUBEFUL", "1") == "1"


def _emg_ends(need_a, need_b, cube):
    """MWC if the mover wins / loses `cube` points: the MWC->EMG normalisation ends.
    XG's exact MET with its one-away flag (Crawford/post-Crawford). The old .met lookup
    (met.mwc_from_score) has no one-away tables: 1681 XG 1-away decisions scaled 1.29x
    (Crawford checker PR +45%); this gives ratio 1.0000 (p10/p90 1.000)."""
    import met
    flag = 1 if (need_a == 1 or need_b == 1) else 0
    return met.mwc_need_exact(need_a - cube, need_b, flag), met.mwc_need_exact(need_a, need_b - cube, flag)


def _rank_moves(xs, moves, match_len, score_a, score_b, cube, owner=0, cube_x=0.68):
    """Each move's equity -> what gnubg ranks by, re-sorted best-first.

    Match: EMG at this score (gnubg 'Eq.'); the engine ranks by cubeless MONEY equity and at
    e.g. DMP gammons are worthless (856327: 2x PR, wrong 'best'). Money: gnubg Cl2CfMoney
    cubeful equity (cube ownership + Janowski x), not cubeless.
    ponytail: re-rank at the root only; inner plies still pick replies by money equity.
    """
    if not moves:
        return moves
    if match_len <= 0:
        out = [dict(m, equity=_money_cubeful(m, owner, cube_x)) for m in moves]
        out.sort(key=lambda m: m["equity"], reverse=True)
        return out
    import met

    need_a, need_b = match_len - score_a, match_len - score_b
    mwc_win, mwc_lose = _emg_ends(need_a, need_b, cube)
    denom = mwc_win - mwc_lose
    if denom <= 1e-9:
        return moves  # degenerate (cube can't change the outcome): keep money order
    if _CHECKER_CUBEFUL and need_a > 1 and need_b > 1:
        # XG ranks/prices checker plays by CUBEFUL EMG: Janowski match Cl2Cf of the post-move position
        # (opponent on roll), XG .xg 40 matches / 5759 decisions: best-2nd diff ratio 1.000 (cubeless
        # 1.169 -> review under-penalised ~0.47 PR). ponytail: 0-ply Cl2Cf on deep cubeless probs;
        # one-away / Crawford stay cubeless (dead cube).
        def mwc(m):
            po = dict(win=1.0 - m["win"], gammon=m["opp_gammon"], bg=m["opp_bg"],
                      opp_gammon=m["gammon"], opp_bg=m["bg"])
            return 1.0 - _match_cubeful(po, need_b, need_a, cube, -owner, cube_x)
    else:
        def mwc(m):
            return xs._move_mwc(m, need_a, need_b, cube)
    out = [dict(m, equity=(2.0 * mwc(m) - mwc_win - mwc_lose) / denom) for m in moves]
    out.sort(key=lambda m: m["equity"], reverse=True)
    return out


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


def _match_cube_equities(xs, r, need_a, need_b, V, owner=0, cube_x=None):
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
    if cube_x is None:  # legacy dead-cube (cubeless) triple
        nd_mwc = xs._xa.x_mwc(w, g, bg, og, obg, need_a, need_b, V)
        dt_mwc = xs._xa.x_mwc(w, g, bg, og, obg, need_a, need_b, 2 * V)
    else:  # gnubg Cl2CfMatch: live cube value kept in ND (dead ND undervalued -> fake missed doubles)
        nd_mwc = _match_cubeful(r, need_a, need_b, V, owner, cube_x)
        dt_mwc = _match_cubeful(r, need_a, need_b, 2 * V, -1, cube_x)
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


def _ratios(r):
    """gnubg gammon/bg ratios (win side, lose side)."""
    w = float(r["win"])
    if w > 0.0:
        g0, b0 = (float(r["gammon"]) - float(r["bg"])) / w, float(r["bg"]) / w
    else:
        g0 = b0 = 0.0
    if w < 1.0:
        g1, b1 = (float(r["opp_gammon"]) - float(r["opp_bg"])) / (1.0 - w), float(r["opp_bg"]) / (1.0 - w)
    else:
        g1 = b1 = 0.0
    return g0, b0, g1, b1


def _mwin(M, na, nb, c, g, b):
    return (1.0 - g - b) * M(na - c, nb) + g * M(na - 2 * c, nb) + b * M(na - 3 * c, nb)


def _mlose(M, na, nb, c, g, b):
    return (1.0 - g - b) * M(na, nb - c) + g * M(na, nb - 2 * c) + b * M(na, nb - 3 * c)


def _cash_point(M, na, nb, c, rat):
    """gnubg GetPoints: live cash point (doubler 'a' win prob) for a doubling c -> 2c; the taker
    owns 2c and redoubles at its own (recursive) cash point; dead once 2c ends the match."""
    g0, b0, g1, b1 = rat
    passv = M(na - c, nb)
    mw2 = _mwin(M, na, nb, 2 * c, g0, b0)
    if na <= 2 * c or nb <= 2 * c:  # dead after take
        # GetCubePrimeValue: doubler near the end (away-1 < 2c), taker not -> the taker redoubles
        # automatically, so the game is really played for 2*prime = 4c.
        prime = 2 * c if (na - 1 < 2 * c and nb - 1 >= 2 * c) else c
        mw2 = _mwin(M, na, nb, 2 * prime, g0, b0)
        ml2 = _mlose(M, na, nb, 2 * prime, g1, b1)
        d = mw2 - ml2
        return min(1.0, max(0.0, (passv - ml2) / d)) if d > 1e-12 else 1.0
    t = 1.0 - _cash_point(M, nb, na, 2 * c, (g1, b1, g0, b0))
    lose2 = M(na, nb - 2 * c)
    d = mw2 - lose2
    return min(1.0, max(0.0, t + (passv - lose2) * (1.0 - t) / d)) if d > 1e-12 else 1.0


def _match_cubeful(r, na, nb, c, owner, x):
    """gnubg Cl2CfMatch{Centered,Owned,Unavailable}: MWC = dead*(1-x) + live*x. owner 0/1/-1."""
    from met import mwc_need_exact
    flag = 1 if (na == 1 or nb == 1) else 0

    def M(a, b):
        return mwc_need_exact(a, b, flag)

    rat = _ratios(r)
    g0, b0, g1, b1 = rat
    p = float(r["win"])
    dead = p * _mwin(M, na, nb, c, g0, b0) + (1.0 - p) * _mlose(M, na, nb, c, g1, b1)
    pts = [(0.0, _mlose(M, na, nb, c, g1, b1))]
    if owner != 1:   # opponent may (re)double: we pass at its cash point
        pts.append((1.0 - _cash_point(M, nb, na, c, (g1, b1, g0, b0)), M(na, nb - c)))
    if owner != -1:  # we may (re)double: opponent passes at our cash point
        pts.append((_cash_point(M, na, nb, c, rat), M(na - c, nb)))
    pts.append((1.0, _mwin(M, na, nb, c, g0, b0)))
    pts.sort()
    live = pts[-1][1]
    for (p0, v0), (p1, v1) in zip(pts, pts[1:]):
        if p <= p1:
            live = v0 + (v1 - v0) * (p - p0) / (p1 - p0) if p1 > p0 else v1
            break
    return dead * (1.0 - x) + live * x


_ROLLS21 = [(a, b) for a in range(1, 7) for b in range(a, 7)]


def _cf_engine(match_len, sa, sb):
    """Recursive cubeful evaluator (gnubg EvaluatePositionCubeful-style), shared by cube and checker
    review. Returns (V, neg, mwc): V(b, on, k, cube, own, na, nb) = value for `on` (pre-roll, physical
    engine board) — match: on's MWC, money: on's points; every pre-roll node takes its best cube
    action max(ND, min(DT, DP)); leaves are 0-ply Cl2Cf (money Jacoby / match GetPoints).
    ponytail: deeper-node move screen = top 8 by 0-ply cubeless (gnubg movefilter-like), Python
    recursion (~0.5s per 2-ply node); port into the Rust search if it must run live."""
    import engine as E
    import tavlatv_rs
    from met import mwc_need_exact
    opp = {"O": "X", "X": "O"}
    match = match_len > 0
    flag = 1 if match and (match_len - sa == 1 or match_len - sb == 1) else 0
    xe = _engine()._xe

    def mwc(a, b):
        return mwc_need_exact(a, b, flag)

    def probs(b, on):
        v = tavlatv_rs._static_native("", b["X"], b["O"], b["barX"], b["barO"], b["offX"], b["offO"], on)
        return dict(win=v[1], gammon=v[2], bg=v[3], opp_gammon=v[4], opp_bg=v[5]), v[0]

    def leaf(b, on, cube, own, na, nb):
        p, _ = probs(b, on)
        rel = 0 if own is None else (1 if own == on else -1)
        x = _cube_x(*xe.physical_to_own(b, on))
        if match:
            return _match_cubeful(p, na, nb, cube, rel, x)          # on's MWC
        return cube * _money_cubeful(p, rel, x)                    # on's points

    def neg(v):  # value for the other player
        return 1.0 - v if match else -v

    def roll_avg(b, on, k, c2, own2, na, nb):
        """mean over the 21 rolls of on's best move, each reply node valued at k-1."""
        tot = 0.0
        for d1, d2 in _ROLLS21:
            w = 1 if d1 == d2 else 2
            ms = E.legal_moves(b, on, [d1, d2])
            if not ms:
                tot += w * neg(V(b, opp[on], k - 1, c2, own2, nb, na))
                continue
            if k - 1 > 0 and len(ms) > 8:
                ms = sorted(ms, key=lambda m: probs(m[0], opp[on])[1])[:8]
            tot += w * max(neg(V(m[0], opp[on], k - 1, c2, own2, nb, na)) for m in ms)
        return tot / 36.0

    def V(b, on, k, cube, own, na, nb):
        if k == 0 or b["offX"] == 15 or b["offO"] == 15:
            return leaf(b, on, cube, own, na, nb)
        nd = roll_avg(b, on, k, cube, own, na, nb)
        # cube dead only for the DOUBLER (winning the current cube already wins the match); the
        # taker's position never forbids a double (125898: black redouble at 3-away vs 2-away).
        if own not in (None, on) or (match and na <= cube):
            return nd
        dp = mwc(na - cube, nb) if match else cube
        return max(nd, min(roll_avg(b, on, k, 2 * cube, opp[on], na, nb), dp))

    V.roll_avg = roll_avg
    return V, neg, mwc


_CUBE_RUST = os.environ.get("TAVLATV_CUBE_RUST", "1") == "1"
# moves kept per roll inside the cube recursion: 1 = gnubg (0-ply best move), 8 = Python reference.
# XG A/B (5 matches, greedy checker search): 1 / 3 / 8 -> mean |PR-XG| .592 / .561 / .525, review
# 10.5s / 11.7s / 14.1s (gnubg ~51s). vs gnubg 2-ply cubes 1 and 8 are equal (82/86 same action).
_CUBE_SCREEN = int(os.environ.get("TAVLATV_CUBE_SCREEN", "8"))


def _cubeful_rs():
    """tavlatv_rs.cubeful_eval if the built module has it (else the Python _cf_engine reference)."""
    if not _CUBE_RUST:
        return None
    try:
        import tavlatv_rs
    except ImportError:
        return None
    return getattr(tavlatv_rs, "cubeful_eval", None)


@functools.lru_cache(maxsize=64)
def _met_flat(n, flag):
    """flat (n+1)^2 MWC table for tavlatv_rs.cubeful_eval: [a*(n+1)+b] = mwc_need_exact(a, b, flag)."""
    from met import mwc_need_exact
    return [mwc_need_exact(a, c, flag) if a and c else 0.0 for a in range(n + 1) for c in range(n + 1)]


_CUBE_XG = os.environ.get("TAVLATV_CUBE_XG", "1") == "1"   # XG match cube model in the Rust leaf
_REVIEW_CUBE_XG_PLY = int(os.environ.get("TAVLATV_REVIEW_CUBE_XG_PLY", "3"))


@functools.lru_cache(maxsize=64)
def _price_flat(n):
    """flat XG price table for the Rust XG cube leaf: [((a*(n+1)+b)*9+V)*4 ..+4] = prices_exact(a, b, V)."""
    import tavlatv_analyze as _ta
    out = []
    for a in range(n + 1):
        for b in range(n + 1):
            for v in range(9):
                out.extend(_ta.prices_exact(a, b, v) if v >= 1 else (1.0, 1.0, 1.0, 1.0))
    return out


def _cubeful_rec_equities(X, O, cube_val, owner, match_len, sa, sb, ply):
    """Recursive cubeful cube triple (doubler frame, same units as the Janowski-at-root triples).
    109077 redouble: gnubg 2-ply ND -.520 DT -1.328; root-Janowski -.542/-1.831; this -.549/-1.329."""
    from rust_bridge import own_to_physical
    match = match_len > 0
    b = own_to_physical(X, O)          # on roll = 'O' (engine convention)
    own = None if owner == 0 else ("O" if owner == 1 else "X")
    na, nb = (match_len - sa, match_len - sb) if match else (0, 0)
    flag = 1 if match and (na == 1 or nb == 1) else 0
    from met import mwc_need_exact

    def mwc(a, c):
        return mwc_need_exact(a, c, flag)

    rs = _cubeful_rs()
    if rs is not None:   # Rust port of _cf_engine (rayon over the 21 root rolls)
        met = _met_flat(match_len, flag) if match else []
        args = (b["X"], b["O"], b["barX"], b["barO"], b["offX"], b["offO"], "O", ply, cube_val, own or "",
                na, nb, met, match_len, _MONEY_JACOBY)
        import tavlatv_rs
        both = getattr(tavlatv_rs, "cubeful_nd_dt", None)   # one traversal for both lines (same numbers)
        kw = {"prices": _price_flat(match_len)} if (match and _CUBE_XG) else {}
        if both is not None:
            try:
                (nd, win), (dt, _w) = both(*args, _CUBE_SCREEN, **kw)
            except TypeError:   # lib without the XG leaf -> gnubg leaf
                (nd, win), (dt, _w) = both(*args, _CUBE_SCREEN)
        else:
            (nd, win), (dt, _w) = rs(*args, "nodouble", _CUBE_SCREEN), rs(*args, "doubletake", _CUBE_SCREEN)
    else:
        V, _neg, mwc = _cf_engine(match_len, sa, sb)
        nd = V.roll_avg(b, "O", ply, cube_val, own, na, nb)
        dt = V.roll_avg(b, "O", ply, 2 * cube_val, "X", na, nb)
        win = None
    if not match:
        return {"noDouble": nd / cube_val, "doubleTake": dt / cube_val, "doublePass": 1.0, "win": win}
    mw, ml = mwc(na - cube_val, nb), mwc(na, nb - cube_val)
    den = mw - ml
    if abs(den) < 1e-12:
        return {"noDouble": 0.0, "doubleTake": 0.0, "doublePass": 0.0, "win": win}
    emg = lambda m: (2.0 * m - mw - ml) / den
    return {"noDouble": emg(nd), "doubleTake": emg(dt), "doublePass": 1.0, "win": win}


def _cube_decision(eq):
    """gnubg proper cube action from a (ND, DT, DP) triple (doubler frame)."""
    nd, dt, dp = eq["noDouble"], eq["doubleTake"], eq["doublePass"]
    if dp < dt and nd > dp:
        return "too-good"
    if min(dt, dp) > nd:
        return "double-take" if dt <= dp else "double-pass"
    return "no-double"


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

    # Derin küp: PHP applyEval cubePlies gonderir (L1-10=2, L11/12=3). Motor destekliyorsa
    # (Rust bridge) N-ply pre-roll eval; yoksa (tam-Python xs) statik 0-ply (bugunku).
    cube_ply = int(pos.get("cubePlies", 0) or 0)
    cube_in = pos.get("cube") if isinstance(pos.get("cube"), dict) else {}
    owner = _owner_code(cube_in.get("owner"), turn)
    if (cube_ply > 0 and _LIVE_CUBE_RECURSIVE and _cubeful_rs() is not None
            and not (match_len > 0 and crawford)):
        # same recursive cubeful search as the review (gnubg n-ply, ~0.1s); the analyze_deep path
        # below ran into its 2s wall on every call (bot cube turn + bestLegalByGnubg N calls).
        # evaluate probs stay the cheap static ones (only bestLegalByGnubg ranks by them).
        eq = _cubeful_rec_equities(X, O, cube_value, owner, match_len, score_a, score_b,
                                   min(cube_ply, _LIVE_CUBE_MAX_PLY))
        eq.pop("win", None)
        r = xs.analyze(X, O, cube_value, owner, match_len, score_a, score_b, crawford)
        return {
            "gnubgid": pos.get("gnubgid"),
            "evaluate": [float(r["win"]), float(r["gammon"]), float(r["bg"]),
                         float(r["opp_gammon"]), float(r["opp_bg"])],
            "cube": {"proper": _PROPER.get(_cube_decision(eq), "no double"), "equities": eq},
            "diag": {"response_ms": int((time.monotonic() - t0) * 1000), "cube": "recursive"},
        }
    if cube_ply > 0 and hasattr(xs, "analyze_deep"):
        r = xs.analyze_deep(X, O, cube_value, 0, match_len, score_a, score_b, crawford,
                            ply=min(cube_ply, _LIVE_MAX_PLY))  # pre-roll: gnubg ply == motor ply (bkz _engine_ply)
    else:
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
    # PHP sends gnubg plies; motor counts XG-style (+1). ponytail: live cap motor 3 (gnubg 3 ->
    # motor 4 is ~20x slower, tens of seconds per move); L12 escalation keeps its deadline.
    plies = min(_engine_ply(int(pos.get("plies", 2))), _LIVE_MAX_PLY)

    # L12 adaptif (PHP BotMoveService applyEval zaten gonderir): base_ply taban +
    # yakin adaylari escalatePlies'a yukselt. Yalniz motor destekliyorsa (Rust bridge);
    # tam-Python xs'te metod yok -> plain analyze_moves'a duser (bugunku davranis).
    _sc = pos.get("score") or {}
    _tn = pos.get("turn", "white"); _op = "black" if _tn == "white" else "white"
    px = (xs.prices_for(int(pos.get("matchLength", 0) or 0), int(_sc.get(_tn, 0) or 0),
                        int(_sc.get(_op, 0) or 0), _cube_value(pos))
          if hasattr(xs, "prices_for") else None)
    if pos.get("adaptive") and hasattr(xs, "analyze_moves_adaptive"):
        moves = xs.analyze_moves_adaptive(
            X, O, dice, base_ply=plies,
            esc_ply=min(_engine_ply(int(pos.get("escalatePlies", plies))), _LIVE_MAX_PLY + 1),
            top_gap=float(pos.get("topGap", 0.040)),
            max_seconds=float(pos.get("maxSeconds", 10.0)),
            movefilter=pos.get("movefilter", "large"),
            mf_inner=_LIVE_MF_INNER, prices=px,
        )  # best->worst
    else:
        # fast=True: numpy forward (~3.5x), kalite-notr (benchmark: best-move uyumu
        # %100, loss delta 0.0001) — canli hint icin guvenli hizlandirma.
        kw = {"mf_inner": _LIVE_MF_INNER, "prices": px} if hasattr(xs, "analyze_deep") else {}  # Rust only
        moves = xs.analyze_moves(X, O, dice, ply=plies, fast=True, **kw)  # best->worst

    # Match play: rank by EMG at this score (bot + hint + played.loss all match-aware).
    turn = pos.get("turn", "white")
    opp = "black" if turn == "white" else "white"
    score = pos.get("score") or {}
    cube_in = pos.get("cube") if isinstance(pos.get("cube"), dict) else {}
    moves = _rank_moves(xs, moves, int(pos.get("matchLength", 0) or 0),
                        int(score.get(turn, 0) or 0), int(score.get(opp, 0) or 0), _cube_value(pos),
                        _owner_code(cube_in.get("owner"), turn), _cube_x(X, O))

    best_eq = moves[0]["equity"] if moves else 0.0
    hint = []
    for m in moves:
        hint.append({
            "move": m["move"],
            "equity": m["equity"],
            "eqdiff": best_eq - m["equity"],
            "steps": _gnubg_steps(m["move"]),  # 0-tabanli (PHP boardAfter + gnubg paritesi)
            # engine nets are gnubg-style cumulative: win>=gammon>=bg
            "details": {"probs": [
                m["win"], m["gammon"], m["bg"], m["opp_gammon"], m["opp_bg"],
            ]},
        })

    played = None
    played_steps = pos.get("playedSteps")
    if played_steps and moves:
        own_steps = _played_to_own_steps(played_steps, turn)
        played_sig = board_signature(X, O, own_steps)
        match = None
        for m in moves:
            if board_signature(X, O, move_to_steps(m["move"])) == played_sig:
                match = m
                break
        if match is not None:
            # equities already EMG in match play (_rank_moves) -> one formula for both
            played = {"move": match["move"], "loss": moves[0]["equity"] - match["equity"]}

    return {
        "gnubgid": pos.get("gnubgid"),
        "result": {"hint": hint},
        "played": played,
        "diag": {
            "plies_used": int(pos.get("plies", 2)), "engine_ply": plies,  # gnubg-scale (PHP gnubg_ply) + motor ply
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
        notation = m.group(2).strip()
        # XG-native dance text: treat as no-move (board unchanged, no decision) instead of letting
        # _notation_steps choke on "Cannot"/"Move" and break the game.
        if notation.lower() in ("cannot move", "can't move", "no move"):
            notation = ""
        return ("move", {"dice": dice, "notation": notation})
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


# ---- gnubg _reviewmatch port ------------------------------------------------
# Below is a FAITHFUL port of /opt/gnubg-service/gnubg_service.py _reviewmatch +
# _review_decision + _review_cube (2026-12-04), with only the two gnubg engine
# calls (hint / cube hint) swapped for the motor. Same LogEntry shape the PHP
# (prFromReviewLog, CheatScan best/notation) and the UI (MatReview: pos, dice,
# playedSteps, cands[].notation/steps/probs, seq, game, cube.*) consume.
# Structured frame: points[i] white +, black -; white point P = index P-1,
# black point P = index 24-P; steps {from,to: 0-23|'bar'|'off', die:0}.

_SIGN = {"white": 1, "black": -1}
_REVIEW_CUBE_MAX_SECONDS = 60.0
_REVIEW_CUBE_ESC_PLY = int(os.environ.get("TAVLATV_REVIEW_CUBE_ESC_PLY", "3"))  # 0 = off
# gnubg _reviewmatch: "set evaluation movefilter N 0 40 0 0" (accept top 40). The live bot's
# narrow filter (0,16,0.32) drops the real best move in review (856327 #24: loss .249 vs .057).
_REVIEW_MF = (40, 0, 0.0)
# Search BELOW the root candidates (gnubg per-level filters). "" = same as root (full width).
# XG A/B, 5 matches / 10 players / 382 checker decisions: full width, inner 0,16,0.32 and 0,8,0.16
# give mean |PR-XG| .520 / .520 (identical PRs) / .523, review time 457s / 187s / 105s.
# 0,1,0.0 = gnubg EvaluatePositionFull (each roll's reply picked at 0-ply, only it searched deeper):
# .525, played-best agree 351/382 (16: 350/382), 47s — gnubg's own review of the same matches ~10s/match.
_REVIEW_MF_INNER = tuple(float(v) if "." in v else int(v)
                         for v in os.environ.get("TAVLATV_REVIEW_MF_INNER", "0,1,0.0").split(",") if v) or None


_CUBE_RECURSIVE = os.environ.get("TAVLATV_CUBE_RECURSIVE", "1") == "1"  # gnubg-style recursive cubeful review
_LIVE_MAX_PLY = int(os.environ.get("TAVLATV_LIVE_MAX_PLY", "3"))
# live bot/hint: inner nodes pick each roll's reply like gnubg (0-ply best only; "" = root filter
# all the way down, the old behaviour). Cube: recursive Rust cubeful (0 = old analyze_deep path).
_LIVE_MF_INNER = tuple(float(v) if "." in v else int(v)
                       for v in os.environ.get("TAVLATV_LIVE_MF_INNER", "0,1,0.0").split(",") if v) or None
_LIVE_CUBE_RECURSIVE = os.environ.get("TAVLATV_LIVE_CUBE_RECURSIVE", "1") == "1"
# recursive cube depth cap: ply 2 ~0.06s, ply 3 ~24s (8 replies per roll at every level) -> live 2.
_LIVE_CUBE_MAX_PLY = int(os.environ.get("TAVLATV_LIVE_CUBE_MAX_PLY", "2"))


def _engine_ply(gnubg_plies):
    """CHECKER decisions only: gnubg N-ply -> motor ply N+1. (Pre-roll CUBE evals: gnubg N-ply ==
    motor eval_pos N — both are N chance layers; 125898 10 cubes: motor 2 |dwin| .34 in 0.3s vs
    motor 3 .42 in 20s. The +1 here is because the motor's checker ply counts the move itself.) The motor counts XG-style (ply 1 = static eval) and its
    net only reads 'just-moved' positions right, so EVEN motor plies are off by a tempo
    (856327 #9: ply2 win .43/gammon .41 vs gnubg .64/.20; pre-roll cube ply0/2 flip the
    decision). gnubg 2-ply == motor 3-ply (same best move, sane probs)."""
    return max(0, int(gnubg_plies)) + 1


def _initial_pos():
    return {
        "points": [-2, 0, 0, 0, 0, 5, 0, 3, 0, 0, 0, -5, 5, 0, 0, 0, -3, 0, -5, 0, 0, 0, 0, 2],
        "bar": {"white": 0, "black": 0},
        "off": {"white": 0, "black": 0},
        "turn": "white",
    }


def _apply_our_steps(points, bar, steps, turn):
    """Apply Step[] (with single-checker hits) -> (points, bar)."""
    pts = [int(x) for x in points]
    b = {"white": int((bar or {}).get("white", 0) or 0), "black": int((bar or {}).get("black", 0) or 0)}
    sign = _SIGN[turn]
    opp = "black" if turn == "white" else "white"
    for st in steps:
        frm, to = st.get("from"), st.get("to")
        if frm == "bar":
            b[turn] -= 1
        else:
            pts[int(frm)] -= sign
        if to != "off":
            t = int(to)
            if pts[t] == -sign:  # blot -> hit
                pts[t] = 0
                b[opp] += 1
            pts[t] += sign
    return pts, b


def _pt_index(turn, tok):
    """mover point token -> structured index / 'bar' / 'off' (25=bar, 0=off dialect too).

    Case-insensitive: XG-native .mat exports capitalise 'Bar'/'Off' while our own exports use
    lowercase. int('Bar') used to raise -> _notation_steps threw -> _plan_game dropped the rest
    of the game (only the pre-first-Bar prefix scored -> wildly low PR on XG-exported matches).
    """
    tl = tok.lower()
    if tl in ("bar", "off"):
        return tl
    p = int(tok)
    if p == 25:
        return "bar"
    if p == 0:
        return "off"
    return (p - 1) if turn == "white" else (24 - p)


def _notation_steps(turn, notation):
    """'8/5 6/5', 'bar/20', '13/7*/2', '24/18(2)' -> Step[] (mover frame)."""
    steps = []
    for token in notation.split():
        token = token.replace("*", "")
        count = 1
        if "(" in token:
            base, _, rest = token.partition("(")
            count = int(rest.rstrip(")") or "1")
            token = base
        parts = token.split("/")
        for _ in range(count):
            for i in range(len(parts) - 1):
                steps.append({"from": _pt_index(turn, parts[i]), "to": _pt_index(turn, parts[i + 1]), "die": 0})
    return steps


def _steps_to_notation(turn, steps):
    def loc(idx):
        if idx in ("bar", "off"):
            return idx
        p = int(idx)
        return str(p + 1) if turn == "white" else str(24 - p)
    parts = ["%s/%s" % (loc(s.get("from")), loc(s.get("to"))) for s in (steps or [])]
    return " ".join(parts) if parts else "(pas)"


def _probs6(m):
    """engine cumulative (win, gammon, bg, opp_gammon, opp_bg) -> UI exclusive [wn,wg,wb,ln,lg,lb]."""
    w, wg, wb = float(m["win"]), float(m["gammon"]), float(m["bg"])
    lg, lb = float(m.get("opp_gammon", 0.0)), float(m.get("opp_bg", 0.0))
    lose = max(0.0, 1.0 - w)
    return [max(0.0, w - wg), max(0.0, wg - wb), max(0.0, wb),
            max(0.0, lose - lg), max(0.0, lg - lb), max(0.0, lb)]


def _owner_code(cube_owner, mover):
    """structured owner ('white'/'black'/None) -> engine (0=center, 1=mover/X, -1=O)."""
    if cube_owner is None:
        return 0
    return 1 if cube_owner == mover else -1


def _review_decision(xs, pos_points, bar, off, turn, dice, played_steps, match_len, plies,
                     score, cube_val, owner=0):
    """One checker decision -> LogEntry (gnubg _review_decision shape)."""
    entry = {
        "player": turn,
        "pos": {"points": list(pos_points), "bar": dict(bar), "off": dict(off), "turn": turn},
        "dice": list(dice),
        "playedSteps": played_steps,
        "notation": None, "best": None, "loss": 0.0, "cands": [], "probs": None,
    }
    opp = "black" if turn == "white" else "white"
    pos = {"points": pos_points, "bar": bar, "turn": turn}
    try:
        X, O = structured_to_own(pos)
        kw = ({"mf": _REVIEW_MF, "mf_inner": _REVIEW_MF_INNER,
               "prices": xs.prices_for(match_len, int(score.get(turn, 0)), int(score.get(opp, 0)), cube_val)}
              if hasattr(xs, "analyze_deep") else {})  # Rust only
        moves = xs.analyze_moves(X, O, dice, ply=plies, fast=True, **kw)
        moves = _rank_moves(xs, moves, match_len, int(score.get(turn, 0)), int(score.get(opp, 0)), cube_val,
                            owner, _cube_x(X, O))
    except Exception as e:  # noqa: BLE001 — gnubg parity: error on the entry, review goes on
        entry["error"] = str(e)
        return entry
    if not moves:
        return entry
    cands = [{"notation": m["move"], "equity": float(m["equity"]),
              "steps": _notation_steps(turn, m["move"]), "probs": _probs6(m)} for m in moves]
    entry["cands"] = cands
    entry["best"] = cands[0]["notation"]
    entry["probs"] = cands[0]["probs"]
    try:
        played_after = _apply_our_steps(pos_points, bar, played_steps, turn)
        matched = next((c for c in cands
                        if _apply_our_steps(pos_points, bar, c["steps"], turn) == played_after), None)
    except Exception:  # noqa: BLE001
        matched = None
    if matched is not None:
        entry["notation"] = matched["notation"]
        entry["loss"] = max(0.0, cands[0]["equity"] - matched["equity"])
        entry["probs"] = matched["probs"]
    else:  # played not among engine candidates -> gnubg parity: notation from steps, loss unknown
        entry["notation"] = _steps_to_notation(turn, played_steps)
        entry["loss"] = 0.0
    sa, sb = int(score.get(turn, 0)), int(score.get(opp, 0))
    if (matched is not None and entry["loss"] > 0 and _CHK_REC_PLY > 0 and match_len > 0 and _CUBE_XG
            and match_len - sa > 1 and match_len - sb > 1):
        try:
            rec = _chk_rec_loss(pos_points, bar, off, turn, cands[0]["steps"], matched["steps"],
                                cube_val, owner, match_len, sa, sb)
            if rec is not None:
                entry["loss"] = rec
        except Exception:  # noqa: BLE001 — keep the ranking loss
            pass
    return entry


# Checker loss = recursive XG-cubeful EMG of best vs played post-move positions (opponent on roll).
# 40 XG matches, 1658 decisions: mean|loss-XG| .0123 -> .0105, small-loss over-penalty 8.74 -> 7.74
# (XG 5.64); ~40 ms per penalised decision at 2 plies. 0 = ranking loss only.
_CHK_REC_PLY = int(os.environ.get("TAVLATV_CHECKER_REC_PLY", "2"))
# Contested near-tie checker decisions (2-ply loss < THR EMG) re-evaluated deeper, like the cube
# path (_REVIEW_CUBE_XG_PLY) and missed-double re-escalate: XG deepens contested decisions, so our
# 2-ply loss is noisy exactly where biasdec shows the residual +PR bias concentrates (small bucket,
# both over- and under-penalty). 0 = off.
_CHK_ESC_PLY = int(os.environ.get("TAVLATV_CHECKER_ESC_PLY", "0"))  # 0 = off until A/B-validated
_CHK_ESC_THR = float(os.environ.get("TAVLATV_CHECKER_ESC_THR", "0.08"))


def _chk_rec_loss(points, bar, off, turn, best_steps, played_steps, cube_val, owner, match_len, sa, sb):
    import tavlatv_rs, met
    from rust_bridge import own_to_physical
    opp = "black" if turn == "white" else "white"
    na, nb = match_len - sa, match_len - sb
    oc = "" if owner == 0 else ("X" if owner == 1 else "O")      # X = mover, O = opponent (on roll)

    def mover_mwc(steps, ply):
        pts, b = _apply_our_steps(points, bar, steps, turn)
        Xo, Mo = structured_to_own({"points": pts, "bar": b, "turn": opp})
        p = own_to_physical(Xo, Mo)
        v, _ = tavlatv_rs.cubeful_eval(p["X"], p["O"], p["barX"], p["barO"], p["offX"], p["offO"], "O",
                                       ply, cube_val, oc, nb, na, _met_flat(match_len, 0), match_len,
                                       False, "value", _CUBE_SCREEN, prices=_price_flat(match_len))
        return 1.0 - v

    mw, ml = _emg_ends(na, nb, cube_val)
    if mw - ml <= 1e-9:
        return None

    def loss_at(ply):
        return max(0.0, 2.0 * (mover_mwc(best_steps, ply) - mover_mwc(played_steps, ply)) / (mw - ml))

    loss = loss_at(_CHK_REC_PLY)
    if _CHK_ESC_PLY > _CHK_REC_PLY and 0.0 < loss < _CHK_ESC_THR:
        loss = loss_at(_CHK_ESC_PLY)
    return loss


def _review_cube(xs, pos_points, bar, off, decider, chosen, cube_val, cube_owner, match_len,
                 plies, score, crawford):
    """One cube action -> LogEntry with cube{chosen,isResponse,win,equity,equities,recommended,...}.

    Equities are in the DOUBLER (mover) frame: for a response the board AND the scores
    flip to the doubler (regression: test_cube_response_uses_doubler_score_frame).
    """
    is_response = chosen in ("take", "drop")
    mover = ("black" if decider == "white" else "white") if is_response else decider
    other = "black" if mover == "white" else "white"
    snap = {"points": list(pos_points), "bar": dict(bar), "off": dict(off), "turn": decider,
            "cube": {"value": cube_val, "owner": cube_owner}}
    cube = {"chosen": chosen, "isResponse": is_response, "win": 0.0, "equity": 0.0,
            "equities": {}, "highlight": None, "recommended": chosen, "recommendedText": None,
            "correct": True, "loss": 0.0}
    entry = {"player": decider, "pos": snap, "notation": chosen, "best": chosen,
             "loss": 0.0, "cube": cube}
    sa, sb = int(score.get(mover, 0)), int(score.get(other, 0))
    try:
        X, O = structured_to_own({"points": pos_points, "bar": bar, "turn": mover})
        owner = _owner_code(cube_owner, mover)
        recursive = plies > 0 and _CUBE_RECURSIVE and hasattr(xs, "analyze_deep") and not (match_len > 0 and crawford)
        # XG cube model: 3-ply matches XG level 3 (ND .0003 / DT .0012 median, 40 positions) at 0.05s;
        # 2-ply swings on the even ply (m7 redouble DT -.99 vs XG -.75).
        cply = max(plies, _REVIEW_CUBE_XG_PLY) if (match_len > 0 and _CUBE_XG) else plies
        eq = _cubeful_rec_equities(X, O, cube_val, owner, match_len, sa, sb, cply) if recursive else None
        win = eq.pop("win", None) if eq else None
        if win is not None:   # Rust recursion also gave the cubeless win along its moves (no 2nd search)
            r = {"win": win, "cube_decision": _cube_decision(eq)}
        elif hasattr(xs, "analyze_deep"):  # offline review: no live deadline (truncation skews equities)
            r = xs.analyze_deep(X, O, cube_val, owner, match_len, sa, sb, crawford, ply=plies,
                                max_seconds=_REVIEW_CUBE_MAX_SECONDS)
        else:
            r = xs.analyze(X, O, cube_val, owner, match_len, sa, sb, crawford)
        if eq is not None:
            pass
        elif match_len > 0 and not crawford:
            eq = _match_cube_equities(xs, r, match_len - sa, match_len - sb, cube_val, owner, _cube_x(X, O))
        else:
            # money (and Crawford): gnubg Cl2CfMoney triple — was a threshold proxy (ND=0.5 fixed)
            # that blew money cube PR up (109077 white 362 vs gnubg 202).
            eq = _money_cube_equities_cf(r, owner, _cube_x(X, O))
    except Exception as e:  # noqa: BLE001
        cube["error"] = str(e)
        return entry
    cube["equities"] = eq
    cube["recommendedText"] = _PROPER.get(r.get("cube_decision"))
    mover_win = float(r["win"]) * 100.0

    noD, dbT, dbP = eq["noDouble"], eq["doubleTake"], eq["doublePass"]
    if is_response:
        cube["win"] = max(0.0, 100.0 - mover_win)
        take_v, pass_v = -dbT, -dbP
        best = max(take_v, pass_v)
        rec = "take" if take_v >= pass_v else "drop"
        chosen_v = take_v if chosen == "take" else pass_v
        cube["highlight"] = "doubleTake" if rec == "take" else "doublePass"
    else:
        cube["win"] = mover_win
        double_v = min(dbT, dbP)
        best = max(noD, double_v)
        rec = "double" if double_v > noD else "no-double"
        chosen_v = double_v if chosen == "double" else noD
        cube["highlight"] = "noDouble" if rec == "no-double" else ("doubleTake" if dbT <= dbP else "doublePass")
    cube["recommended"] = rec
    cube["equity"] = best
    cube["loss"] = max(0.0, best - chosen_v)
    cube["correct"] = cube["loss"] < 0.001
    entry["loss"] = cube["loss"]
    return entry


def reviewmatch_response(mat_text: str, plies: int = 2, progress_key=None) -> dict:
    """Move-by-move review log — the AUTHORITATIVE PR source (gnubg _reviewmatch port).

    {"ok", "matchLength", "names", "decisions", "log":[LogEntry...]}. Checker entries carry
    the full EMG-ranked candidate list + played loss; cube entries carry the 3 doubler-frame
    equities; synthetic 'no-double' entries mark missed doubles (not in Crawford). A corrupt
    move stops that game, keeping the valid prefix.
    """
    xs = _engine()
    eply = _engine_ply(plies)
    out = {"ok": False, "log": []}
    if not mat_text or not mat_text.strip():
        out["error"] = "empty-mat"
        out["matchLength"] = 0
        out["names"] = ["White", "Black"]
        return out

    match_len, names, games, game_scores = _parse_mat_games(mat_text)
    out["matchLength"] = match_len or 0
    out["names"] = names or ["White", "Black"]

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

    # Crawford game = first game whose start score has someone at match_len-1 (cube dead).
    crawford_gi = None
    if match_len and match_len > 0:
        for ci, cs in enumerate(game_scores):
            if cs and max(cs.get("white", 0), cs.get("black", 0)) == match_len - 1:
                crawford_gi = ci
                break

    def move_task(p, bar, off, color, dice, steps, gscore, cube_val, cube_owner, first_move, is_crawford):
        e = _review_decision(xs, p, bar, off, color, dice, steps, match_len, eply, gscore, cube_val,
                             _owner_code(cube_owner, color))
        e["pos"]["cube"] = {"value": cube_val, "owner": cube_owner}
        # Missed double (speed-gated like gnubg): only when mover may double and is ahead.
        md = None
        if not first_move and not is_crawford and (cube_owner is None or cube_owner == color):
            pr = e.get("probs")
            win = (pr[0] + pr[1] + pr[2]) if pr else 1.0
            if win >= 0.5:
                md = _review_cube(xs, p, bar, off, color, "no-double",
                                  cube_val, cube_owner, match_len, plies, gscore, is_crawford)
                mc = md.get("cube") or {}
                if (_REVIEW_CUBE_ESC_PLY > plies and not (match_len > 0 and _CUBE_XG)
                        and mc.get("recommended") == "double"
                        and (mc.get("loss") or 0.0) >= 0.001):
                    # 2-ply over-penalises missed doubles vs XG (40 XG matches: 3.04 vs 1.37; at 3-ply
                    # 1.39 vs 1.35). Full 3-ply cube = ~30x review time, so re-check only flagged ones.
                    md = _review_cube(xs, p, bar, off, color, "no-double", cube_val, cube_owner,
                                      match_len, _REVIEW_CUBE_ESC_PLY, gscore, is_crawford)
                    mc = md.get("cube") or {}
                if not (mc.get("recommended") == "double" and (mc.get("loss") or 0.0) >= 0.001):
                    md = None
        return e, md

    # Decisions are independent given the replayed positions (the engine calls release the GIL and
    # the Rust leaf cache is deterministic) -> evaluate them concurrently, assemble the log in order.
    # Fills the cores the per-decision fork/join leaves idle; output is identical to 1 thread.
    from concurrent.futures import ThreadPoolExecutor
    plan = []  # (kind, gi, payload) in file order
    with ThreadPoolExecutor(max(1, _REVIEW_THREADS)) as ex:
        for gi, g in enumerate(games):
            _plan_game(ex, plan, gi, g, game_scores, crawford_gi, xs, match_len, plies, move_task)
        log = []
        for kind, gi, x in plan:
            if kind == "move":
                e, md = x.result()
                if md is not None:
                    md["seq"] = len(log)
                    md["game"] = gi
                    log.append(md)
            else:
                e = x.result() if kind == "cube" else x
            e["seq"] = len(log)
            e["game"] = gi
            log.append(e)
            if kind in ("move", "cube"):
                done += 1
                _write_progress(progress_key, done, total)

    out["log"] = log
    out["decisions"] = len([e for e in log if e.get("pos") and not e.get("cube")
                            and e.get("notation") != "(no move)"])
    out["ok"] = out["decisions"] > 0
    if not out["ok"]:
        out["error"] = "no-moves-extracted"
    return out


_REVIEW_THREADS = int(os.environ.get("TAVLATV_REVIEW_THREADS", "4") or 1)


def _plan_game(ex, plan, gi, g, game_scores, crawford_gi, xs, match_len, plies, move_task):
    """Replay one game (cheap, mat-only) and queue its engine work in file order."""
    pos = _initial_pos()
    cube_val = 1
    cube_owner = None
    first_move = True
    gscore = game_scores[gi] if gi < len(game_scores) else {"white": 0, "black": 0}
    is_crawford = gi == crawford_gi
    for (color, kind, data) in g:
        if kind == "cube":
            if data in ("double", "take", "drop"):
                plan.append(("cube", gi, ex.submit(
                    _review_cube, xs, pos["points"], pos["bar"], pos["off"], color, data,
                    cube_val, cube_owner, match_len, plies, gscore, is_crawford)))
            else:  # beaver etc. — placeholder (board still shown)
                snap = {"points": list(pos["points"]), "bar": dict(pos["bar"]),
                        "off": dict(pos["off"]), "turn": color,
                        "cube": {"value": cube_val, "owner": cube_owner}}
                plan.append(("static", gi, {
                    "player": color, "pos": snap,
                    "cube": {"chosen": data, "win": 0, "equity": 0,
                             "recommended": data, "correct": True},
                    "notation": data, "best": data, "loss": 0.0}))
            if data == "take":
                cube_val *= 2
                cube_owner = color
            continue
        if kind != "move":
            continue
        notation = data["notation"]
        dice = data["dice"]
        if not notation:  # dance: board + dice shown, no analysis
            snap = {"points": list(pos["points"]), "bar": dict(pos["bar"]),
                    "off": dict(pos["off"]), "turn": color,
                    "cube": {"value": cube_val, "owner": cube_owner}}
            plan.append(("static", gi, {"player": color, "dice": dice, "notation": "(no move)",
                                        "pos": snap, "best": None, "loss": 0.0}))
            continue
        try:
            steps = _notation_steps(color, notation)
        except Exception:  # noqa: BLE001
            break  # corrupt notation -> stop this game
        if len(dice) < 2 or not steps:
            continue
        try:
            pts, bar = _apply_our_steps(pos["points"], pos["bar"], steps, color)
        except Exception:  # noqa: BLE001
            break
        off = dict(pos["off"])
        off[color] += sum(1 for s in steps if s.get("to") == "off")
        w = sum(x for x in pts if x > 0) + bar["white"] + off["white"]
        b = sum(-x for x in pts if x < 0) + bar["black"] + off["black"]
        if w != 15 or b != 15:
            break  # corrupt .mat -> stop this game, keep prefix
        plan.append(("move", gi, ex.submit(
            move_task, pos["points"], pos["bar"], pos["off"], color, dice, steps, gscore,
            cube_val, cube_owner, first_move, is_crawford)))
        pos["points"], pos["bar"], pos["off"] = pts, bar, off
        first_move = False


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
