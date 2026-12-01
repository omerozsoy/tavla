"""Task 9: capture gnubg /analyze outputs into fixtures/analyze_corpus.json.

TWO capture modes — same output schema, consumed by tests/test_contract_fixtures.py:

  (A) HTTP mode (default; for the follow-on SHADOW phase with a server gnubg):
      python capture_fixtures.py
      env GNUBG_URL (default http://127.0.0.1:8092/analyze), GNUBG_SECRET.
      POSTs each corpus position to the real gnubg-service /analyze and records
      the response verbatim.

  (B) gnubg-cli mode (the LOCAL real-engine anchor used to seed the committed
      corpus; no HTTP service needed):
      python capture_fixtures.py --gnubg-cli [path-to-gnubg-cli.exe]
      Spawns gnubg's embedded Python (gnubg-cli.exe -t -q -p <this-generates-a-
      helper>) which reuses the PRODUCTION structured->gnubgid encoder (copied
      verbatim from gnubg-service/gnubg_service.py — see _GNUBG_HELPER) plus
      gnubg.hint()/gnubg.evaluate() to emit gnubg's real /analyze output.

Output record (per position):
  {"pos": <structured pos>, "label": str, "asymmetric": bool,
   "gnubg": {"source": "gnubg-cli"|"http",
             "evaluate": [w,wg,wbg,lg,lbg]        # diceless, 5-cumulative
             "cube": {"equities": {...}, "proper": str}   # diceless
             "hint": [{"move","equity"}...]}      # diced, best->worst
  }

The OFFLINE test diffs adapter.analyze_response(pos) against record["gnubg"].
"""
import json
import os
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURE = os.path.join(HERE, "fixtures", "analyze_corpus.json")

# --- opening board (structured: points[i], i=0..23; white +, black -) --------
OPENING = [-2, 0, 0, 0, 0, 5, 0, 3, 0, 0, 0, -5, 5, 0, 0, 0, -3, 0, -5, 0, 0, 0, 0, 2]


def _corpus():
    """Structured positions. INCLUDES asymmetric boards (mirror/direction bugs
    only surface off the symmetric opening): a race lead, a bar/hit, a bearoff,
    plus black-turn variants (exercise the 24-i mirror)."""
    P = []

    def add(label, pos, asym):
        P.append({"label": label, "pos": pos, "asymmetric": asym})

    # 1. Opening, white to move, 3-1 (diced). Symmetric -> baseline.
    add("opening-white-31",
        {"points": list(OPENING), "bar": {"white": 0, "black": 0},
         "turn": "white", "dice": [3, 1], "matchLength": 0, "plies": 0}, False)

    # 2. Opening, black to move, 3-1 (diced). Mirror of #1 (24-i path).
    add("opening-black-31",
        {"points": list(OPENING), "bar": {"white": 0, "black": 0},
         "turn": "black", "dice": [3, 1], "matchLength": 0, "plies": 0}, False)

    # 3. Opening, white, diceless -> cube decision + evaluate.
    add("opening-white-diceless",
        {"points": list(OPENING), "bar": {"white": 0, "black": 0},
         "turn": "white", "matchLength": 0}, False)

    # 4. ASYMMETRIC race: white far ahead (both borne in, white nearly home).
    #    white stacked on low points (near own home 1-6 -> structured idx 0-5),
    #    black stacked on its home (structured idx 18-23). No contact.
    race = [0] * 24
    # white 15 checkers on structured points 0..5 (own home) — ahead
    for i, c in {0: 3, 1: 3, 2: 3, 3: 2, 4: 2, 5: 2}.items():
        race[i] = c
    # black 15 checkers on structured 18..23, further from its home -> behind
    for i, c in {18: 2, 19: 2, 20: 2, 21: 3, 22: 3, 23: 3}.items():
        race[i] = -c
    add("race-white-ahead-diced",
        {"points": race, "bar": {"white": 0, "black": 0},
         "turn": "white", "dice": [6, 4], "matchLength": 0, "plies": 0}, True)
    add("race-white-ahead-diceless",
        {"points": race, "bar": {"white": 0, "black": 0},
         "turn": "white", "matchLength": 0}, True)

    # 5. ASYMMETRIC bar/hit: white has a checker on the bar vs an opponent
    #    blot in white's entry zone. Entering from the bar is directional.
    #    MUST keep 15 white checkers: the bar checker is moved OFF the board
    #    (remove one white from structured 23 / white's 24pt) so total stays 15,
    #    else gnubg rejects the 16-checker board and silently keeps the prior pos.
    barpos = list(OPENING)
    barpos[23] = 1            # was 2 white on structured 23 -> 1 (the other is on bar)
    barpos[18] = -4           # black weakened on structured 18 (own 6pt for black)
    barpos[20] = -1           # black blot at structured 20 (white entry target w/ 4)
    add("bar-entry-white-diced",
        {"points": barpos, "bar": {"white": 1, "black": 0},
         "turn": "white", "dice": [6, 4], "matchLength": 0, "plies": 0}, True)

    # 6. ASYMMETRIC bearoff: white bearing off, black still has a back checker.
    bo = [0] * 24
    for i, c in {0: 3, 1: 3, 2: 3, 3: 3, 4: 3}.items():  # white 15 in home
        bo[i] = c
    bo[23] = -2              # black 2 on structured 23 (white's 24 / black's 1pt)
    bo[20] = -5
    bo[19] = -4
    bo[18] = -4
    add("bearoff-white-diced",
        {"points": bo, "bar": {"white": 0, "black": 0},
         "turn": "white", "dice": [5, 2], "matchLength": 0, "plies": 0}, True)

    # 7. ASYMMETRIC match-score cube: opening, white, 7pt match 5-2 white ahead.
    #    Match cube equities depend on the score -> catches match-id/score wiring.
    add("opening-white-match-5-2-diceless",
        {"points": list(OPENING), "bar": {"white": 0, "black": 0},
         "turn": "white", "matchLength": 7,
         "score": {"white": 5, "black": 2}}, True)

    return P


# ---------------------------------------------------------------------------
# gnubg-cli helper: runs INSIDE gnubg's embedded Python. Reuses the PRODUCTION
# structured->gnubgid encoder (verbatim copy from gnubg-service/gnubg_service.py;
# that module cannot be imported directly — its top-level main() starts the HTTP
# server and blocks). hint()/evaluate() + cube-text parse mirror _analyze.
# ---------------------------------------------------------------------------
_GNUBG_HELPER = r'''
import gnubg, json, os, sys, tempfile, re

_B64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"


def _base64_std(data):
    out = []
    for i in range(0, len(data), 3):
        chunk = data[i:i + 3]
        b0 = chunk[0]
        b1 = chunk[1] if len(chunk) > 1 else 0
        b2 = chunk[2] if len(chunk) > 2 else 0
        out.append(_B64[b0 >> 2])
        out.append(_B64[((b0 & 3) << 4) | (b1 >> 4)])
        if len(chunk) > 1:
            out.append(_B64[((b1 & 15) << 2) | (b2 >> 6)])
        if len(chunk) > 2:
            out.append(_B64[b2 & 63])
    return "".join(out)


def position_key_bytes(board):
    key = bytearray(10)
    bit = 0
    for side in board:
        for j in range(25):
            for _ in range(int(side[j])):
                key[bit >> 3] |= 1 << (bit & 7)
                bit += 1
            bit += 1
    return bytes(key)


def encode_position_id(board):
    return _base64_std(position_key_bytes(board))


def _log2_int(v):
    n = 0
    v = int(v)
    while v > 1:
        v >>= 1
        n += 1
    return n


def encode_match_id(f):
    bits = []

    def put(value, nbits):
        value = int(value)
        for k in range(nbits):
            bits.append((value >> k) & 1)

    put(f.get("cube_loglevel", 0), 4)
    put(f.get("cube_owner", 3), 2)
    put(f.get("player_on_roll", 0), 1)
    put(1 if f.get("crawford") else 0, 1)
    put(f.get("game_state", 1), 3)
    put(f.get("player_on_move", 0), 1)
    put(1 if f.get("doubled") else 0, 1)
    put(f.get("resigned", 0), 2)
    put(f.get("dice0", 0), 3)
    put(f.get("dice1", 0), 3)
    put(f.get("match_length", 0), 15)
    put(f.get("score0", 0), 15)
    put(f.get("score1", 0), 15)
    while len(bits) % 8:
        bits.append(0)
    data = bytearray((len(bits) + 7) // 8)
    for i, b in enumerate(bits):
        if b:
            data[i >> 3] |= 1 << (i & 7)
    return _base64_std(bytes(data))


def _structured_to_boards(pos):
    pts = pos["points"]
    bar = pos.get("bar", {}) or {}
    white = [0] * 25
    black = [0] * 25
    for p in range(24):
        v = int(pts[p])
        if v > 0:
            white[p] = v
        elif v < 0:
            black[23 - p] = -v
    white[24] = int(bar.get("white", 0) or 0)
    black[24] = int(bar.get("black", 0) or 0)
    return white, black


def structured_to_gnubgid(pos):
    white, black = _structured_to_boards(pos)
    turn = pos.get("turn", "white")
    onroll_white = (turn == "white")
    onroll = white if onroll_white else black
    opp = black if onroll_white else white
    posid = encode_position_id((opp, onroll))
    on_roll_idx = 0 if onroll_white else 1
    cube = pos.get("cube", {}) or {}
    owner = cube.get("owner", None)
    cube_owner = 3 if owner is None else (0 if owner == "white" else 1)
    dice = pos.get("dice", []) or []
    score = pos.get("score", {}) or {}
    fields = {
        "cube_loglevel": _log2_int(int(cube.get("value", 1) or 1)),
        "cube_owner": cube_owner,
        "player_on_roll": on_roll_idx,
        "crawford": 1 if pos.get("crawford") else 0,
        "game_state": 1,
        "player_on_move": on_roll_idx,
        "doubled": 0,
        "resigned": 0,
        "dice0": int(dice[0]) if len(dice) > 0 else 0,
        "dice1": int(dice[1]) if len(dice) > 1 else 0,
        "match_length": int(pos.get("matchLength", 0) or 0),
        "score0": int(score.get("white", 0) or 0),
        "score1": int(score.get("black", 0) or 0),
    }
    return posid + ":" + encode_match_id(fields)


def _num(s):
    return float(s.replace(",", "."))


def _parse_cube_text(text):
    names = {
        "No double": "noDouble", "No redouble": "noDouble",
        "Double, pass": "doublePass", "Redouble, pass": "doublePass",
        "Double, take": "doubleTake", "Redouble, take": "doubleTake",
        "Too good to double, pass": "doublePass", "Too good to double, take": "doubleTake",
    }
    eq = {}
    for line in (text or "").splitlines():
        m = re.match(r"\s*\d+\.\s+(.+?)\s+([+-]?\d+[.,]\d+)", line)
        if m:
            key = names.get(m.group(1).strip())
            if key and key not in eq:
                eq[key] = _num(m.group(2))
    proper = None
    for line in (text or "").splitlines():
        if "Proper cube action:" in line:
            proper = line.split(":", 1)[1].strip()
    return {"equities": eq, "proper": proper}


def _capture_hint_text():
    path = os.path.join(tempfile.gettempdir(), "gnubg_capture_fix.txt")
    old = os.dup(1)
    f = open(path, "w")
    try:
        os.dup2(f.fileno(), 1)
        try:
            gnubg.command("hint")
        except Exception:
            pass
    finally:
        os.dup2(old, 1)
        os.close(old)
        f.close()
    try:
        return open(path).read()
    except Exception:
        return ""


def analyze_one(pos):
    gid = structured_to_gnubgid(pos)
    gnubg.setgnubgid(gid)
    plies = pos.get("plies")
    if plies is not None:
        try:
            gnubg.command("set evaluation chequer evaluation plies %d" % int(plies))
            gnubg.command("set evaluation cubedecision evaluation plies %d" % int(plies))
        except Exception:
            pass
    dice = [d for d in (pos.get("dice") or []) if d]
    rec = {"source": "gnubg-cli", "gnubgid": gid}
    if len(dice) >= 2:
        h = gnubg.hint()
        cands = h.get("hint") if isinstance(h, dict) else None
        rec["hint"] = [
            {"move": c.get("move"), "equity": float(c.get("equity") or 0.0)}
            for c in (cands or [])
        ]
    else:
        ev = list(gnubg.evaluate())
        rec["evaluate"] = [float(x) for x in ev[:5]]
        rec["cube"] = _parse_cube_text(_capture_hint_text())
    return rec


def main():
    in_path = os.environ["FIX_IN"]
    out_path = os.environ["FIX_OUT"]
    corpus = json.load(open(in_path))
    results = []
    for item in corpus:
        try:
            g = analyze_one(item["pos"])
        except Exception as e:
            import traceback
            g = {"source": "gnubg-cli", "error": traceback.format_exc()}
        results.append({"label": item["label"], "asymmetric": item["asymmetric"],
                        "pos": item["pos"], "gnubg": g})
    with open(out_path, "w") as f:
        json.dump(results, f, indent=1)


main()
'''


def _capture_gnubg_cli(cli_path):
    corpus = _corpus()
    tmp_in = os.path.join(tempfile.gettempdir(), "fix_corpus_in.json")
    tmp_out = os.path.join(tempfile.gettempdir(), "fix_corpus_out.json")
    tmp_helper = os.path.join(tempfile.gettempdir(), "fix_helper.py")
    with open(tmp_in, "w") as f:
        json.dump(corpus, f)
    with open(tmp_helper, "w") as f:
        f.write(_GNUBG_HELPER)
    if os.path.exists(tmp_out):
        os.remove(tmp_out)
    env = dict(os.environ, FIX_IN=tmp_in, FIX_OUT=tmp_out)
    # gnubg-cli drops into an interactive prompt after -p; feed EOF via stdin and
    # cap wall time so a stuck engine never wedges the capture.
    with open(os.devnull) as devnull:
        subprocess.run([cli_path, "-t", "-q", "-p", tmp_helper],
                       stdin=devnull, stdout=subprocess.DEVNULL,
                       stderr=subprocess.DEVNULL, env=env, timeout=600)
    if not os.path.exists(tmp_out):
        raise SystemExit("gnubg-cli produced no output (helper failed to write)")
    with open(tmp_out) as f:
        return json.load(f)


def _capture_http(url, secret):
    import urllib.request
    results = []
    for item in _corpus():
        body = json.dumps(item["pos"]).encode()
        req = urllib.request.Request(url, data=body, method="POST",
                                     headers={"Content-Type": "application/json",
                                              "x-gnubg-secret": secret})
        with urllib.request.urlopen(req, timeout=120) as resp:
            raw = json.loads(resp.read())
        # Normalize the gnubg-service /analyze response into the fixture schema.
        g = {"source": "http", "gnubgid": raw.get("gnubgid")}
        res = raw.get("result")
        if isinstance(res, dict) and isinstance(res.get("hint"), list):
            g["hint"] = [{"move": c.get("move"), "equity": float(c.get("equity") or 0.0)}
                         for c in res["hint"]]
        if raw.get("evaluate") is not None:
            g["evaluate"] = [float(x) for x in list(raw["evaluate"])[:5]]
        if raw.get("cube") is not None:
            cube = raw["cube"]
            g["cube"] = {"equities": cube.get("equities", {}), "proper": cube.get("proper")}
        results.append({"label": item["label"], "asymmetric": item["asymmetric"],
                        "pos": item["pos"], "gnubg": g})
    return results


def main(argv):
    if "--gnubg-cli" in argv:
        i = argv.index("--gnubg-cli")
        cli = argv[i + 1] if len(argv) > i + 1 and not argv[i + 1].startswith("-") else \
            os.environ.get("GNUBG_CLI",
                           os.path.expanduser("~/AppData/Local/gnubg/gnubg-cli.exe"))
        print("capturing via gnubg-cli:", cli)
        results = _capture_gnubg_cli(cli)
    else:
        url = os.environ.get("GNUBG_URL", "http://127.0.0.1:8092/analyze")
        secret = os.environ.get("GNUBG_SECRET", "")
        print("capturing via HTTP:", url)
        results = _capture_http(url, secret)

    os.makedirs(os.path.dirname(FIXTURE), exist_ok=True)
    with open(FIXTURE, "w") as f:
        json.dump(results, f, indent=1)
    n_asym = sum(1 for r in results if r["asymmetric"])
    n_err = sum(1 for r in results if "error" in r["gnubg"])
    print(f"wrote {len(results)} records ({n_asym} asymmetric, {n_err} errors) -> {FIXTURE}")


if __name__ == "__main__":
    main(sys.argv[1:])
