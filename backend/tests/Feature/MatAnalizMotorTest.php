<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Mat Analiz: motor otoriter=admin -> admin TAMAMEN yeni motordan (gnubg'ye hiç gitmez); diğerleri gnubg. */
class MatAnalizMotorTest extends TestCase
{
    use RefreshDatabase;

    private const MAT = "3 point match\n\n Game 1\n White : 0   Black : 0\n  1) 31: 8/5 6/5   42: 8/4 6/4\n";

    private function user(bool $admin): User
    {
        $u = User::factory()->create();
        $u->forceFill(['plan' => 'premium', 'plan_until' => now()->addMonth(), 'is_admin' => $admin])->save();

        return $u;
    }

    private function fake(): void
    {
        config(['gnubg.motor_authoritative' => 'admin', 'gnubg.motor_url' => 'http://motor.test', 'gnubg.motor_heavy_urls' => '']);
        $log = [
            ['player' => 'white', 'cands' => [['equity' => 0.1], ['equity' => -0.3]], 'loss' => 0.1],
            ['player' => 'black', 'cands' => [['equity' => 0.1], ['equity' => -0.3]], 'loss' => 0.0],
        ];
        Http::fake([
            'http://motor.test/reviewmatch' => Http::response(['ok' => true, 'matchLength' => 3, 'names' => ['W', 'B'], 'log' => $log]),
            'http://motor.test/matchluck' => Http::response(['luck' => ['p0' => ['mwc_total' => 1.0, 'emg_total' => 0.1], 'p1' => ['mwc_total' => -1.0, 'emg_total' => -0.1]]]),
            '*' => Http::response(['ok' => true, 'log' => []]),
        ]);
    }

    public function test_admin_mat_analiz_uses_only_motor(): void
    {
        $this->fake();
        $this->actingAs($this->user(true), 'sanctum')
            ->postJson('/api/review-mat', ['mat' => self::MAT])
            ->assertOk()
            ->assertJsonPath('snowie.p0.pr', 50)   // 0.1/1*500, motor log'undan
            ->assertJsonPath('snowie.p1.pr', 0)
            ->assertJsonPath('luck.p0.mwc', 1);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'http://motor.test/'));
        Http::assertNotSent(fn ($r) => ! str_starts_with($r->url(), 'http://motor.test/'));
    }

    public function test_non_admin_stays_on_gnubg(): void
    {
        $this->fake();
        $this->actingAs($this->user(false), 'sanctum')->postJson('/api/review-mat', ['mat' => self::MAT]);
        Http::assertNotSent(fn ($r) => str_starts_with($r->url(), 'http://motor.test/'));
    }
}
