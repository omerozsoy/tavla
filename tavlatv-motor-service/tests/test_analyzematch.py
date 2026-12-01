"""Task 8: /analyzematch minimal response (names + matchLength, no statistics_match)."""
import pytest
import sys
import os

# Add parent to path so we can import contract
sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from contract import analyzematch_response


_MAT_FIXTURE = """; 7 point match
 Player1 : Player2

 Game 1
 Player1 : 0   Player2 : 0
  1) 31: 24/23 24/21             65: 24/18 13/8
"""


class TestAnalyzeMatch:
    def test_ok_true_with_valid_mat(self):
        """Valid .mat -> ok=True."""
        resp = analyzematch_response(_MAT_FIXTURE, 2)
        assert resp["ok"] is True

    def test_matchlength_from_header(self):
        """Match length extracted from .mat header."""
        resp = analyzematch_response(_MAT_FIXTURE, 2)
        assert resp["matchLength"] == 7

    def test_matchlength_zero_for_money(self):
        """Money match (no 'point match') -> matchLength=0."""
        money_mat = """; money match

 Game 1
 Player1 : Player2
  1) 31: 24/23 24/21
"""
        resp = analyzematch_response(money_mat, 2)
        assert resp["matchLength"] == 0

    def test_names_extraction_p0_white_p1_black(self):
        """names array: p0=white (left), p1=black (right)."""
        resp = analyzematch_response(_MAT_FIXTURE, 2)
        assert resp["names"] == ["Player1", "Player2"]
        assert len(resp["names"]) == 2

    def test_players_array_structure(self):
        """players array with two entries, each has name field."""
        resp = analyzematch_response(_MAT_FIXTURE, 2)
        assert "players" in resp
        assert len(resp["players"]) == 2
        assert resp["players"][0]["name"] == "Player1"
        assert resp["players"][1]["name"] == "Player2"

    def test_no_statistics_match_key(self):
        """statistics_match key MUST NOT be present (intentional)."""
        resp = analyzematch_response(_MAT_FIXTURE, 2)
        assert "statistics_match" not in resp

    def test_empty_mat_returns_ok_false(self):
        """Empty/unparseable .mat -> ok=False + error."""
        resp = analyzematch_response("", 2)
        assert resp["ok"] is False
        assert "error" in resp

    def test_whitespace_only_mat_returns_ok_false(self):
        """Whitespace-only .mat -> ok=False."""
        resp = analyzematch_response("   \n\n  ", 2)
        assert resp["ok"] is False

    def test_default_names_if_not_found(self):
        """Malformed .mat (no recognizable Player line) -> fallback or extracted names."""
        malformed = "7 point match"
        resp = analyzematch_response(malformed, 2)
        # Parser will either extract nothing or fallback to defaults
        assert len(resp["names"]) == 2

    def test_plies_parameter_accepted(self):
        """Function accepts plies parameter (not validated here, just accepted)."""
        resp = analyzematch_response(_MAT_FIXTURE, plies=4)
        assert resp["ok"] is True
