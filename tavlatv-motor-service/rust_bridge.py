"""Rust motor köprüsü (tavlatv_rs) — tavlatv-motor-service adaptörü için.

Derin checker aramasını (analyze_moves) + L12 adaptif aramayı (analyze_moves_adaptive)
Rust native motora yönlendirir. Geri kalan HER ŞEY (statik eval `analyze`, cube/MWC/MET,
`luck`, `_xe`, `_xa`, `_move_mwc`) Python motoruna (tavlatv_server) OLDUĞU GİBİ delege
edilir — Faz-3 kararı: küp karar matematiği Python'da bit-exact kalır.

Bayrak: ortam `TAVLATV_USE_RUST=1` → contract._engine() bu modülü döndürür.
Kapalıyken (varsayılan) eski tam-Python motor çalışır → sıfır davranış değişimi.

L12 adaptif: PHP BotMoveService zaten /analyze'e adaptive/escalatePlies/topGap/
maxSeconds/movefilter alanlarını gönderir (gnubg sözleşmesi). contract.analyze_response
`pos['adaptive']` + hasattr ile bu metodu çağırır → Rust analyze_adaptive (base_ply taban,
en-iyiyle topGap içindeki yakın adayları escalatePlies'a yükselt, maxSeconds yumuşak duvar).

Doğruluk (ship-öncesi fixture `test_bridge.py` ile çapalanır):
  - eval = bit-exact XG: net0/net2/net3 maxdiff-0, bearoff DB-exact, net200/blend round-6.
  - flat52 == engine.py fiziksel board (AYNI koordinat) → doğrudan dict-key join.
  - notasyon = Python'un UCUZ ply-0 move-gen'inden (fmt_move) → PHP/BotMoveService
    ile BYTE-AYNI (Rust'tan notasyon üretilmez → reconstruction riski yok).
"""
import os

# numpy (pulled in by the Python engine) starts OpenBLAS worker threads that busy-wait; under perf
# they took ~55% of samples, competing with the Rust rayon search. Must be set before numpy loads.
os.environ.setdefault("OPENBLAS_NUM_THREADS", "1")

import tavlatv_rs  # noqa: E402
import tavlatv_server as _srv
import tavlatv_search as _search
import engine as _eng

# --- xs yüzeyinin contract'ın kullandığı parçalarını delege et ---------------
analyze = _srv.analyze                 # statik küp/diceless eval (Python, bit-exact)
_py_luck = _srv.luck                   # Python reference (luck below = Rust)


def own_to_physical(X, O):
    """_srv.own_to_physical + real borne-off counts. The engine helper hard-codes off=0, so a
    side with checkers off looked like it had 'missing' checkers -> gammon/race inputs wrong
    (money 109077 #27: 3 off, win .56 / opp_gammon .02 vs gnubg .96 / 0). off = 15 - board - bar.
    ponytail: fixed here (adapter), engine core untouched until "yeni motora gec"."""
    b = _srv.own_to_physical(X, O)
    b["offX"] = 15 - sum(b["X"].values()) - b["barX"]
    b["offO"] = 15 - sum(b["O"].values()) - b["barO"]
    return b


_move_mwc = _srv._move_mwc             # EMG kaybı (contract._emg_loss)
_xa = _srv._xa                         # x_mwc / MET (contract._match_cube_equities)
_xe = _srv._xe                         # physical_to_own (contract checker/cube/luck)


def _env_mf(name, default):
    v = os.environ.get(name)
    if not v:
        return default
    try:
        a, e, t = v.split(",")
        return (int(a), int(e), float(t))
    except (ValueError, TypeError):
        return default


# extra<0 = tam-genişlik. gnubg _MOVEFILTERS: normal(0,8,0.16) large(0,16,0.32).
# 'large' KASITLI olarak cömert (≥ gnubg-large; XG-or-better, az-budama) — env ile ayarlanır.
_MF_DEEP = _env_mf("TAVLATV_RS_MF", (0, 24, 0.5))
_MF_FULL = (-1, -1, 0.0)
_MF_NAMES = {"normal": (0, 8, 0.16), "large": _MF_DEEP}
# Küp (analyze_position) sert zaman duvari: derin+cömert-mf bazi pozisyonlarda saniyeler
# (canli bot turunun buyuk parcasi). 0 = sinirsiz. Env ile ayarlanir.
_CUBE_MAX_SECONDS = float(os.environ.get("TAVLATV_RS_CUBE_MAX_SECONDS", "4") or 4)
_PARALLEL = os.environ.get("TAVLATV_RS_PARALLEL", "1") != "0"
_DEEP_PLY = int(os.environ.get("TAVLATV_RS_DEEP_PLY", "3") or 3)


def _mf_for_ply(ply):
    # ply<=2 tam-genişlik (ucuz, xs ile birebir); derin plylerde cömert budama.
    return _MF_DEEP if ply >= _DEEP_PLY else _MF_FULL


def _mf_resolve(movefilter, ply):
    if movefilter and movefilter in _MF_NAMES:
        return _MF_NAMES[movefilter]
    return _mf_for_ply(ply)


_SCORE_AWARE = os.environ.get("TAVLATV_SCORE_AWARE", "1") == "1"


def prices_for(match_len, score_a, score_b, cube_value=1):
    """XG score-aware move choice: (on-roll, opponent) gammon prices (G, Go, Bg, Bo) from XG's
    price table (prices_exact). None = money / disabled -> Rust keeps the money path bit-exact."""
    if not _SCORE_AWARE or match_len <= 0:
        return None
    na, nb = match_len - score_a, match_len - score_b
    return (tuple(_xa.prices_exact(na, nb, cube_value)), tuple(_xa.prices_exact(nb, na, cube_value)))


def _pkw(prices):
    return {"prices": prices} if prices is not None else {}   # old libs have no `prices` kwarg


def _dummy_cb(flat, on):
    # Arama TAMAMEN native (static_full_native hep Some) → callback asla çağrılmaz.
    return (0.0, 0.0, 0.0, 0.0, 0.0, 0.0)


def _flat_key(nb):
    """engine.py fiziksel board dict -> 52-int flat tuple (Rust flat52 ile aynı)."""
    return tuple(
        [nb["X"].get(p, 0) for p in range(1, 25)]
        + [nb["O"].get(p, 0) for p in range(1, 25)]
        + [nb["barX"], nb["barO"], nb["offX"], nb["offO"]]
    )


def _notation_map(board, dice):
    """flat52 -> notasyon. UCUZ ply-0 move-gen (fmt_move = canlı/PHP ile birebir).
    flat52 == fiziksel board olduğundan Rust sonucuyla doğrudan anahtarla eşleşir."""
    # movegen only — the old route (_search.analyze ply 0) also ran a Python NN eval per move,
    # ~5% of a whole review, just to read the subs back. Same legal set + same no-move entry.
    legal = _eng.legal_moves(board, "O", dice) or [(board, [])]
    return {_flat_key(nb): _eng.fmt_move(subs, board, "O") for nb, subs in legal}


def _join(board, dice, rust):
    """Rust [(flat52,[eq,win,g,bg,og,obg]), ...] -> analyze_moves dict listesi."""
    notation = _notation_map(board, dice)
    out = []
    for flat, v in rust:
        out.append({
            "move": notation[tuple(flat)],   # KeyError = legal-move seti tutmuyor (bug)
            "equity": v[0], "win": v[1], "gammon": v[2], "bg": v[3],
            "opp_gammon": v[4], "opp_bg": v[5],
        })
    return out


def analyze_deep(X, O, cube_value=1, cube_owner=0, match_len=0, score_a=0,
                 score_b=0, crawford=False, ply=2, max_seconds=None):
    """Derin küp: N-ply (pre-roll) CUBELESS probs Rust'tan (`analyze_position`),
    küp matematiği (cubeless/cubeful/mwc/cube_decision) xs'in `_xa`'sından — Faz-3:
    karar matematiği bit-exact Python kalır. ply<=0 → statik xs.analyze (bugünkü).

    tavlatv_server.analyze ile AYNI dict (win/gammon/bg/opp_*/cubeless/cubeful/mwc/
    cube_decision), yalnız probs 0-ply yerine N-ply.
    """
    if ply <= 0:
        return _srv.analyze(X, O, cube_value, cube_owner, match_len,
                            score_a, score_b, crawford)
    board = own_to_physical(X, O)
    v = tavlatv_rs.analyze_position(
        "", board["X"], board["O"], board["barX"], board["barO"],
        board["offX"], board["offO"], "O", int(ply),
        _MF_DEEP[0], _MF_DEEP[1], _MF_DEEP[2],
        _CUBE_MAX_SECONDS if max_seconds is None else float(max_seconds), _dummy_cb,
        **_pkw(prices_for(match_len, score_a, score_b, cube_value)),
    )  # [eq, win, gammon, bg, opp_gammon, opp_bg] (on-roll perspektifi)
    win, gammon, bg, ogammon, obg = v[1], v[2], v[3], v[4], v[5]

    # tavlatv_server.analyze kuyruğunun BİREBİR kopyası (probs Rust'tan):
    if match_len > 0:
        cubeless = _xa.match_equity(win, gammon, bg, ogammon, obg,
                                    score_a, score_b, match_len)
    else:
        cubeless = _xa.cubeless_equity(win, gammon, bg, ogammon, obg)
    cubeful = _xa.cubeful_equity_exact(
        win, gammon, bg, ogammon, obg,
        match_len - score_a if match_len > 0 else -1,
        match_len - score_b if match_len > 0 else -1,
        cube_value)
    mwc = (_xa.x_mwc(win, gammon, bg, ogammon, obg,
                     match_len - score_a, match_len - score_b, cube_value)
           if match_len > 0 else None)
    cube_d = _xa.cube_decision(win, gammon, bg, ogammon, obg, match_len,
                               score_a, score_b, cube_value, crawford)
    return {
        "win": win, "gammon": gammon, "bg": bg,
        "opp_win": 1 - win, "opp_gammon": ogammon, "opp_bg": obg,
        "cubeless": cubeless, "cubeful": cubeful, "mwc": mwc,
        "cube_decision": cube_d,
    }


def analyze_moves(X, O, dice, ply=2, top_k=None, fast=True, mf=None, mf_inner=None, prices=None):
    """tavlatv_server.analyze_moves'un drop-in'i — derin probs Rust'tan.

    Dönen her öğe: {move, equity, win, gammon, bg, opp_gammon, opp_bg} (en iyiden
    kötüye), tam-Python analyze_moves ile aynı şekil. `top_k`/`fast` imza uyumu için.
    """
    board = own_to_physical(X, O)
    mf = mf or _mf_for_ply(ply)  # mf: (accept, extra, thr) override (offline review: wider)
    rust = tavlatv_rs.analyze(
        "", board["X"], board["O"], board["barX"], board["barO"],
        board["offX"], board["offO"], "O", list(dice), int(ply),
        mf[0], mf[1], mf[2], _PARALLEL, _dummy_cb, tuple(mf_inner) if mf_inner else None,
        **_pkw(prices),
    )
    return _join(board, dice, rust)


def analyze_moves_adaptive(X, O, dice, base_ply=3, esc_ply=4, top_gap=0.040,
                           max_seconds=10.0, movefilter="large", mf_inner=None, prices=None):
    """L12 adaptif: base_ply taban analiz, en-iyiyle top_gap içindeki yakın adayları
    esc_ply'a yükselt (yakın-berabere'yi derinlikle kır), maxSeconds yumuşak duvar.
    Dönüş şekli analyze_moves ile aynı (en iyiden kötüye, notasyonlu)."""
    board = own_to_physical(X, O)
    mf = _mf_resolve(movefilter, base_ply)
    rust = tavlatv_rs.analyze_adaptive(
        "", board["X"], board["O"], board["barX"], board["barO"],
        board["offX"], board["offO"], "O", list(dice),
        int(base_ply), int(esc_ply), float(top_gap),
        mf[0], mf[1], mf[2], _PARALLEL, float(max_seconds), _dummy_cb,
        tuple(mf_inner) if mf_inner else None, **_pkw(prices),
    )
    return _join(board, dice, rust)


def luck(X, O, dice, match_len=0, score_a=0, score_b=0, cube_value=1):
    """tavlatv_server.luck on the Rust search (same contract/fields): luck = best move with the
    actual roll (0-ply) - 1-ply 36-roll average. Differences vs the Python reference: bit-exact
    forward instead of numpy fast (~1e-4), and real borne-off counts (own_to_physical fix)."""
    b = own_to_physical(X, O)
    args = ("", b["X"], b["O"], b["barX"], b["barO"], b["offX"], b["offO"], "O")
    eq_avg, win_avg, g_avg, bg_avg, og_avg, obg_avg = tavlatv_rs.analyze_position(
        *args, 1, -1, -1, 0.0, 0.0, _dummy_cb)
    moves = tavlatv_rs.analyze(*args, list(dice), 0, -1, -1, 0.0, False, _dummy_cb)
    if not moves:  # a dance is NOT skipped: Rust returns the unchanged board (Python does the same)
        return {"equity_luck": 0.0, "roll_equity": eq_avg, "avg_equity": eq_avg,
                "mwc_luck": None, "rating": "neutral"}
    eq_act, win_act, g_act, bg_act, og_act, obg_act = moves[0][1]
    result = {"equity_luck": eq_act - eq_avg, "roll_equity": eq_act,
              "avg_equity": eq_avg, "mwc_luck": None}
    if match_len > 0:
        na, nb = match_len - score_a, match_len - score_b
        mwc_avg = _xa.x_mwc(win_avg, g_avg, bg_avg, og_avg, obg_avg, na, nb, cube_value)
        mwc_act = _xa.x_mwc(win_act, g_act, bg_act, og_act, obg_act, na, nb, cube_value)
        result.update(mwc_luck=mwc_act - mwc_avg, roll_mwc=mwc_act, avg_mwc=mwc_avg,
                      rating=_srv.classify_luck(mwc_act - mwc_avg, joker=0.020, lucky=0.007))
    else:
        result["rating"] = _srv.classify_luck(eq_act - eq_avg)
    return result
