<?php

namespace Tests\Feature;

use App\Services\GnuBg\GnuBgClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Motor canlı test rotası kapısı (GnuBgClient::motorUrlForUser) + analyze base-override.
 * İzole in-game test: yalnız listedeki kullanıcının bot maçı :8200'e; herkes gnubg'de.
 */
class MotorLiveRouteTest extends TestCase
{
    public function test_route_off_by_default(): void
    {
        config(['gnubg.motor_live_url' => '', 'gnubg.motor_live_user_ids' => '']);
        $this->assertNull(GnuBgClient::motorUrlForUser(42));
    }

    public function test_route_null_when_user_not_listed(): void
    {
        config(['gnubg.motor_live_url' => 'http://127.0.0.1:8200', 'gnubg.motor_live_user_ids' => '7, 9']);
        $this->assertNull(GnuBgClient::motorUrlForUser(42));
    }

    public function test_route_url_when_user_listed(): void
    {
        config(['gnubg.motor_live_url' => 'http://127.0.0.1:8200', 'gnubg.motor_live_user_ids' => '7, 42 ,9']);
        $this->assertSame('http://127.0.0.1:8200', GnuBgClient::motorUrlForUser(42));
    }

    public function test_route_null_for_null_user(): void
    {
        config(['gnubg.motor_live_url' => 'http://127.0.0.1:8200', 'gnubg.motor_live_user_ids' => '42']);
        $this->assertNull(GnuBgClient::motorUrlForUser(null));
    }

    public function test_route_null_when_list_empty_even_if_url_set(): void
    {
        // kaza koruması: url dolu ama liste boş -> KİMSE yönlenmez.
        config(['gnubg.motor_live_url' => 'http://127.0.0.1:8200', 'gnubg.motor_live_user_ids' => '']);
        $this->assertNull(GnuBgClient::motorUrlForUser(42));
    }

    public function test_analyze_base_override_hits_only_that_base(): void
    {
        config(['gnubg.secret' => 'x', 'gnubg.url' => 'http://127.0.0.1:8092']);
        Http::fake([
            'http://127.0.0.1:8200/analyze' => Http::response(['gnubgid' => null, 'result' => ['hint' => []]], 200),
            '*' => Http::response('nope', 500),
        ]);
        $client = app(GnuBgClient::class);
        $res = $client->analyze(['points' => [], 'dice' => [3, 1], 'turn' => 'white'], 'http://127.0.0.1:8200');
        $this->assertIsArray($res);
        Http::assertSent(fn ($r) => str_contains($r->url(), '127.0.0.1:8200/analyze'));
        // gnubg (8092) ASLA çağrılmamalı (override tek base; sessiz failover yok)
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '127.0.0.1:8092'));
    }
}
