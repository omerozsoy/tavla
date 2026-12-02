<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Task 2: motor_authoritative bayrağı + MatchResult::authoritativeReview resolver
 *
 * Direktif: flag=admin → motor-only, gnubg'ye DÜŞMEZ.
 * flag=off  → gnubgReview() yolu (mevcut davranış, engine='gnubg').
 */
class MotorAuthoritativeResolverTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------------ helpers

    private function adminUser(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function normalUser(): User
    {
        return User::factory()->create(['is_admin' => false]);
    }

    /**
     * Minimal MatchResult satırı.
     *
     * @param string|null $motorReview  motor_review kolonu değeri (JSON string veya null)
     * @param string|null $gnubgReview  gnubg_review kolonu değeri (JSON string veya null)
     */
    private function row(
        User $user,
        ?string $motorReview = null,
        ?string $gnubgReview = null,
    ): MatchResult {
        $mr = MatchResult::create([
            'user_id'         => $user->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1510,
            'delta'           => 10,
        ]);

        // motor_review / gnubg_review are NOT in $fillable (written by jobs via update()).
        // Use direct column update so the test fixture actually persists them.
        $extra = [];
        if ($motorReview !== null) {
            $extra['motor_review'] = $motorReview;
        }
        if ($gnubgReview !== null) {
            $extra['gnubg_review'] = $gnubgReview;
        }
        if ($extra !== []) {
            MatchResult::where('id', $mr->id)->update($extra);
            $mr->refresh();
        }

        return $mr;
    }

    // ------------------------------------------------------------------ tests

    /** flag=off → gnubgReview() yolu, engine='gnubg'. */
    public function test_flag_off_returns_gnubg(): void
    {
        config(['gnubg.motor_authoritative' => 'off']);

        $admin = $this->adminUser();
        $fakeGnubg = ['ok' => true, 'matchLength' => 1, 'decisions' => [], 'log' => []];

        // Stub gnubg_review cache so gnubgReview() returns from cache (no HTTP call needed).
        $mr = $this->row(
            $admin,
            motorReview: json_encode(['ok' => true, 'log' => []]),
            gnubgReview: json_encode($fakeGnubg),
        );

        $r = $mr->authoritativeReview();
        $this->assertSame('gnubg', $r['engine']);
    }

    /** flag=admin + admin maç + motor_review geçerli → motor döner, gnubg çağrılmaz. */
    public function test_admin_match_with_motor_review_returns_motor(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->adminUser();
        $motorData = ['ok' => true, 'log' => [['x' => 1]], 'matchLength' => 1];
        $mr = $this->row($admin, motorReview: json_encode($motorData));

        // GnuBgClient must NOT be called — no mock binding → any call would throw.
        $r = $mr->authoritativeReview();

        $this->assertSame('motor', $r['engine']);
        $this->assertTrue($r['ok']);
        $this->assertSame($motorData['log'], $r['log']);
    }

    /** flag=admin + admin maç + motor_review NULL → motor-missing, gnubg'ye DÜŞMEMELİ. */
    public function test_admin_match_without_motor_review_surfaces_motor_absent(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->adminUser();
        // gnubg_review dolu — ama motor_authoritative yolunda bu görmezden gelinmeli.
        $fakeGnubg = json_encode(['ok' => true, 'matchLength' => 1, 'decisions' => [], 'log' => []]);
        $mr = $this->row($admin, gnubgReview: $fakeGnubg); // motorReview=null

        $r = $mr->authoritativeReview();

        $this->assertSame('motor', $r['engine']); // gnubg'ye DÜŞMEDI
        $this->assertFalse($r['ok']);
        $this->assertSame('motor-review-missing', $r['error']);
    }

    /** flag=admin + admin maç + motor_review bozuk JSON → motor-corrupt, gnubg'ye DÜŞMEMELİ. */
    public function test_corrupt_motor_review_surfaces_error(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->adminUser();
        $mr = $this->row($admin, motorReview: '{bozuk');

        $r = $mr->authoritativeReview();

        $this->assertSame('motor', $r['engine']);
        $this->assertFalse($r['ok']);
        $this->assertSame('motor-review-corrupt', $r['error']);
    }

    /** flag=admin ama maçta admin YOK → motorAuthoritative()=false → gnubg yolu. */
    public function test_non_admin_match_returns_gnubg_even_with_flag(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $normal = $this->normalUser();
        $fakeGnubg = ['ok' => true, 'matchLength' => 1, 'decisions' => [], 'log' => []];
        $mr = $this->row(
            $normal,
            motorReview: json_encode(['ok' => true, 'log' => []]),
            gnubgReview: json_encode($fakeGnubg),
        );

        $this->assertFalse($mr->motorAuthoritative());
        $this->assertSame('gnubg', $mr->authoritativeReview()['engine']);
    }

    /**
     * motorAuthoritative($adminIds) → IN-MEMORY, DB sorgusu YOK.
     * user_id adminIds içinde → true; involvesAdmin() (DB) ÇAĞRILMAMALI.
     */
    public function test_motor_authoritative_with_precomputed_ids_no_db(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->adminUser();
        $mr = $this->row($admin);
        $adminUserId = $admin->id;

        // DB query sayısını ölç: adminIds verilince involvesAdmin() DB'ye GITMEMELI.
        DB::enableQueryLog();
        $result = $mr->motorAuthoritative([$adminUserId]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($result);
        // users tablosuna is_admin sorgusu gitmemeli (involvesAdmin() atlandı).
        $usersQueries = array_filter(
            $queries,
            fn ($q) => str_contains(strtolower($q['query']), 'is_admin'),
        );
        $this->assertCount(0, $usersQueries, 'adminIds verilince involvesAdmin() DB sorgusu atlanmalı');
    }
}
