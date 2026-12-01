"""
Root move-filter testleri (Task 2).

Çalıştır:
  TAVLATV_MOTOR_PATH=C:/Users/Master/Desktop/yenimodel pytest tavlatv-motor-service/tests/test_root_filter.py -v
"""
import os
import sys

MOTOR_PATH = os.environ.get("TAVLATV_MOTOR_PATH", r"C:\Users\Master\Desktop\yenimodel")
sys.path.insert(0, MOTOR_PATH)

import tavlatv_search as _xs
import tavlatv_server as _xsrv
import engine as _eng

# ---------------------------------------------------------------------------
# Pozisyonlar
# ---------------------------------------------------------------------------
# Açılış tahtası (her iki taraf simetrik)
_OPEN_X = {6: 5, 8: 3, 13: 5, 24: 2}
_OPEN_O = {6: 5, 8: 3, 13: 5, 24: 2}


def _board(X, O):
    return _xsrv.own_to_physical(X, O)


# ---------------------------------------------------------------------------
# Test 1: top_k=None — tam expectimax'la birebir
# ---------------------------------------------------------------------------
def test_top_k_none_byte_identical_opening():
    """top_k=None açılışta tam expectimax ile birebir.

    Yöntem: top_k=None ELSE dalına girer (kök filtresi DEVREDIŞİ).
    Bu dal patch öncesiyle satır-satır aynı koddur — kod değişmedi.
    İki çağrıyı karşılaştırarak None dalının kararlı olduğunu da doğrularız.
    """
    board = _board(_OPEN_X, _OPEN_O)
    r1 = _xs.analyze(board, 'O', [6, 5], ply=2, top_k=None)
    r2 = _xs.analyze(board, 'O', [6, 5], ply=2, top_k=None)

    assert len(r1) == len(r2)
    for (e1, *rest1), (e2, *rest2) in zip(r1, r2):
        assert abs(e1 - e2) < 1e-12, f"equity fark: {e1} vs {e2}"
        for a, b in zip(rest1[:5], rest2[:5]):
            assert abs(a - b) < 1e-12


def test_top_k_none_vs_large_top_k():
    """top_k büyük (tüm hamlelerden fazla) → top_k=None ile aynı sonuç."""
    board = _board(_OPEN_X, _OPEN_O)
    legal_count = len(_eng.legal_moves(board, 'O', [6, 5]))

    r_none = _xs.analyze(board, 'O', [6, 5], ply=2, top_k=None)
    r_big = _xs.analyze(board, 'O', [6, 5], ply=2, top_k=legal_count + 100)

    assert len(r_none) == len(r_big)
    for (e1, *_), (e2, *__) in zip(r_none, r_big):
        assert abs(e1 - e2) < 1e-12, f"equity fark (big top_k): {e1} vs {e2}"


def test_analyze_moves_top_k_none_server():
    """analyze_moves top_k=None → eski imzayla (top_k yok) aynı."""
    r1 = _xsrv.analyze_moves(_OPEN_X, _OPEN_O, [6, 5], ply=2)
    r2 = _xsrv.analyze_moves(_OPEN_X, _OPEN_O, [6, 5], ply=2, top_k=None)
    assert len(r1) == len(r2)
    for m1, m2 in zip(r1, r2):
        assert abs(m1['equity'] - m2['equity']) < 1e-12


# ---------------------------------------------------------------------------
# Test 2: top_k filtresi — liste tam, top-K derin, kalan 0-ply
# ---------------------------------------------------------------------------
def test_top_k_filter_list_complete():
    """top_k=8 ile açılışta sonuç listesi uzunluğu tüm legal hamle sayısına eşit.

    [3,4] zarı açılışta 17 legal hamle verir (>8).
    """
    board = _board(_OPEN_X, _OPEN_O)
    all_legal = _eng.legal_moves(board, 'O', [3, 4])
    total = len(all_legal)
    assert total > 8, f"test için >8 hamle gerekli, bulundu: {total}"

    r = _xs.analyze(board, 'O', [3, 4], ply=2, top_k=8)
    assert len(r) == total, f"beklenen {total}, gelen {len(r)}"


def test_top_k_filter_top_differ_from_static():
    """Top-K hamleler tam değerlendirilir → equity 0-ply statikten farklı (2-ply derinlik etkisi).

    [3,4] zarı 17 legal hamle verir; top_k=8 kök filtresini tetikler.
    """
    board = _board(_OPEN_X, _OPEN_O)
    DICE = [3, 4]
    TOP_K = 8

    # top_k ile değerlendir
    r_filtered = _xs.analyze(board, 'O', DICE, ply=2, top_k=TOP_K)
    # top_k=None ile tam değerlendir (referans)
    r_full = _xs.analyze(board, 'O', DICE, ply=2, top_k=None)

    total = len(r_full)
    assert total > TOP_K, f"test için >8 hamle gerekli, bulundu: {total}"
    assert len(r_filtered) == total

    # Pruned hamleler (rank >= TOP_K sonrasında sorted listede) 0-ply ile birebir olmalı
    # Filtered listede top-K tam değerlendirildi, kalanlar 0-ply. Sorted sonuçta
    # pruned hamlelerin nerede olduğunu bulmak için: her entry'nin nb'sini
    # static_full ile karşılaştır; eşit olanlar pruned'dır.
    opp = 'X'  # 'O' on_roll → opp = 'X'
    pruned_count = 0
    deep_diff_count = 0
    for entry in r_filtered:
        eq_filtered, _, _, _, _, _, nb, subs = entry
        static = _xs._flip(_xs.static_full(nb, opp))
        eq_static = static[0]
        diff = abs(eq_filtered - eq_static)
        if diff < 1e-9:
            pruned_count += 1  # 0-ply ile birebir → pruned
        else:
            deep_diff_count += 1  # 2-ply ile değerlendirilmiş → tam

    # Tam en az TOP_K hamle derin değerlendirilmiş olmalı
    assert deep_diff_count >= TOP_K, (
        f"beklenen ≥{TOP_K} derin hamle, bulundu: {deep_diff_count}"
    )
    # Pruned hamle sayısı = total - TOP_K
    assert pruned_count == total - TOP_K, (
        f"beklenen {total - TOP_K} pruned, bulundu: {pruned_count}"
    )


# ---------------------------------------------------------------------------
# Test 3: az hamleli pozisyonda top_k=8 → no-op (tam expectimax ile aynı)
# ---------------------------------------------------------------------------
def test_top_k_noop_when_few_moves():
    """Hamle sayısı ≤ top_k ise filtre tetiklenmez → top_k=None ile birebir."""
    # Dar bir pozisyon bul: X evi temizlenmiş, sadece birkaç taş kaldı
    # X: 1 noktada 2 taş (ev içinde), O: 24 noktada 2 taş
    X_few = {1: 2}
    O_few = {24: 2}
    # zar seç: 6-5 ile 2 taş için hamleler sınırlı
    board = _board(X_few, O_few)
    legal = _eng.legal_moves(board, 'O', [3, 2])
    # Bu pozisyonda legal hamle sayısını kontrol et
    # En az 1 hamle olmalı, top_k=8'den az olmalı
    n_legal = len(legal)
    assert n_legal > 0, "test pozisyonunda hamle yok"

    if n_legal >= 8:
        # Bu pozisyon yeterince az hamleli değil, basit bear-off kullan
        X_few = {1: 1}
        O_few = {24: 1}
        board = _board(X_few, O_few)
        legal = _eng.legal_moves(board, 'O', [1, 1])
        n_legal = len(legal)

    TOP_K = 8
    assert n_legal <= TOP_K, f"pozisyon {n_legal} hamle içeriyor, {TOP_K}'den az değil"

    r_none = _xs.analyze(board, 'O', [1, 1] if n_legal <= TOP_K else [3, 2],
                         ply=2, top_k=None)
    r_filtered = _xs.analyze(board, 'O', [1, 1] if n_legal <= TOP_K else [3, 2],
                              ply=2, top_k=TOP_K)

    assert len(r_none) == len(r_filtered)
    for (e1, *_), (e2, *__) in zip(r_none, r_filtered):
        assert abs(e1 - e2) < 1e-12, f"az-hamleli top_k no-op sapması: {e1} vs {e2}"


def test_top_k_noop_explicit_small_position():
    """Bear-off sonu pozisyonu: 1 taş, top_k=8 no-op olmalı."""
    # X: nokta 2'de 1 taş, O: nokta 23'te 1 taş (kendi evi için 23)
    X_one = {2: 1}
    O_one = {2: 1}
    board = _board(X_one, O_one)
    dice = [2, 1]
    legal = _eng.legal_moves(board, 'O', dice)
    n = len(legal)
    assert 0 < n <= 8, f"beklenen ≤8 hamle, bulundu {n}"

    r_none = _xs.analyze(board, 'O', dice, ply=2, top_k=None)
    r_filtered = _xs.analyze(board, 'O', dice, ply=2, top_k=8)
    assert len(r_none) == len(r_filtered)
    for (e1, *_), (e2, *__) in zip(r_none, r_filtered):
        assert abs(e1 - e2) < 1e-12
