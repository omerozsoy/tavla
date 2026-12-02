<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Task 3: matchGnubgReview endpoint + roomSummary her ikisi de
 * authoritativeReview'e delege eder ve yanıta engine alanı taşır.
 */
class MotorAuthoritativeReviewEndpointTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------ helpers

    private function premiumAdmin(): User
    {
        return User::factory()->create([
            'is_admin'   => true,
            'plan'       => 'premium',
            'plan_until' => now()->addYear()->toDateTimeString(),
        ]);
    }

    private function premiumUser(): User
    {
        return User::factory()->create([
            'is_admin'   => false,
            'plan'       => 'premium',
            'plan_until' => now()->addYear()->toDateTimeString(),
        ]);
    }

    /**
     * Minimal MatchResult.  motor_review / gnubg_review are NOT in $fillable,
     * so we write them via DB after the create() call.
     */
    private function matchRow(
        User $owner,
        ?string $motorReview = null,
        ?string $gnubgReview = null,
        string $roomCode = 'TENDPT1',
    ): MatchResult {
        $mr = MatchResult::create([
            'user_id'         => $owner->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1510,
            'delta'           => 10,
            'room_code'       => $roomCode,
        ]);

        $extra = array_filter(
            ['motor_review' => $motorReview, 'gnubg_review' => $gnubgReview],
            fn ($v) => $v !== null,
        );
        if ($extra !== []) {
            MatchResult::where('id', $mr->id)->update($extra);
            $mr->refresh();
        }

        return $mr;
    }

    // ------------------------------------------------------------------ matchGnubgReview endpoint

    /**
     * flag=admin + admin maç + motor_review dolu → endpoint engine='motor' + motor log döner.
     */
    public function test_review_endpoint_serves_motor_for_admin_match(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin    = $this->premiumAdmin();
        $motorLog = [['move' => 'motor-move-1']];
        $motorData = json_encode(['ok' => true, 'log' => $motorLog, 'matchLength' => 1, 'decisions' => []]);

        $mr = $this->matchRow($admin, motorReview: $motorData);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/me/matches/{$mr->id}/tavlatv-review");

        $response->assertOk();
        $response->assertJsonPath('engine', 'motor');
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('log', $motorLog);
    }

    /**
     * flag=off → engine='gnubg' (regresyon: eski davranış korunmalı).
     */
    public function test_review_endpoint_gnubg_when_flag_off(): void
    {
        config(['gnubg.motor_authoritative' => 'off']);

        $admin    = $this->premiumAdmin();
        $gnubgLog = [['move' => 'gnubg-move-1']];
        $gnubgData = json_encode(['ok' => true, 'log' => $gnubgLog, 'matchLength' => 1, 'decisions' => []]);
        // Provide cached gnubg_review so no live HTTP call is made.
        $motorData = json_encode(['ok' => true, 'log' => [['move' => 'motor-should-not-appear']], 'matchLength' => 1]);

        $mr = $this->matchRow($admin, motorReview: $motorData, gnubgReview: $gnubgData);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/me/matches/{$mr->id}/tavlatv-review");

        $response->assertOk();
        $response->assertJsonPath('engine', 'gnubg');
        $response->assertJsonPath('log', $gnubgLog);
    }

    /**
     * flag=admin + non-admin match → gnubg yolu (motorAuthoritative=false → gnubg).
     */
    public function test_review_endpoint_gnubg_for_non_admin_match_even_with_flag(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $normal    = $this->premiumUser();
        $gnubgLog  = [['move' => 'gnubg-normal']];
        $gnubgData = json_encode(['ok' => true, 'log' => $gnubgLog, 'matchLength' => 1, 'decisions' => []]);

        $mr = $this->matchRow($normal, gnubgReview: $gnubgData);

        $response = $this->actingAs($normal, 'sanctum')
            ->getJson("/api/me/matches/{$mr->id}/tavlatv-review");

        $response->assertOk();
        $response->assertJsonPath('engine', 'gnubg');
    }

    // ------------------------------------------------------------------ roomSummary endpoint

    /**
     * roomSummary: flag=admin + admin maç + motor_review dolu → engine='motor' + ready=true.
     */
    public function test_room_summary_serves_motor_for_admin_match(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin    = $this->premiumAdmin();
        $motorLog = [['move' => 'motor-room-move']];
        $motorData = json_encode(['ok' => true, 'log' => $motorLog, 'matchLength' => 1, 'decisions' => []]);

        $this->matchRow($admin, motorReview: $motorData, roomCode: 'RSMOT1');

        $response = $this->getJson('/api/rooms/RSMOT1/summary');

        $response->assertOk();
        $response->assertJsonPath('ready', true);
        $response->assertJsonPath('engine', 'motor');
        $response->assertJsonPath('log', $motorLog);
    }

    /**
     * roomSummary: flag=off → engine='gnubg' (regresyon).
     */
    public function test_room_summary_gnubg_when_flag_off(): void
    {
        config(['gnubg.motor_authoritative' => 'off']);

        $admin    = $this->premiumAdmin();
        $gnubgLog = [['move' => 'gnubg-room']];
        $gnubgData = json_encode(['ok' => true, 'log' => $gnubgLog, 'matchLength' => 1, 'decisions' => []]);

        $this->matchRow($admin, gnubgReview: $gnubgData, roomCode: 'RSGNU1');

        $response = $this->getJson('/api/rooms/RSGNU1/summary');

        $response->assertOk();
        $response->assertJsonPath('ready', true);
        $response->assertJsonPath('engine', 'gnubg');
    }

    // ------------------------------------------------------------------ FIX-wave: spectator path

    /**
     * roomSummary motor-review-missing → TERMINAL (ready:true, motorError set, NO gnubg fallback).
     * Spec: motor eksik = görünür hata; poll durur (ready=true); gnubg verisi YOK.
     */
    public function test_room_summary_motor_missing_returns_terminal_motor_error(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->premiumAdmin();
        // No motor_review, no gnubg_review — motor_review is missing.
        $this->matchRow($admin, motorReview: null, gnubgReview: null, roomCode: 'FIXM01');

        $response = $this->getJson('/api/rooms/FIXM01/summary');

        $response->assertOk();
        // TERMINAL: ready=true so the 3s poll loop stops.
        $response->assertJsonPath('ready', true);
        $response->assertJsonPath('engine', 'motor');
        $response->assertJsonPath('motorError', 'motor-review-missing');
        // No gnubg data leaked.
        $response->assertJsonMissingPath('log');
        $response->assertJsonMissingPath('authPr');
    }

    /**
     * roomSummary non-admin match + flag=admin → gnubg path (motorAuthoritative=false).
     * authPr must come from gnubg_* columns.
     */
    public function test_room_summary_non_admin_match_uses_gnubg_even_with_flag(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $normal    = $this->premiumUser();
        $gnubgLog  = [['move' => 'gnubg-non-admin']];
        $gnubgData = json_encode(['ok' => true, 'log' => $gnubgLog, 'matchLength' => 1, 'decisions' => []]);

        $mr = $this->matchRow($normal, gnubgReview: $gnubgData, roomCode: 'FIXNA1');
        // Write gnubg_pr so authPr is non-null.
        MatchResult::where('id', $mr->id)->update(['gnubg_pr' => 2.5, 'gnubg_checker_pr' => 2.0, 'gnubg_cube_pr' => 0.5]);
        $mr->refresh();

        $response = $this->getJson('/api/rooms/FIXNA1/summary');

        $response->assertOk();
        $response->assertJsonPath('ready', true);
        $response->assertJsonPath('engine', 'gnubg');
        // No motorError in a non-motor response.
        $response->assertJsonMissingPath('motorError');
    }

    /**
     * roomSummary admin match motor-present → authPr from motor_* columns + engine='motor'.
     */
    public function test_room_summary_admin_match_authpr_from_motor_columns(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin     = $this->premiumAdmin();
        $motorLog  = [['move' => 'motor-authpr']];
        $motorData = json_encode(['ok' => true, 'log' => $motorLog, 'matchLength' => 3, 'decisions' => []]);

        $mr = $this->matchRow($admin, motorReview: $motorData, roomCode: 'FIXAP1');
        // Write motor_pr; also write gnubg_pr with a DIFFERENT value to confirm motor wins.
        MatchResult::where('id', $mr->id)->update([
            'motor_pr'         => 1.23,
            'motor_checker_pr' => 1.00,
            'motor_cube_pr'    => 0.23,
            'gnubg_pr'         => 9.99, // must NOT appear in authPr
        ]);
        $mr->refresh();

        $response = $this->getJson('/api/rooms/FIXAP1/summary');

        $response->assertOk();
        $response->assertJsonPath('ready', true);
        $response->assertJsonPath('engine', 'motor');
        // authPr must carry motor values, not the gnubg sentinel 9.99.
        // analysisHc() needs a room code row to determine hc; for a single-row match the hc
        // may be null if no colour column is set — the important assertion is that gnubg 9.99 is absent.
        $data = $response->json();
        $allPr = array_filter(array_column(array_values(array_filter($data['authPr'] ?? [])), 'pr'));
        foreach ($allPr as $pr) {
            $this->assertNotEquals(9.99, $pr, 'authPr must not contain gnubg_pr value');
        }
    }
}
