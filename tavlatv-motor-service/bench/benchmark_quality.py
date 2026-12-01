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


def _int_keys(d: dict) -> dict:
    """JSON loads dict keys as strings; engine needs int keys."""
    return {int(k): v for k, v in d.items()}


def run_bench(positions: list[dict], top_k: int | None = None) -> dict:
    """
    Args:
        positions: list of {X, O, dice} dicts (own-numbering, X=on-roll).
        top_k:     None → both sides run full analyze_moves (baseline vs itself).
                   int  → candidate uses top_k (Task 2 wires this in).
    Returns:
        {best_move_agree_pct, max_equity_delta, mean_played_loss_delta,
         speedup, full_ms, filt_ms}
    """
    agree = 0
    max_eq_delta = 0.0
    played_loss_deltas: list[float] = []

    t_full = 0.0
    t_filt = 0.0

    for pos in positions:
        X, O, dice = _int_keys(pos["X"]), _int_keys(pos["O"]), pos["dice"]

        # --- BASELINE (always full) ---
        t0 = time.perf_counter()
        base = xs.analyze_moves(X, O, dice, 2)
        t_full += time.perf_counter() - t0

        # --- CANDIDATE ---
        t0 = time.perf_counter()
        # ponytail: forward-compat guard — top_k param added in Task 2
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
            # played_loss = best.equity - played.equity  (always ≥ 0)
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
    speedup = (t_full / t_filt) if t_filt > 0 else 1.0

    return {
        "best_move_agree_pct": agree_pct,
        "max_equity_delta": max_eq_delta,
        "mean_played_loss_delta": mean_pl,
        "speedup": speedup,
        "full_ms": t_full * 1000,
        "filt_ms": t_filt * 1000,
    }
