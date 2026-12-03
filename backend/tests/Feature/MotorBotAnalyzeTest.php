<?php

namespace Tests\Feature;

use App\Services\GnuBg\GnuBgClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * GnuBgClient::analyzeBot — motor_bot bayrağı yönlendirme testleri.
 * Faz-6: bot analizi motor-only havuzuna (foreground) yönlendirir; gnubg fallback YOK.
 */
class MotorBotAnalyzeTest extends TestCase
{
    // flag off → gnubg havuzu (analyze() ile aynı yol)
    public function test_flag_off_uses_gnubg_pool(): void
    {
        config()->set('gnubg.motor_bot', false);
        config()->set('gnubg.url', 'http://127.0.0.1:8092');
        config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');
        Http::fake([
            '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [['move' => '8/5 6/5']]]]),
            '127.0.0.1:8200/analyze' => Http::response('motor should not be called', 500),
        ]);
        $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [3, 1]]);
        $this->assertSame('8/5 6/5', $res['result']['hint'][0]['move']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
    }

    // flag on → YALNIZ motor; gnubg HİÇ çağrılmaz
    public function test_flag_on_uses_motor_only_no_gnubg(): void
    {
        config()->set('gnubg.motor_bot', true);
        config()->set('gnubg.url', 'http://127.0.0.1:8092');
        config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');
        config()->set('gnubg.motor_analysis_urls', 'http://127.0.0.1:8204'); // PR havuzu — karışmamalı
        Http::fake([
            '127.0.0.1:8200/analyze' => Http::response(['result' => ['hint' => [['move' => '24/18 13/11']]]]),
            '*' => Http::response('unexpected', 500),
        ]);
        $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [6, 2]]);
        $this->assertSame('24/18 13/11', $res['result']['hint'][0]['move']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8204')); // background havuzu değil
    }

    // flag on + motor down → null (gnubg'ye düşmez)
    public function test_flag_on_motor_down_returns_null_no_gnubg_fallback(): void
    {
        config()->set('gnubg.motor_bot', true);
        config()->set('gnubg.url', 'http://127.0.0.1:8092');
        config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');
        Http::fake([
            '127.0.0.1:8200/analyze' => Http::response('down', 500),
            '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [['move' => 'x']]]]),
        ]);
        $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [1, 1]]);
        $this->assertNull($res);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
    }

    // flag on + motor yapılandırılmamış → null + uyarı
    public function test_flag_on_empty_motor_pool_returns_null_with_warning(): void
    {
        config()->set('gnubg.motor_bot', true);
        config()->set('gnubg.motor_url', '');
        config()->set('gnubg.motor_url_backup', '');
        Log::spy();
        Http::fake(['*' => Http::response('x', 500)]);
        $res = app(GnuBgClient::class)->analyzeBot(['points' => [], 'turn' => 'white', 'dice' => [2, 2]]);
        $this->assertNull($res);
        Http::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains((string) $m, 'bot.motor-no-bases'))->once();
    }
}
