"""
TavlaTVMotor sinir agi ile arama (search) motoru — TavlaTVMotor'un 1-ply/2-ply/... analizine karsilik.

Net0 (250->256->5) statik pozisyon degerlendirmesi verir; bu modul uzerine
expectimax aramasi koyarak hamle secimi + equity + win/gammon/bg uretir.

Ply tanimi (TavlaTVMotor/GNUBG standarti):
  0-ply : statik NN degeri (zar yok).
  1-ply : oyuncu zar atar, en iyi hamleyi oynar, sonucu statik degerlendirir.
  2-ply : + rakip zar atar, en iyi hamlesini oynar, statik degerlendirir.
  3/4-ply : birer seviye daha.

Degerler: equity + (win, gammon, bg, opp_gammon, opp_bg) tumu arama boyunca geri
yayilir (TavlaTVMotor gibi). Arama CUBELESS'tir (kup yok); cubeful icin kup agi gerekir.
"""
import os
import engine as _eng
import tavlatv_nn as _nn
import tavlatv_cube as _xc
import tavlatv_cubeful as _xcf
import tavlatv_cubeful_eval as _xce

_NET = _nn.load_net(os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                  'tavlatv_dat_decompressed.bin'), 0)
_NN = _nn.net_np(_NET)

# 21 farkli zar (agirlikli, toplam 36)
ROLLS = [(a, b, 2 if a != b else 1) for a in range(1, 7) for b in range(a, 7)]


def _opp(c):
    return 'O' if c == 'X' else 'X'


def _eng_to_own(board, on_roll):
    light_own = {25 - p: c for p, c in board.get('X', {}).items()}
    dark_own = dict(board.get('O', {}))
    if board.get('barX'):
        light_own[25] = board['barX']
    if board.get('barO'):
        dark_own[25] = board['barO']
    if on_roll == 'X':
        return light_own, dark_own
    return dark_own, light_own


# ---------------------------------------------------------------------------
# Statik degerlendirme (0-ply), memoize edilmis
# ---------------------------------------------------------------------------
def _static_full(board, on_roll, fast=False):
    # Tam dispatch (kontak/yaris/bearoff/terminal) + post_process — BIREBIR (cubeless).
    # fast=True -> numpy forward (hizli, ~1e-4 sapma).
    X, O = _eng_to_own(board, on_roll)
    r = _xcf.equity_core_boards(X, O, 0, 0, 0, fast=fast)
    win = r['win']
    gammon = r['gammon']
    bg = r['bg']
    ogammon = r['opp_gammon']
    obg = r['opp_bg']
    equity = r['equity']
    return (equity, win, gammon, bg, ogammon, obg)


def _static_full_cubeful(board, on_roll, cube_dead=False):
    # Küplü değerlendirme — 0x6fe0b4 + 0x6fd4cc + 0x6fe200 (money).
    # cube_dead=False -> canlı netler (net0/net2); True -> dead netler (0xa2ae64/0xa2aeb8).
    X, O = _eng_to_own(board, on_roll)
    probs = _xce.cubeful_probs(X, O, cube_dead=cube_dead)
    win, gammon, bg, ogammon, obg = probs
    equity = 2.0 * win - 1.0 + gammon - ogammon + bg - obg
    return (equity, win, gammon, bg, ogammon, obg)


def _bkey(board):
    return (tuple(sorted(board['X'].items())), tuple(sorted(board['O'].items())),
            board['barX'], board['barO'], board['offX'], board['offO'])


# lru_cache board dict icin calismaz; kendi dict cache'imizi kuralim
_CACHE = {}
_CACHE_CUBEFUL = {}


def static_full(board, on_roll, cubeful=False, cube_dead=False, fast=False):
    cache = _CACHE_CUBEFUL if cubeful else _CACHE
    key = (_bkey(board), on_roll, cube_dead if cubeful else (1 if fast else 0))
    v = cache.get(key)
    if v is None:
        v = (_static_full_cubeful(board, on_roll, cube_dead) if cubeful
             else _static_full(board, on_roll, fast))
        cache[key] = v
    return v


def static_equity(board, on_roll, cubeful=False, cube_dead=False, fast=False):
    return static_full(board, on_roll, cubeful, cube_dead, fast)[0]


# ---------------------------------------------------------------------------
# Arama (expectimax) — tum vektor geri yayilir
# ---------------------------------------------------------------------------
def _eval_move(board, on_roll, dice, ply, cubeful, cube_dead, fast, top_k=None,
               pre_score=None):
    """on_roll zar atmis. En iyi hamlenin vektoru (ply pli, ply>=1).

    top_k: derin ply'de top-N hamle filtrelemesi (TavlaTVMotor "truncated" aramasinin karsiligi).
      - pre_score verilirse (ucuz sezgisel, rollout icin): ply>=1'de top-N'yi sezgiselle
        siralar, yalniz top-N derinlesir.
      - pre_score yoksa (arama icin): ply>=2'de top-N'yi 0-ply NN ile siralar.
    None -> tam expectimax (filtre yok).
    """
    moves = _eng.legal_moves(board, on_roll, dice)
    if top_k is not None and len(moves) > top_k:
        if pre_score is not None and ply >= 1:
            # ucuz sezgisel sirala (en iyi = en yuksek skor)
            moves = sorted(moves, key=lambda m: -pre_score(board, m[0], on_roll))[:top_k]
        elif ply >= 2:
            # 0-ply skorla sirala (opp perspektifinden; en dusuk = cur icin en iyi)
            moves = sorted(moves, key=lambda m: static_equity(
                m[0], _opp(on_roll), cubeful, cube_dead, fast))[:top_k]
    best_v = None
    best_e = None
    for nb, subs in moves:
        v = _eval_pos(nb, _opp(on_roll), ply - 1, cubeful, cube_dead, fast, top_k, pre_score)
        e = -v[0]
        if best_e is None or e > best_e:
            best_e = e
            best_v = v
    if best_v is None:
        best_v = _eval_pos(board, _opp(on_roll), ply - 1, cubeful, cube_dead, fast,
                           top_k, pre_score)  # pas
    return _flip(best_v)


def _flip(v):
    """Rakip perspektifinden on_roll perspektifine cevir."""
    eq, win, gammon, bg, ogammon, obg = v
    return (-eq, 1.0 - win, ogammon, obg, gammon, bg)


def _eval_pos(board, on_roll, ply, cubeful, cube_dead, fast, top_k=None, pre_score=None):
    """on_roll zar atacak. ply pli ileri bakis. (equity, win, gammon, bg, og, obg)."""
    if ply <= 0:
        return static_full(board, on_roll, cubeful, cube_dead, fast)
    eq = win = gammon = bg = ogammon = obg = 0.0
    for a, b, w in ROLLS:
        e, wi, ga, ba, og, ob = _eval_move(board, on_roll, [a, b], ply, cubeful, cube_dead,
                                           fast, top_k, pre_score)
        eq += w * e
        win += w * wi
        gammon += w * ga
        bg += w * ba
        ogammon += w * og
        obg += w * ob
    s = 1.0 / 36.0
    return (eq * s, win * s, gammon * s, bg * s, ogammon * s, obg * s)


def analyze(board, on_roll, dice, ply=2, cubeful=False, cube_dead=False, fast=False,
            top_k=None):
    """Zar atilmis pozisyonda tum yasal hamleleri degerlendir (en iyiden kotiye).

    Her kayit: (equity, win, gammon, bg, opp_gammon, opp_bg, yeni_board, [subs])
    Tum degerler on_roll perspektifinden, 'ply' pli ileri bakisla.
    cubeful=True -> küplü değerlendirme; cube_dead=True -> dead (sahipli-küp) netleri;
    fast=True -> numpy forward (hizli, ~1e-4 sapma); top_k -> kok+derin ply'de top-N
    filtreleme (TavlaTVMotor truncated; None=tam).

    Kok filtresi (top_k is not None AND len(legal) > top_k):
      - Tum legal hamleler ucuz 0-ply static_equity ile sirala (opp perspektifi, dusuk=iyi).
      - Yalniz top-K'yi tam _eval_pos(ply-1) ile degerlendir.
      - Kalan hamleler sonuc listesinde 0-ply equity (static_full flip) ile kalir (tam liste).
      - Karısık derinlik — gnubg'nin root-filter yaklasimi ile birebir.
    top_k=None VEYA len(legal)<=top_k: davranis DEGISMEZ (tam expectimax).
    """
    legal = _eng.legal_moves(board, on_roll, dice)
    results = []
    opp = _opp(on_roll)

    if top_k is not None and len(legal) > top_k:
        # 0-ply pre-rank: dusuk opp equity = on_roll icin daha iyi
        ranked = sorted(legal, key=lambda m: static_equity(m[0], opp, cubeful, cube_dead, fast))
        full_set = ranked[:top_k]
        pruned_set = ranked[top_k:]

        for nb, subs in full_set:
            v = _eval_pos(nb, opp, ply - 1, cubeful, cube_dead, fast, top_k)
            flipped = _flip(v)
            results.append((flipped[0], flipped[1], flipped[2], flipped[3],
                            flipped[4], flipped[5], nb, subs))

        for nb, subs in pruned_set:
            # 0-ply static (opp perspektifi) → flip → on_roll perspektifi
            flipped = _flip(static_full(nb, opp, cubeful, cube_dead, fast))
            results.append((flipped[0], flipped[1], flipped[2], flipped[3],
                            flipped[4], flipped[5], nb, subs))
    else:
        for nb, subs in legal:
            v = _eval_pos(nb, opp, ply - 1, cubeful, cube_dead, fast, top_k)
            flipped = _flip(v)
            results.append((flipped[0], flipped[1], flipped[2], flipped[3],
                            flipped[4], flipped[5], nb, subs))

    if not results:
        v = _eval_pos(board, opp, ply - 1, cubeful, cube_dead, fast, top_k)
        flipped = _flip(v)
        results.append((flipped[0], flipped[1], flipped[2], flipped[3],
                        flipped[4], flipped[5], board, []))
    results.sort(key=lambda x: -x[0])
    return results


def best_move(board, on_roll, dice, ply=2, cubeful=False, cube_dead=False, fast=False,
              top_k=None):
    r = analyze(board, on_roll, dice, ply, cubeful, cube_dead, fast, top_k)
    return r[0] if r else None


if __name__ == '__main__':
    b = _eng.opening()
    print("Acilis, X 6-5, 2-ply analiz (cubeless):")
    for eq, win, ga, ba, og, ob, nb, subs in analyze(b, 'X', [6, 5], ply=2):
        print("  %-14s eq=%+.5f  win=%.4f  gammon=%.4f  bg=%.4f" % (
            _eng.fmt_move(subs), eq, win, ga, ba))
    eq, win, ga, ba, og, ob, nb, subs = best_move(b, 'X', [6, 5], ply=2)
    print("\nEn iyi hamle: %s  (equity=%+.5f, win=%.4f)" % (_eng.fmt_move(subs), eq, win))
