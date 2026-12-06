<?php

namespace Tests\Feature;

use App\Jobs\WarmMatchAnalysisJob;
use App\Models\MatchMove;
use App\Models\Room;
use App\Models\User;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

// Maç İÇİ ısıtma: motor-otoriter odada motorun karar önbelleği ısıtılır (maç sonu PR hızlı gelir).
class WarmMotorTest extends TestCase
{
    use RefreshDatabase;

    private function room(bool $admin): void
    {
        $mk = fn ($n) => User::create(['first_name' => $n, 'last_name' => 'T', 'country' => '', 'nickname' => $n,
            'email' => $n.'@e.com', 'password' => bcrypt('secret123')]);
        $a = $mk('wa');
        $a->forceFill(['is_admin' => $admin])->save();
        $b = $mk('wb');
        $room = Room::create([
            'code' => 'WRM1', 'p1_user_id' => $a->id, 'p1_token' => 'a1', 'p1_name' => 'wa',
            'p2_user_id' => $b->id, 'p2_token' => 'a2', 'p2_name' => 'wb',
            'status' => 'playing', 'mode' => 'ranked', 'authoritative' => true, 'target' => 3,
        ]);
        MatchMove::create(['room_id' => $room->id, 'room_code' => 'WRM1', 'game_no' => 1, 'seq' => 1,
            'player' => 'white', 'kind' => 'move', 'dice' => [3, 1], 'notation' => '8/5 6/5']);
    }

    public function test_admin_room_warms_motor_even_when_gnubg_down(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);
        $this->room(true);
        $m = Mockery::mock(GnuBgClient::class);
        $m->shouldReceive('motorHeavyBases')->andReturn(['http://motor:8203']);
        $m->shouldReceive('analyzeHealthy')->andReturn(false);
        $m->shouldReceive('reviewMatch')->once()
            ->with(Mockery::type('string'), 2, null, null, 120, ['http://motor:8203'])->andReturn(['ok' => true]);

        (new WarmMatchAnalysisJob('WRM1'))->handle($m);
    }

    public function test_non_admin_room_does_not_warm_motor(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);
        $this->room(false);
        $m = Mockery::mock(GnuBgClient::class);
        $m->shouldReceive('analyzeHealthy')->andReturn(true);
        $m->shouldNotReceive('motorHeavyBases');
        $m->shouldReceive('reviewMatch')->once()->with(Mockery::type('string'), 2, null, 'WRM1', 120)->andReturn(['ok' => true]);

        (new WarmMatchAnalysisJob('WRM1'))->handle($m);
    }
}
