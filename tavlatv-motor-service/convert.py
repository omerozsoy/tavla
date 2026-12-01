"""
Coordinate conversion: gnubg structured dict → TavlaTVMotor own-numbering.

Mapping (empirically verified against tvid_to_own oracle + opening win=0.526001):

  structured points[i] (i=0..23): positive=white, negative=black.

  White pieces always map via  own_pt = i + 1   (direct, gnubg's white perspective).
  Black pieces always map via  own_pt = 24 - i  (mirrored, gnubg's black perspective).

  turn=white → white=X (on-roll), black=O.
  turn=black → black=X (on-roll), white=O.

  bar[turn] → X[25]; bar[opp] → O[25].
"""


def structured_to_own(pos: dict) -> tuple[dict, dict]:
    """gnubg structured position → (X, O) own-numbering dicts.

    turn's player = own X (on-roll, point 1 = home/near bear-off side).
    Returns {point: count} for 1..24, plus 25=bar if non-zero.
    """
    pts = pos["points"]
    bar = pos.get("bar") or {}
    turn = pos.get("turn", "white")

    white: dict[int, int] = {}  # own_pt = i+1
    black: dict[int, int] = {}  # own_pt = 24-i
    for i, v in enumerate(pts):
        v = int(v)
        if v > 0:
            white[i + 1] = v
        elif v < 0:
            black[24 - i] = -v

    wb = int(bar.get("white", 0) or 0)
    bb = int(bar.get("black", 0) or 0)

    if turn == "white":
        X, O = white, black
        if wb:
            X[25] = wb
        if bb:
            O[25] = bb
    else:
        X, O = black, white
        if bb:
            X[25] = bb
        if wb:
            O[25] = wb

    return X, O


def own_turn_sign(pos: dict) -> int:
    """1 if white is on roll (turn='white'), -1 otherwise."""
    return 1 if pos.get("turn", "white") == "white" else -1
