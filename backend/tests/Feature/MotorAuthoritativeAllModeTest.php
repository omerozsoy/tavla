<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Faz-4b Task 1: motorAuthoritative() 'all' modu (herkes).
 *
 * config('gnubg.motor_authoritative')==='all' → HER maç otoriter (involvesAdmin'siz).
 * 'admin'/'off' davranışı DEĞİŞMEZ (Faz-4a regresyonu yok). MOTOR-ONLY fallback yok 'all'da da.
 */
class MotorAuthoritativeAllModeTest extends TestCase
{
    use RefreshDatabase;

    private function normalUser(): User
    {
        return User::factory()->create(['is_admin' => false]);
    }

    private function row(User $user, ?string $motorReview = null, ?string $gnubgReview = null): MatchResult
    {
        $mr = MatchResult::create([
            'user_id'         => $user->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1510,
            'delta'           => 10,
        ]);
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

    /** 'all' → admin OLMAYAN maçta bile motorAuthoritative true. */
    public function test_all_mode_true_for_non_admin_match(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);
        $mr = $this->row($this->normalUser());
        $this->assertTrue($mr->motorAuthoritative());
    }

    /** 'all' erken-return → involvesAdmin() DB çağrısı YOK; adminIds=[] bile true. */
    public function test_all_mode_true_without_db_when_adminids_passed(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);
        $mr = $this->row($this->normalUser());

        DB::enableQueryLog();
        $result = $mr->motorAuthoritative([]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertTrue($result);
        $usersQueries = array_filter($queries, fn ($q) => str_contains(strtolower($q['query']), 'is_admin'));
        $this->assertCount(0, $usersQueries, "'all' modda involvesAdmin() DB sorgusu atlanmalı");
    }

    /** 'all' + non-admin maç + motor_review geçerli → motor döner. */
    public function test_all_mode_authoritative_review_is_motor_for_non_admin(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);
        $motorData = ['ok' => true, 'log' => [['x' => 1]], 'matchLength' => 1];
        $mr = $this->row($this->normalUser(), motorReview: json_encode($motorData));

        $r = $mr->authoritativeReview();
        $this->assertSame('motor', $r['engine']);
        $this->assertTrue($r['ok']);
    }

    /** 'all' + motor_review NULL → motor-missing, gnubg'ye DÜŞMEZ (motor-only). */
    public function test_all_mode_motor_missing_no_fallback(): void
    {
        config(['gnubg.motor_authoritative' => 'all']);
        $fakeGnubg = json_encode(['ok' => true, 'matchLength' => 1, 'decisions' => [], 'log' => []]);
        $mr = $this->row($this->normalUser(), gnubgReview: $fakeGnubg); // motorReview=null

        $r = $mr->authoritativeReview();
        $this->assertSame('motor', $r['engine']); // gnubg'ye DÜŞMEDI
        $this->assertFalse($r['ok']);
    }

    /** 'off' → false; 'admin' → involvesAdmin (Faz-4a davranışı korunur). */
    public function test_off_and_admin_modes_unchanged(): void
    {
        $mr = $this->row($this->normalUser());

        config(['gnubg.motor_authoritative' => 'off']);
        $this->assertFalse($mr->motorAuthoritative());

        config(['gnubg.motor_authoritative' => 'admin']);
        // non-admin maç → admin modda false (involvesAdmin false).
        $this->assertFalse($mr->motorAuthoritative());
        $this->assertSame($mr->involvesAdmin(), $mr->motorAuthoritative());
    }
}
