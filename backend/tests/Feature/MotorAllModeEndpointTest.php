<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Faz-4b Task 2: 'all' modunda NON-admin maç da motor servis edilir.
 *
 * Kod değişikliği BEKLENMEZ — resolver (Task 1) tüm endpoint'lere akar. Bir test
 * kırılırsa o endpoint'te gizli config==='admin'/involvesAdmin hardcode'u var demektir.
 */
class MotorAllModeEndpointTest extends TestCase
{
    use RefreshDatabase;

    private function regular(string $suffix = 'r'): User
    {
        return User::factory()->create([
            'is_admin'   => false,
            'plan'       => 'premium',
            'plan_until' => now()->addYear()->toDateTimeString(),
        ]);
    }

    private function matchRow(User $owner, array $force = [], ?string $motorReview = null, string $roomCode = 'ALL1'): MatchResult
    {
        $mr = MatchResult::create([
            'user_id'         => $owner->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1510,
            'delta'           => 10,
            'match_length'    => 5,
            'match_type'      => 'match',
            'room_code'       => $roomCode,
        ]);
        if ($force !== []) {
            $mr->forceFill($force)->save();
        }
        if ($motorReview !== null) {
            MatchResult::where('id', $mr->id)->update(['motor_review' => $motorReview]);
            $mr->refresh();
        }

        return $mr;
    }

    /** 'all' + NON-admin kullanıcının maçı → myMatches motor_pr döner, engine='motor', DB değişmez. */
    public function test_my_matches_serves_motor_for_non_admin_under_all(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);

        $reg = $this->regular();
        $mr = $this->matchRow($reg, force: [
            'gnubg_pr' => 6.0, 'gnubg_checker_pr' => 4.0, 'gnubg_cube_pr' => 2.0,
            'motor_pr' => 2.2, 'motor_checker_pr' => 1.5, 'motor_cube_pr' => 0.7,
        ], roomCode: 'ALLMM');

        Sanctum::actingAs($reg);
        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'ALLMM');

        $this->assertNotNull($row);
        $this->assertSame(2.2, (float) $row['gnubg_pr'], "'all' non-admin → motor_pr");
        $this->assertSame('motor', $row['engine']);
        // DB değişmez (saf gösterim)
        $this->assertSame(6.0, (float) $mr->fresh()->gnubg_pr, 'DB gnubg_pr dokunulmaz');
    }

    /** 'all' + non-admin maç + motor_review → tavlatv-review engine='motor'. */
    public function test_review_endpoint_serves_motor_for_non_admin_under_all(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);

        $reg = $this->regular('r2');
        $motorLog = [['move' => 'motor-all-move']];
        $mr = $this->matchRow($reg,
            motorReview: json_encode(['ok' => true, 'log' => $motorLog, 'matchLength' => 1, 'decisions' => []]),
            roomCode: 'ALLRV');

        $response = $this->actingAs($reg, 'sanctum')->getJson("/api/me/matches/{$mr->id}/tavlatv-review");
        $response->assertOk();
        $response->assertJsonPath('engine', 'motor');
        $response->assertJsonPath('log', $motorLog);
    }

    /** 'all' + non-admin maç → roomSummary engine='motor' + authPr motor. */
    public function test_room_summary_serves_motor_for_non_admin_under_all(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);

        $reg = $this->regular('r3');
        $motorLog = [['move' => 'motor-all-room']];
        $mr = $this->matchRow($reg,
            motorReview: json_encode(['ok' => true, 'log' => $motorLog, 'matchLength' => 3, 'decisions' => []]),
            roomCode: 'ALLRS');
        MatchResult::where('id', $mr->id)->update(['motor_pr' => 1.1, 'gnubg_pr' => 9.99]);

        $response = $this->getJson('/api/rooms/ALLRS/summary');
        $response->assertOk();
        $response->assertJsonPath('ready', true);
        $response->assertJsonPath('engine', 'motor');
        // authPr gnubg sentinel 9.99 taşımamalı
        $data = $response->json();
        $allPr = array_filter(array_column(array_values(array_filter($data['authPr'] ?? [])), 'pr'));
        foreach ($allPr as $pr) {
            $this->assertNotEquals(9.99, $pr, 'authPr gnubg_pr taşımamalı');
        }
    }

    /** 'all' modda myMatches isteği rating/DB'yi MUTATE etmez (saf gösterim). */
    public function test_all_mode_does_not_mutate_db_or_rating(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);

        $reg = $this->regular('r4');
        $mr = $this->matchRow($reg, force: ['gnubg_pr' => 7.0, 'motor_pr' => 1.0], roomCode: 'ALLDB');
        $origRating = $reg->fresh()->rating; // DB default (bellek-içi attribute null olabilir)

        Sanctum::actingAs($reg);
        $this->getJson('/api/me/matches')->assertOk();

        $this->assertSame(7.0, (float) $mr->fresh()->gnubg_pr, 'DB gnubg_pr değişmedi');
        $this->assertSame($origRating, $reg->fresh()->rating, 'rating değişmedi');
    }
}
