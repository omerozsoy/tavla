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


# ---------------------------------------------------------------------------
# Task 3: move notation → steps + board signature
# ---------------------------------------------------------------------------

def move_to_steps(notation: str) -> list[dict]:
    """Parse engine move notation into [{from, to}, ...].

    Engine fmt_move format (observed):
      '24/18 18/13'   — space-separated sub-moves
      'bar/22 13/11'  — bar entry
      '6/off 4/off'   — bear-off
      '24/18* 18/13'  — hit: asterisk appended to target, stripped here

    bar/off remain as strings; numeric points become ints.
    """
    steps = []
    for token in notation.split():
        token = token.rstrip("*")
        frm_s, to_s = token.split("/")
        frm = frm_s if frm_s == "bar" else int(frm_s)
        to = to_s if to_s == "off" else int(to_s)
        steps.append({"from": frm, "to": to})
    return steps


def board_signature(pos_own_X: dict, pos_own_O: dict, steps: list[dict]) -> str:
    """Apply steps to (X, O) own-numbering boards and return a canonical string.

    Points 1-24 are integer keys; bar = key 25.
    A hit: when a step lands on a point occupied by exactly one O piece, that
    piece is removed from O and O[25] (bar) is incremented.
    Steps to 'off' simply remove from X (bear-off, no O interaction).
    Steps from 'bar' decrement X[25].

    The resulting signature is deterministic and collision-free for distinct boards.
    """
    X = dict(pos_own_X)
    O = dict(pos_own_O)

    for step in steps:
        frm, to = step["from"], step["to"]

        # Remove from source
        if frm == "bar":
            X[25] = X.get(25, 0) - 1
            if X[25] == 0:
                del X[25]
        else:
            X[frm] = X.get(frm, 0) - 1
            if X[frm] == 0:
                del X[frm]

        if to == "off":
            continue  # piece leaves the board

        # Hit detection: O has exactly 1 piece on target point
        if O.get(to, 0) == 1:
            del O[to]
            O[25] = O.get(25, 0) + 1

        X[to] = X.get(to, 0) + 1

    # Canonical signature: sorted items for both sides
    x_part = ",".join(f"{k}:{v}" for k, v in sorted(X.items()))
    o_part = ",".join(f"{k}:{v}" for k, v in sorted(O.items()))
    return f"X[{x_part}]O[{o_part}]"
