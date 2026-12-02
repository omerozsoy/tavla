"""
TavlaTVMotor birebir analiz motoru — tek giris noktasi.

Sunucuda kullanmak icin:
  import tavlatv_server as xs

  # 1) Statik analiz (TVID veya own-numbering dict)
  r = xs.analyze_tvid("TVID=-b----E-C---eE---c-e----B-:0:0:1:65:0:0:3:0:10")
  r = xs.analyze({'X': {6:5,8:3,13:5,24:2}, 'O': {6:5,8:3,13:5,24:2}})

  # 2) En iyi hamle (zar verilmis)
  m = xs.best_move({'X': {...}, 'O': {...}}, dice=[6,5], ply=2)

Birebir (EXACT) parcalar:
  - win/gammon/bg (net0 250->256->5 + net2/net3/net200 dispatch) — dump + Frida dogrulandi.
  - cubeless equity (para oyunu, gammon/bg fiyati 1.0).
  - cubeful equity (0x6fffec) — fiyatlar `prices_exact` (tablo 0xa8205c) ile dinamik.
  - mac-equity (MWC) — 0x6ffd90 + TavlaTVMotor.met (x_mwc).
  - mac gammon/bg fiyati — prices_exact (tablo, birebir).
  - kup karari (mac/para/yaris) + cubeful MWC.
  - cubeful probs (canli + dead kup netleri: net0/net2 ve 0xa2ae64/0xa2aeb8).
  - hamle secimi (expectimax, 0/1/2-ply; cubeful + cube_dead secenegi).

Yaklasik parcalar (birebir degil, islevsel):
  - arama = tam expectimax (TavlaTVMotor'un "Hint"i da tam expectimax — Frida trace ile dogrulandi,
    budama yok; bizimki islevsel esdeger).
  - rollout hamle politikasi = 0-ply net (TavlaTVMotor net+derinlik karisimi kullanir).
"""
import os
import tavlatv_engine as _xe
import tavlatv_analyze as _xa
import tavlatv_search as _xs
import tavlatv_rollout as _xr
import engine as _eng


# ---------------------------------------------------------------------------
# Girdi donusumleri
# ---------------------------------------------------------------------------
def own_to_physical(own_X, own_O):
    """own-numbering dict (X=sirada, ev 1-6) -> engine.py fiziksel tahta."""
    return {
        'X': {25 - p: c for p, c in own_O.items() if 1 <= p <= 24},
        'O': {p: c for p, c in own_X.items() if 1 <= p <= 24},
        'barX': own_O.get(25, 0),
        'barO': own_X.get(25, 0),
        'offX': 0, 'offO': 0,
    }


def tvid_to_own(tvid):
    return _xe.tvid_to_own(tvid)


def own_to_tvid(X, O, dice=None, turn=1, cube_value=1, match_len=0,
                score_a=0, score_b=0):
    """(X, O) own dict -> TVID stringi. X = sıradaki oyuncu (turn=1).

    Board (26 char) + turn, `tvid_to_own` ile birebir round-trip eder.
    dice/cube/match alanları bilgilendirme amaçlıdır (parsar tarafından okunmaz).

    Notasyon: X büyük harf (own nokta p = fiziksel nokta p), O küçük harf
    (own nokta p = fiziksel nokta 25-p); index 0 = O bar, index 25 = X bar.
    """
    import math
    board = ['-'] * 26
    for p, c in X.items():
        if 1 <= p <= 24:
            board[p] = chr(ord('A') + c - 1)
    if X.get(25):
        board[25] = chr(ord('A') + X[25] - 1)
    for p, c in O.items():
        if 1 <= p <= 24:
            board[25 - p] = chr(ord('a') + c - 1)
    if O.get(25):
        board[0] = chr(ord('a') + O[25] - 1)
    b = ''.join(board)
    d = '%d%d' % (dice[0], dice[1]) if dice else '00'
    cube = 0 if cube_value <= 1 else int(2 * math.log2(cube_value))
    match = match_len if match_len > 0 else 0
    return 'TVID=%s:0:0:%d:%s:0:0:%d:0:%d' % (b, turn, d, cube, match)


def _tvid_dice(tvid):
    """TVID'in zar alanını (field 4) [a,b] olarak döndürür; yoksa None."""
    s = tvid.strip()
    if s.startswith('TVID='):
        s = s[5:]
    parts = s.split(':')
    if len(parts) > 4:
        d = parts[4]
        if len(d) == 2 and d.isdigit() and d != '00':
            a, b = int(d[0]), int(d[1])
            if 1 <= a <= 6 and 1 <= b <= 6:
                return [a, b]
    return None


def parse_tvid_lines(text):
    """Çok satırlı TVID metnini -> [(X, O, dice), ...] dönüştürür.

    Her satır: '<TVID>' veya '<TVID> <zar>' (örn '... 65').
    Zar TVID içinde de olabilir (field 4). '#' ile başlayan satırlar atlanır.
    """
    out = []
    for line in text.splitlines():
        line = line.strip()
        if not line or line.startswith('#'):
            continue
        parts = line.split()
        tvid = parts[0]
        dice = _tvid_dice(tvid)
        if dice is None and len(parts) > 1:
            d = parts[1]
            if len(d) == 2 and d.isdigit():
                a, b = int(d[0]), int(d[1])
                if 1 <= a <= 6 and 1 <= b <= 6:
                    dice = [a, b]
        X, O = tvid_to_own(tvid)
        out.append((X, O, dice))
    return out


def load_match_file(path):
    """Uzantıya göre maç dosyasını okur.

    .mat/.sgf -> tavlatv_match (yapılandırılmış maç + replay); diğerleri -> TVID listesi.
    .mat/.sgf için dönen yapı: {'match_len','players','games'/'moves'};
    TVID listesi için: [(X, O, dice), ...].
    """
    low = path.lower()
    if low.endswith(('.mat', '.sgf')):
        import tavlatv_match
        return tavlatv_match.load_match_file(path)
    with open(path, encoding='utf-8') as f:
        return parse_tvid_lines(f.read())


# ---------------------------------------------------------------------------
# Statik analiz
# ---------------------------------------------------------------------------
def analyze(X, O, cube_value=1, cube_owner=0, match_len=0,
            score_a=0, score_b=0, crawford=False):
    """Statik analiz. X = siradaki oyuncu (own dict).

    Dondurur: win/gammon/bg/opp_* + cubeless + cubeful + MWC.
    cube_value: kup degeri (1,2,4,...). cube_owner: 0=merkez, 1=X, -1=O.
    match_len: 0 = para oyunu; >0 = N puanlik mac.
    """
    if O is None:
        X, O = X['X'], X['O']
    r = _xe.evaluate(X, O)
    win, gammon, bg = r['win'], r['gammon'], r['bg']
    ogammon, obg = r['opp_gammon'], r['opp_bg']
    if match_len > 0:
        cubeless = _xa.match_equity(win, gammon, bg, ogammon, obg,
                                    score_a, score_b, match_len)
    else:
        cubeless = _xa.cubeless_equity(win, gammon, bg, ogammon, obg)
    cubeful = _xa.cubeful_equity_exact(win, gammon, bg, ogammon, obg,
                                       match_len - score_a if match_len > 0 else -1,
                                       match_len - score_b if match_len > 0 else -1,
                                       cube_value)
    mwc = (_xa.x_mwc(win, gammon, bg, ogammon, obg,
                     match_len - score_a, match_len - score_b, cube_value)
           if match_len > 0 else None)
    # küp kararı — crawford oyununda her zaman 'no-double' (küp kullanılamaz).
    cube_d = _xa.cube_decision(win, gammon, bg, ogammon, obg, match_len,
                               score_a, score_b, cube_value, crawford)
    return {
        'win': win, 'gammon': gammon, 'bg': bg,
        'opp_win': 1 - win, 'opp_gammon': ogammon, 'opp_bg': obg,
        'cubeless': cubeless, 'cubeful': cubeful, 'mwc': mwc,
        'cube_decision': cube_d,
    }


def analyze_tvid(tvid, cube_value=1, cube_owner=0, match_len=0,
                 score_a=0, score_b=0):
    X, O = tvid_to_own(tvid)
    return analyze(X, O, cube_value, cube_owner, match_len, score_a, score_b)


# ---------------------------------------------------------------------------
# Hamle secimi (arama)
# ---------------------------------------------------------------------------
def best_move(X, O, dice, ply=2):
    """En iyi hamle. X = siradaki oyuncu (own dict), dice=[a,b]."""
    board = own_to_physical(X, O)
    r = _xs.best_move(board, 'O', dice, ply)  # engine.py'de siradaki = O (dark)
    if not r:
        return None
    eq, win, ga, ba, og, ob, nb, subs = r
    return {
        'move': _eng.fmt_move(subs, board, 'O'),
        'equity': eq, 'win': win, 'gammon': ga, 'bg': ba,
        'board': nb,
    }


def analyze_moves(X, O, dice, ply=2, top_k=None, fast=False):
    """Tum yasal hamleleri degerlendir (en iyiden kotiye).

    top_k: kok move-filter — None=tam expectimax, int=ucuz 0-ply pre-rank sonrasi
    yalniz top-K hamle tam degerlendirilir, kalan hamleler listede 0-ply equity ile kalir.
    fast=True: numpy forward (~3.5x hiz, ~1e-4 sapma) — kalite-notr hizlandirma
    (70-poz benchmark: best-move uyumu %100, loss delta 0.0001).
    """
    board = own_to_physical(X, O)
    out = []
    for eq, win, ga, ba, og, ob, nb, subs in _xs.analyze(board, 'O', dice, ply, fast=fast, top_k=top_k):
        out.append({'move': _eng.fmt_move(subs, board, 'O'), 'equity': eq, 'win': win,
                    'gammon': ga, 'bg': ba, 'opp_gammon': og, 'opp_bg': ob})
    return out


def luck(X, O, dice, match_len=0, score_a=0, score_b=0, cube_value=1):
    """Bir zarın şansı (luck) — TavlaTVMotor/XG "luck analizi" karşılığı.

    X = zar atmak üzere olan oyuncu (own dict), O = rakip, dice = [a, b].

    luck = (gerçek zarla en iyi hamle sonrası değer) - (36 zarın ortalaması).
    Pozitif = şanslı (ortalamadan iyi zar), negatif = şanssız.

    Para oyununda equity (puan) biriminde; mac oyununda (match_len>0) ayrıca MWC
    biriminde de döndürür. Hamle yoksa (pas) şans 0.0.

    Döndürür: {'equity_luck','roll_equity','avg_equity','mwc_luck'?,'roll_mwc'?,'avg_mwc'?}.
    """
    board = own_to_physical(X, O)
    # önce: 1-ply = 36 zarın (21 farklı zarın ağırlıklı) ortalaması
    eq_avg, win_avg, g_avg, bg_avg, og_avg, obg_avg = _xs._eval_pos(
        board, 'O', 1, False, False, True, None, None)
    # sonra: gerçek zar + en iyi hamle (0-ply)
    moves = analyze_moves(X, O, dice, ply=0)
    if not moves:
        return {'equity_luck': 0.0, 'roll_equity': eq_avg, 'avg_equity': eq_avg,
                'mwc_luck': None, 'rating': 'neutral'}
    best = moves[0]
    eq_act = best['equity']
    win_act, g_act, bg_act = best['win'], best['gammon'], best['bg']
    og_act, obg_act = best['opp_gammon'], best['opp_bg']
    result = {'equity_luck': eq_act - eq_avg, 'roll_equity': eq_act,
              'avg_equity': eq_avg, 'mwc_luck': None}
    if match_len > 0:
        need_a = match_len - score_a
        need_b = match_len - score_b
        mwc_avg = _xa.x_mwc(win_avg, g_avg, bg_avg, og_avg, obg_avg,
                            need_a, need_b, cube_value)
        mwc_act = _xa.x_mwc(win_act, g_act, bg_act, og_act, obg_act,
                            need_a, need_b, cube_value)
        result['mwc_luck'] = mwc_act - mwc_avg
        result['roll_mwc'] = mwc_act
        result['avg_mwc'] = mwc_avg
        result['rating'] = classify_luck(mwc_act - mwc_avg, joker=0.020, lucky=0.007)
    else:
        result['rating'] = classify_luck(eq_act - eq_avg)
    return result


def match_luck(plies, match_len=0, score_a=0, score_b=0, cube_value=1):
    """Bir maçın toplam şansı (luck) + Şans/Joker özeti — her turun luck'ını toplar.

    plies: [(X, O, dice), ...] — her tur (X = zar atmak üzere olan oyuncu).
    Döndürür: {'total_equity_luck', 'total_mwc_luck'?, 'rolls',
               'jokers', 'anti_jokers', 'lucky', 'unlucky', 'neutral'} (sayılar).
    """
    total_eq = 0.0
    total_mwc = 0.0
    n = 0
    counts = {'joker': 0, 'anti-joker': 0, 'lucky': 0, 'unlucky': 0, 'neutral': 0}
    for X, O, dice in plies:
        if dice is None:
            continue
        r = luck(X, O, dice, match_len, score_a, score_b, cube_value)
        total_eq += r['equity_luck']
        if r['mwc_luck'] is not None:
            total_mwc += r['mwc_luck']
        if r['rating'] in counts:
            counts[r['rating']] += 1
        n += 1
    out = {'total_equity_luck': total_eq, 'rolls': n, 'jokers': counts['joker'],
           'anti_jokers': counts['anti-joker'], 'lucky': counts['lucky'],
           'unlucky': counts['unlucky'], 'neutral': counts['neutral']}
    if match_len > 0:
        out['total_mwc_luck'] = total_mwc
    return out


def rollout(X, O, games=1000, policy='net', seed=None, variance_reduction=False,
            ply=0, move_filter=None, top_k=5):
    """Pozisyonu `games` kez sona kadar oynat (rollout / simülasyon).

    X = siradaki oyuncu (own dict), O = rakip.
    policy: 'net' (NN ile en iyi hamle), 'fast' (sezgisel, hizli), 'random' (rastgele).
    ply: hamle seçim derinliği (0 = statik NN; >=1 = expectimax, yavaş).
      TavlaTVMotor'un "derinlik karışımı" top_k ile sağlanır: top_k aday hamle ply derinlikte
      değerlendirilir, kalanlar sezgiselle elenir (move_filter -> derin ply'de budama).
    variance_reduction=True -> çift oyunlarda zar aynalama (antithetic).
    Dondurur: win/gammon/bg/opp_gammon/opp_bg + cubeless equity + sure.
    """
    board = own_to_physical(X, O)
    return _xr.rollout(board, 'O', games, policy, ply=ply, seed=seed,
                       move_filter=move_filter, top_k=top_k,
                       variance_reduction=variance_reduction)


def rollout_moves(X, O, dice, games=100, policy='net', ply=0, seed=None,
                  move_filter=None, variance_reduction=False):
    """Her yasal hamleyi rollout edip simülasyonla karşılaştır (TavlaTVMotor 'Rollout' özelliği).

    X = sıradaki oyuncu (own dict), O = rakip, dice = [a, b].
    Her hamlenin SONUCUNDAKI pozisyonu `games` kez oynatır; hamleleri equity'ye göre
    en iyiden kötüye sıralar. Döndürür liste: {'move','win','gammon','bg','equity',...}
    (hepsi X perspektifi).
    variance_reduction=True -> çift oyunlarda zar aynalama (antithetic).

    NOT: seed aynı olduğunda hamleler aynı zar dizisiyle oynanır (adil karşılaştırma).
    """
    board = own_to_physical(X, O)
    results = []
    for nb, subs in _eng.legal_moves(board, 'O', dice):
        # hamle sonrası tahta nb; rakip ('X' = O) sırada. rollout 'X' perspektifinden.
        r = _xr.rollout(nb, 'X', games, policy, ply=ply, seed=seed,
                        move_filter=move_filter,
                        variance_reduction=variance_reduction)
        results.append({
            'move': _eng.fmt_move(subs, board, 'O'),
            'subs': subs,
            'win': r['opp_win'], 'gammon': r['opp_gammon'], 'bg': r['opp_bg'],
            'opp_win': r['win'], 'opp_gammon': r['gammon'], 'opp_bg': r['bg'],
            'equity': -r['equity'],
        })
    results.sort(key=lambda x: -x['equity'])
    return results


def classify_error(loss):
    """Equity kaybını TavlaTVMotor benzeri sınıflandır (para oyunu, cubeless puan eşiği).

    Eşikler: >=0.080 blunder, >=0.040 error, >=0.020 dubious, altı 'ok'.
    (TavlaTVMotor mac oyununda MWC-bazlı eşik kullanır; burada puan-bazlı yaklaşık.)
    """
    if loss >= 0.080:
        return 'blunder'
    if loss >= 0.040:
        return 'error'
    if loss >= 0.020:
        return 'dubious'
    return 'ok'


def classify_luck(luck, joker=0.30, lucky=0.10):
    """Şans (luck) değerini sınıflandırır — XG/GNU "Şans/Joker" karşılığı.

    Eşikler (equity puan; MWC için de aynı sınıflandırma kullanılabilir):
      > +joker   -> 'joker'      (aşırı şanslı)
      > +lucky   -> 'lucky'      (şanslı)
      ~ 0        -> 'neutral'
      < -lucky   -> 'unlucky'    (şanssız)
      < -joker   -> 'anti-joker' (aşırı şanssız)
    """
    if luck > joker:
        return 'joker'
    if luck > lucky:
        return 'lucky'
    if luck < -joker:
        return 'anti-joker'
    if luck < -lucky:
        return 'unlucky'
    return 'neutral'


def _move_mwc(mv, need_a, need_b, cube_value):
    """Bir hamlenin MWC'si (mac oyunu) — x_mwc (0x6ffd90) ile."""
    return _xa.x_mwc(mv['win'], mv['gammon'], mv['bg'],
                     mv.get('opp_gammon', 0.0), mv.get('opp_bg', 0.0),
                     need_a, need_b, cube_value)


def analyze_match(plies, ply=2, match_len=0, score_a=0, score_b=0, cube_value=1):
    """Tam maç analizi — her turda en iyi hamle + oynanan hamlenin hatası (TavlaTVMotor 'Analyze').

    plies: [(X, O, dice), ...] veya [(X, O, dice, played_move), ...] — her tur.
      X/O = own dict; dice = [a,b] veya None (zar yok).
      played_move = oynanan hamle notasyonu (örn '24/18 18/13'); verilirse
      equity kaybı (best - played) + sınıf (blunder/error/dubious/ok) hesaplanır.

    Para oyununda (match_len=0) hata = cubeless equity kaybı (puan).
    Mac oyununda (match_len>0) hata = MWC kaybı; 'tek puan değeri' ile normalize
    edilip (EMG) para oyunu eşikleriyle sınıflandırılır (TavlaTVMotor benzeri).
    Döndürür: her tur için {'index','best_move','best_equity','played_move',
    'played_equity','equity_loss','mwc_loss','rating','win','gammon','bg','equity'}.
    """
    out = []
    for i, item in enumerate(plies):
        X, O, dice = item[0], item[1], item[2]
        played = item[3] if len(item) > 3 else None
        if dice is None:
            r = analyze(X, O, match_len=match_len, score_a=score_a, score_b=score_b)
            out.append({'index': i, 'best_move': None, 'best_equity': None,
                        'played_move': None, 'played_equity': None,
                        'equity_loss': None, 'mwc_loss': None, 'rating': None,
                        'win': r['win'], 'gammon': r['gammon'], 'bg': r['bg'],
                        'equity': r['cubeless']})
            continue
        moves = analyze_moves(X, O, dice, ply=ply)
        if not moves:
            out.append({'index': i, 'best_move': None, 'best_equity': None,
                        'played_move': played, 'played_equity': None,
                        'equity_loss': None, 'mwc_loss': None, 'rating': None,
                        'win': None, 'gammon': None, 'bg': None, 'equity': None})
            continue
        best = moves[0]
        played_eq = best['equity']
        played_mv = best
        if played is not None:
            for mv in moves:
                if mv['move'] == played:
                    played_eq = mv['equity']
                    played_mv = mv
                    break
        loss = best['equity'] - played_eq
        mwc_loss = None
        if match_len > 0:
            need_a = match_len - score_a
            need_b = match_len - score_b
            best_mwc = _move_mwc(best, need_a, need_b, cube_value)
            played_mwc = _move_mwc(played_mv, need_a, need_b, cube_value)
            mwc_loss = best_mwc - played_mwc
            # EMG (para oyunu eşdeğeri): MWC kaybını kazanma/kaybetme salınımına
            # böl (küp değeriyle). TavlaTVMotor/GNU standardı: 2*mwc_loss / (mwc_win - mwc_lose).
            import met
            mwc_win = met.mwc_from_score(score_a + cube_value, score_b, match_len)
            mwc_lose = met.mwc_from_score(score_a, score_b + cube_value, match_len)
            denom = mwc_win - mwc_lose
            emg = (2.0 * mwc_loss / denom) if denom > 1e-9 else loss
            rating = classify_error(emg)
        else:
            rating = classify_error(loss)
        out.append({'index': i, 'best_move': best['move'],
                    'best_equity': best['equity'],
                    'played_move': played, 'played_equity': played_eq,
                    'equity_loss': loss, 'mwc_loss': mwc_loss, 'rating': rating,
                    'win': best['win'], 'gammon': best['gammon'],
                    'bg': best['bg'], 'equity': best['equity']})
    return out


def analyze_batch(positions, cube_value=1, cube_owner=0, match_len=0,
                  score_a=0, score_b=0, crawford=False):
    """Birden cok pozisyonu analiz et (TavlaTVMotor 'Analyze Queue' karsiligi).

    positions: [(X, O), ...] listesi (own-numbering dict'ler).
    Dondurur: her pozisyon icin `analyze()` sonucu listesi (ayni sirada).
    """
    return [analyze(X, O, cube_value, cube_owner, match_len, score_a, score_b, crawford)
            for X, O in positions]


def rollout_batch(positions, games=1000, policy='net', seed=None,
                  cubeful=False, match_len=0, score_a=0, score_b=0, verbose=True):
    """Birden cok pozisyonu rollout et (TavlaTVMotor 'Rollout Queue' karsiligi).

    positions: [(X, O), ...] listesi. Dondurur: her pozisyon icin rollout sonucu.
    cubeful=True -> küp kararlı rollout (`cubeful_rollout`), False -> cubeless.
    verbose=True -> her pozisyon bitince ilerleme yazdirir.
    """
    out = []
    n = len(positions)
    for i, (X, O) in enumerate(positions):
        board = own_to_physical(X, O)
        if cubeful:
            r = _xr.cubeful_rollout(board, 'O', games, policy, seed=seed,
                                    match_len=match_len, score_a=score_a, score_b=score_b)
        else:
            r = _xr.rollout(board, 'O', games, policy, seed=seed)
        out.append(r)
        if verbose:
            print('[%d/%d] win=%.3f equity=%.4f (%ds)' % (
                i + 1, n, r['win'], r.get('equity', r.get('cubeful_equity', 0.0)),
                r.get('time_s', 0)))
    return out


if __name__ == '__main__':
    print("== Acilis (X sirada, para oyunu) ==")
    r = analyze({6: 5, 8: 3, 13: 5, 24: 2}, {6: 5, 8: 3, 13: 5, 24: 2})
    for k, v in r.items():
        print("  %-10s = %s" % (k, ('%.5f' % v) if isinstance(v, float) else v))
    print()
    print("== Acilis, X 6-5 ile en iyi hamle (2-ply) ==")
    m = best_move({6: 5, 8: 3, 13: 5, 24: 2}, {6: 5, 8: 3, 13: 5, 24: 2}, [6, 5], ply=2)
    print("  hamle=%s  equity=%+.5f  win=%.4f" % (m['move'], m['equity'], m['win']))
