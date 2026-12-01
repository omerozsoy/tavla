"""
Generate corpus.json: ≥50 diverse positions in own-numbering {X, O, dice}.
Deterministic (seed=42). Run directly to regenerate:
    TAVLATV_MOTOR_PATH=C:/Users/Master/Desktop/yenimodel python gen_corpus.py
"""
import sys
import os
import json
import random

_motor_path = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor_path and _motor_path not in sys.path:
    sys.path.insert(0, _motor_path)

import engine as _eng  # noqa: E402
import tavlatv_server as xs  # noqa: E402

_RNG = random.Random(42)


def _phys_to_own(phys_board, on_roll: str):
    """
    Convert physical board to own-numbering given who is on-roll in physical.

    own_to_physical(own_X, own_O):
        phys.O = {p:c for p,c in own_X}        (own_X → phys.O, direct)
        phys.X = {25-p:c for p,c in own_O}     (own_O → phys.X, mirrored)
        phys.barO = own_X.get(25,0)
        phys.barX = own_O.get(25,0)

    Inverse (on_roll='O' → phys.O is on-roll → own_X):
        own_X = phys.O  (direct)
        own_O = {25-p:c for p,c in phys.X}

    Inverse (on_roll='X' → phys.X is on-roll → own_X):
        own_X = {25-p:c for p,c in phys.X}   (mirror: phys.X → own_X)
        own_O = phys.O  (direct)
    """
    if on_roll == "O":
        own_X = dict(phys_board["O"])
        if phys_board["barO"]:
            own_X[25] = phys_board["barO"]
        own_O = {25 - p: c for p, c in phys_board["X"].items()}
        if phys_board["barX"]:
            own_O[25] = phys_board["barX"]
    else:  # on_roll == "X"
        own_X = {25 - p: c for p, c in phys_board["X"].items()}
        if phys_board["barX"]:
            own_X[25] = phys_board["barX"]
        own_O = dict(phys_board["O"])
        if phys_board["barO"]:
            own_O[25] = phys_board["barO"]
    return own_X, own_O


def _random_dice():
    return [_RNG.randint(1, 6), _RNG.randint(1, 6)]


def _play_random(phys_board, start_color, n_moves):
    """
    Play n_moves random half-moves. Returns (final_board, next_on_roll_color).
    """
    b = _eng._copy(phys_board)
    c = start_color
    for _ in range(n_moves):
        dice = _random_dice()
        moves = _eng.legal_moves(b, c, dice)
        if moves:
            nb, _ = _RNG.choice(moves)
            b = nb
        c = _eng._opp(c)
    return b, c  # c is next to play


def _has_pieces(phys_board):
    """Both sides still have pieces on board (game not finished)."""
    return bool(phys_board["O"]) and bool(phys_board["X"])


def _make_position(phys_board, on_roll):
    """Returns own-numbering dict {X, O, dice}."""
    own_X, own_O = _phys_to_own(phys_board, on_roll)
    return {"X": own_X, "O": own_O, "dice": _random_dice()}


def generate(n_total=70):
    """
    Generate n_total diverse positions, verifying each yields non-empty analyze_moves.
    Phases: opening (5), early contact (20), midgame (25), late/bearoff (20).
    """
    positions = []
    phys_open = _eng.opening()

    def _try_add(phys_board, on_roll, max_tries=5):
        if not _has_pieces(phys_board):
            return False
        for _ in range(max_tries):
            pos = _make_position(phys_board, on_roll)
            # ply=0 is fast; if legal moves exist at ply=0 they exist at ply=2 too
            moves = xs.analyze_moves(pos["X"], pos["O"], pos["dice"], ply=0)
            if moves:
                positions.append(pos)
                return True
            pos["dice"] = _random_dice()
            moves = xs.analyze_moves(pos["X"], pos["O"], pos["dice"], ply=0)
            if moves:
                positions.append(pos)
                return True
        return False

    # 1. Opening position with various dice (O on-roll in physical = X own)
    for d1 in range(1, 7):
        for d2 in range(d1, 7):
            if len(positions) >= 5:
                break
            pos = {"X": {6: 5, 8: 3, 13: 5, 24: 2},
                   "O": {6: 5, 8: 3, 13: 5, 24: 2},
                   "dice": [d1, d2]}
            moves = xs.analyze_moves(pos["X"], pos["O"], pos["dice"], ply=0)
            if moves:
                positions.append(pos)

    # 2. Early contact (2-6 half-moves)
    attempts = 0
    while len(positions) < 25 and attempts < 500:
        attempts += 1
        n = _RNG.randint(2, 6)
        b, next_color = _play_random(phys_open, "O", n)
        _try_add(b, next_color)

    # 3. Midgame (8-20 half-moves)
    attempts = 0
    while len(positions) < 50 and attempts < 500:
        attempts += 1
        n = _RNG.randint(8, 20)
        b, next_color = _play_random(phys_open, "O", n)
        _try_add(b, next_color)

    # 4. Late / near-bearoff (25-50 half-moves)
    attempts = 0
    while len(positions) < n_total and attempts < 1000:
        attempts += 1
        n = _RNG.randint(25, 50)
        b, next_color = _play_random(phys_open, "O", n)
        _try_add(b, next_color)

    return positions


if __name__ == "__main__":
    out = os.path.join(os.path.dirname(__file__), "corpus.json")
    print("Generating corpus…")
    corpus = generate(70)
    with open(out, "w") as f:
        json.dump(corpus, f, indent=2)
    print(f"Wrote {len(corpus)} positions to {out}")
