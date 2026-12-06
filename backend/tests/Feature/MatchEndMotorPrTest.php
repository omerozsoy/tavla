<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeMatchLuckJob;
use App\Models\MatchResult;
use App\Models\User;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

// Maç sonu ekranı: motor-otoriter maçta TEK PR kaynağı motor_* (gnubg beklenmez), şans da motordan.
class MatchEndMotorPrTest extends TestCase
{
    use RefreshDatabase;

    private function row(): MatchResult
    {
        $u = User::create([
            'first_name' => 'a', 'last_name' => 'T', 'country' => '', 'nickname' => 'adm',
            'email' => 'adm@e.com', 'password' => bcrypt('secret123'),
        ]);
        $u->forceFill(['is_admin' => true])->save();

        return MatchResult::create([
            'user_id' => $u->id, 'won' => false, 'opponent_rating' => 1500, 'rating_before' => 1500,
            'rating_after' => 1500, 'delta' => 0, 'match_length' => 1,
            'log' => json_encode(['hc' => 'white', 'log' => [
                ['player' => 'white', 'notation' => '8/5 6/5', 'dice' => [3, 1], 'seq' => 0],
                ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 1],
            ]]),
        ]);
    }

    public function test_motor_authoritative_returns_motor_pr_without_waiting_gnubg(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);
        $r = $this->row();
        MatchResult::where('id', $r->id)->update([
            'motor_pr' => 7.97, 'motor_checker_pr' => 7.97, 'motor_cube_pr' => 0,
            'motor_opponent_pr' => 0.0, 'motor_pr_at' => now(),
        ]); // gnubg_pr NULL (henüz gelmedi)

        Sanctum::actingAs(User::find($r->user_id));
        $this->getJson('/api/me/match-pr-tavlatv/'.$r->id)
            ->assertOk()
            ->assertJson(['ready' => true, 'settled' => true, 'pr' => 7.97, 'opponent_pr' => 0.0]);
    }

    public function test_non_motor_match_still_uses_gnubg(): void
    {
        config(['gnubg.motor_authoritative' => 'off']);
        $r = $this->row();
        MatchResult::where('id', $r->id)->update(['motor_pr' => 7.97, 'motor_pr_at' => now()]);

        Sanctum::actingAs(User::find($r->user_id));
        $this->getJson('/api/me/match-pr-tavlatv/'.$r->id)->assertOk()->assertJson(['ready' => false, 'pr' => null]);
    }

    public function test_luck_job_uses_motor_bases_for_motor_authoritative_match(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);
        $r = $this->row();
        $mock = Mockery::mock(GnuBgClient::class);
        $mock->shouldReceive('motorHeavyBases')->andReturn(['http://motor:8203']);
        $mock->shouldReceive('matchluck')->once()
            ->with(Mockery::type('string'), false, ['http://motor:8203'])
            ->andReturn(['luck' => ['p0' => ['mwc_total' => 5.0, 'emg_total' => 0.1], 'p1' => ['mwc_total' => -5.0, 'emg_total' => -0.1]]]);

        (new AnalyzeMatchLuckJob($r->id))->handle($mock);

        $this->assertEqualsWithDelta(5.0, (float) $r->refresh()->luck_mwc, 1e-6);
    }
}
