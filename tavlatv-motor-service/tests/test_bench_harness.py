"""
TDD — Task 1: benchmark + quality harness.

RED first (run before benchmark_quality.py + corpus.json exist),
GREEN after implementation.

Intentionally uses a 10-position mini-corpus for the fast test,
but imports and validates the real ≥50-position corpus.json too.
"""
import os
import sys
import json
import pytest

# Engine path — also set CWD so relative-path model files are found
_motor = os.environ.get("TAVLATV_MOTOR_PATH", "")
if _motor:
    if _motor not in sys.path:
        sys.path.insert(0, _motor)
    os.chdir(_motor)  # engine loads 'tavlatv_dat_decompressed.bin' via relative path

# bench package
_svc = os.path.join(os.path.dirname(__file__), "..")
if _svc not in sys.path:
    sys.path.insert(0, _svc)

import tavlatv_server as xs
from bench.benchmark_quality import run_bench  # noqa: E402


# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
_OPENING_OWN = {"X": {6: 5, 8: 3, 13: 5, 24: 2},
                "O": {6: 5, 8: 3, 13: 5, 24: 2}}

_FAST_DICE = [
    [1, 2], [3, 4], [5, 6], [2, 2],
    [1, 3], [2, 5], [4, 6], [3, 5],
    [1, 6], [2, 4],
]


@pytest.fixture(scope="module")
def mini_corpus():
    """10-position mini-corpus: opening board with varied dice (ply=2 is fast here)."""
    positions = []
    for dice in _FAST_DICE:
        pos = {**_OPENING_OWN, "dice": dice}
        moves = xs.analyze_moves(pos["X"], pos["O"], pos["dice"], ply=2)
        if moves:
            positions.append(pos)
    assert len(positions) >= 10, "Opening positions not all valid"
    return positions


@pytest.fixture(scope="module")
def full_corpus():
    path = os.path.join(os.path.dirname(__file__), "..", "bench", "corpus.json")
    with open(path) as f:
        return json.load(f)


# ---------------------------------------------------------------------------
# Tests
# ---------------------------------------------------------------------------
class TestCorpusJson:
    def test_corpus_has_at_least_50_positions(self, full_corpus):
        assert len(full_corpus) >= 50, f"corpus.json has only {len(full_corpus)} positions"

    def test_all_positions_have_required_keys(self, full_corpus):
        for i, pos in enumerate(full_corpus):
            assert "X" in pos and "O" in pos and "dice" in pos, f"pos[{i}] missing keys"

    def test_all_positions_yield_non_empty_analyze_moves(self, full_corpus):
        """analyze_moves always returns ≥1 entry (pass move included); verify no crashes."""
        errors = []
        for i, pos in enumerate(full_corpus):
            try:
                # JSON keys are strings; engine needs int keys
                X = {int(k): v for k, v in pos["X"].items()}
                O = {int(k): v for k, v in pos["O"].items()}
                moves = xs.analyze_moves(X, O, pos["dice"], ply=2)
                if not moves:
                    errors.append((i, "empty"))
            except Exception as exc:
                errors.append((i, str(exc)))
        assert not errors, f"Errors at positions: {errors[:5]}"


class TestRunBenchBaseline:
    """top_k=None → baseline vs itself; agreement must be 100%, delta 0."""

    def test_agree_pct_is_100(self, mini_corpus):
        result = run_bench(mini_corpus, top_k=None)
        assert result["best_move_agree_pct"] == 100.0

    def test_max_equity_delta_near_zero(self, mini_corpus):
        result = run_bench(mini_corpus, top_k=None)
        assert result["max_equity_delta"] < 1e-9

    def test_speedup_in_sane_band(self, mini_corpus):
        result = run_bench(mini_corpus, top_k=None)
        # both runs identical → speedup ≈ 1; allow 0.5–2.0 for timing noise
        assert 0.5 <= result["speedup"] <= 2.0, (
            f"speedup={result['speedup']:.3f} out of [0.5, 2.0] band"
        )

    def test_returns_all_keys(self, mini_corpus):
        result = run_bench(mini_corpus, top_k=None)
        for k in ("best_move_agree_pct", "max_equity_delta", "mean_played_loss_delta",
                  "speedup", "full_ms", "filt_ms"):
            assert k in result

    def test_full_corpus_baseline(self, full_corpus):
        """Sanity: full corpus also agrees 100% with itself."""
        result = run_bench(full_corpus, top_k=None)
        assert result["best_move_agree_pct"] == 100.0
        assert result["max_equity_delta"] < 1e-9
