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
}
