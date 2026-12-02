"""
Benchmark + quality harness: compare BASELINE (full analyze_moves) vs CANDIDATE
(filtered, top_k). Task 1 builds the harness; Task 2 adds the filter.

Usage:
    from bench.benchmark_quality import run_bench
    result = run_bench(positions, top_k=None)   # Task 1: baseline vs itself
    result = run_bench(positions, top_k=5)      # Task 2+: baseline vs filtered
"""
import sys
import os
import time
import json
import hashlib

# Allow running with TAVLATV_MOTOR_PATH env var.
# The engine uses relative paths (e.g. 'tavlatv_dat_decompressed.bin')
# so we must add the motor directory to sys.path AND set it as CWD.
_motor_path = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor_path:
    if _motor_path not in sys.path:
        sys.path.insert(0, _motor_path)
    # engine loads model files via relative paths — cwd must be motor dir
    os.chdir(_motor_path)

import tavlatv_server as xs  # noqa: E402

# ---------------------------------------------------------------------------
# Task 3: chosen K — lowest K that passes the quality gate.
# Gate: best_move_agree_pct >= 99.0 AND mean_played_loss_delta <= 0.02
#       AND speedup > 1.5
# ---------------------------------------------------------------------------
QUALITY_TOP_K = 8  # tuned in Task 3; update after sweep

# ---------------------------------------------------------------------------
# Baseline cache helpers
# ---------------------------------------------------------------------------
_BENCH_DIR = os.path.dirname(os.path.abspath(__file__))
_CACHE_PATH = os.path.join(_BENCH_DIR, "baseline_cache.json")


def _corpus_hash(positions: list[dict]) -> str:
    """Stable SHA-256 of the corpus content (position list)."""
    blob = json.dumps(positions, sort_keys=True, separators=(",", ":")).encode()
    return hashlib.sha256(blob).hexdigest()


def _load_baseline_cache(corpus_hash: str) -> list[dict] | None:
    """Return cached baseline list if the hash matches, else None."""
    if not os.path.exists(_CACHE_PATH):
        return None
    try:
        with open(_CACHE_PATH, "r") as f:
            cached = json.load(f)
        if cached.get("corpus_hash") == corpus_hash:
            return cached["baseline"]
    except Exception:
        pass
    return None


def _save_baseline_cache(corpus_hash: str, baseline: list[dict]) -> None:
    # Engine returns numpy float32 equity/win/etc. -> default=float coerces them
    # (plain json.dump raises "float32 is not JSON serializable").
    with open(_CACHE_PATH, "w") as f:
        json.dump({"corpus_hash": corpus_hash, "baseline": baseline}, f, default=float)


def _int_keys(d: dict) -> dict:
    """JSON loads dict keys as strings; engine needs int keys."""
    return {int(k): v for k, v in d.items()}


def _compute_baseline(positions: list[dict]) -> tuple[list[dict], float]:
    """Run full 2-ply on every position. Returns (baseline_list, elapsed_sec)."""
    baseline = []
    t_full = 0.0
    for pos in positions:
        X, O, dice = _int_keys(pos["X"]), _int_keys(pos["O"]), pos["dice"]
        t0 = time.perf_counter()
        base = xs.analyze_moves(X, O, dice, 2)
        t_full += time.perf_counter() - t0
        baseline.append({"moves": base})
    return baseline, t_full


def run_bench(positions: list[dict], top_k: int | None = None) -> dict:
    """
    Args:
        positions: list of {X, O, dice} dicts (own-numbering, X=on-roll).
        top_k:     None → both sides run full analyze_moves (baseline vs itself).
                   int  → candidate uses top_k (Task 2 wires this in).
    Returns:
        {best_move_agree_pct, max_equity_delta, mean_played_loss_delta,
         speedup, full_ms, filt_ms}

    Task 3: baseline is cached in bench/baseline_cache.json keyed by SHA-256
    of the corpus. First call computes + caches the full 2-ply baseline (~50 min
    for 70 positions). Subsequent calls for any top_k load the cache and only
    run the filtered candidate side.
    """
    corpus_hash = _corpus_hash(positions)
    cached_baseline = _load_baseline_cache(corpus_hash)

    if cached_baseline is None:
        print(f"[bench] No baseline cache found — computing full 2-ply baseline "
              f"({len(positions)} positions). This takes ~50 min.", flush=True)
        baseline_list, t_full = _compute_baseline(positions)
        _save_baseline_cache(corpus_hash, baseline_list)
        print(f"[bench] Baseline cached to {_CACHE_PATH}", flush=True)
        # ponytail: t_full is real wall time from this run; reused on cache hit below
    else:
        print(f"[bench] Baseline cache hit ({corpus_hash[:12]}…). "
              f"Skipping full 2-ply pass.", flush=True)
        baseline_list = cached_baseline
        t_full = None  # will be estimated from cache timing marker if present

    agree = 0
    max_eq_delta = 0.0
    played_loss_deltas: list[float] = []
    t_filt = 0.0
    t_full_measured = 0.0  # only if we recomputed baseline this call

    for i, pos in enumerate(positions):
        X, O, dice = _int_keys(pos["X"]), _int_keys(pos["O"]), pos["dice"]
        base = baseline_list[i]["moves"]

        # --- CANDIDATE ---
        t0 = time.perf_counter()
        if top_k is not None:
            cand = xs.analyze_moves(X, O, dice, 2, top_k=top_k)
        else:
            cand = xs.analyze_moves(X, O, dice, 2)
        t_filt += time.perf_counter() - t0

        if not base or not cand:
            continue

        # best-move agreement
        if base[0]["move"] == cand[0]["move"]:
            agree += 1

        # equity delta on best move
        eq_delta = abs(base[0]["equity"] - cand[0]["equity"])
        if eq_delta > max_eq_delta:
            max_eq_delta = eq_delta

        # played-loss delta: use 2nd-best baseline move as "played"
        if len(base) >= 2:
            played_move = base[1]["move"]
            base_played = next((m for m in base if m["move"] == played_move), None)
            cand_played = next((m for m in cand if m["move"] == played_move), None)
            if base_played and cand_played:
                pl_base = base[0]["equity"] - base_played["equity"]
                pl_cand = cand[0]["equity"] - cand_played["equity"]
                played_loss_deltas.append(abs(pl_base - pl_cand))

    n = len(positions)
    agree_pct = 100.0 * agree / n if n > 0 else 0.0
    mean_pl = (sum(played_loss_deltas) / len(played_loss_deltas)
               if played_loss_deltas else 0.0)

    # speedup: if baseline was freshly computed we have real t_full;
    # if loaded from cache we use the stored full_ms if present, else None → NaN
    if t_full is not None:
        # fresh computation — also save timing for future cache hits
        try:
            with open(_CACHE_PATH, "r") as f:
                cached = json.load(f)
            cached["full_ms"] = t_full * 1000
            with open(_CACHE_PATH, "w") as f:
                json.dump(cached, f)
        except Exception:
            pass
        speedup = (t_full / t_filt) if t_filt > 0 else 1.0
        full_ms = t_full * 1000
    else:
        # cache hit: read stored full_ms if available
        try:
            with open(_CACHE_PATH, "r") as f:
                cached = json.load(f)
            full_ms_stored = cached.get("full_ms")
        except Exception:
            full_ms_stored = None
        if full_ms_stored and t_filt > 0:
            speedup = (full_ms_stored / 1000) / t_filt
            full_ms = full_ms_stored
        else:
            speedup = float("nan")
            full_ms = float("nan")

    return {
        "best_move_agree_pct": agree_pct,
        "max_equity_delta": max_eq_delta,
        "mean_played_loss_delta": mean_pl,
        "speedup": speedup,
        "full_ms": full_ms,
        "filt_ms": t_filt * 1000,
    }
