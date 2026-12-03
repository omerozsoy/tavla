<?php

namespace Tests\Feature;

use App\Services\BotMoveService;
use App\Services\BotUnavailableException;
use App\Support\Backgammon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BotMoveService Faz-6: analyzeBot yönlendirme testleri.
 * motor_bot='all'  → yalnız motor foreground havuzu (8200); gnubg (8092) HİÇ çağrılmaz.
 * motor_bot='off'  → mevcut gnubg davranışı (bit-for-bit regresyon).
 */
class BotMoveServiceMotorTest extends TestCase
{
    private array $moveA = [['from' => 11, 'to' => 8, 'die' => 3], ['from' => 5, 'to' => 4, 'die' => 1]];

    private array $moveB = [['from' => 23, 'to' => 20, 'die' => 3], ['from' => 20, 'to' => 19, 'die' => 1]];

    /** gnubg adayı biçimindeki adımlar (die=0). */
    private function gnubgSteps(array $steps): array
    {
        return array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'die' => 0], $steps);
    }

    /** Açılış 3-1: 2 yasal hamle (moveA + moveB) → gnubg çağrısı garantilenir. */
    private function state(): array
    {
        $s = Backgammon::initialState();
        $s['dice'] = [3, 1];
        $s['diceUsed'] = [false, false];

        return $s;
    }

    private function sm(): array
    {
        return ['target' => 1, 'score' => ['white' => 0, 'black' => 0]];
    }

    private function service(): BotMoveService
    {
        config()->set('validator.url', 'http://validator.test');
        config()->set('gnubg.url', 'http://127.0.0.1:8092');
        config()->set('gnubg.motor_url', 'http://127.0.0.1:8200');

        return app(BotMoveService::class);
    }

    /**
     * flag 'all' → bot motor havuzundan (8200) hamle seçer; gnubg (8092) çağrılmaz.
     */
    public function test_flag_on_bot_uses_motor_pool(): void
    {
        config()->set('gnubg.motor_bot', 'all');

        Http::fake([
            'validator.test/legal-moves' => Http::response(['moves' => [
                ['steps' => $this->moveA, 'resultKey' => 'A'],
                ['steps' => $this->moveB, 'resultKey' => 'B'],
            ]]),
            // Motor (8200) hint döndürür: moveB en iyi
            '127.0.0.1:8200/analyze' => Http::response(['result' => ['hint' => [
                ['move' => '24/20 20/19', 'steps' => $this->gnubgSteps($this->moveB)],
                ['move' => '13/10 6/5', 'steps' => $this->gnubgSteps($this->moveA)],
            ]]]),
            // gnubg (8092) çağrılmamalı
            '127.0.0.1:8092/analyze' => Http::response('gnubg-must-not-be-called', 500),
        ]);

        $svc = $this->service();
        try {
            $chosen = $svc->chooseSteps($this->state(), $this->sm(), 10);
            fwrite(STDERR, "\n##DBG chosen=".json_encode($chosen)."##\n");
        } catch (\Throwable $e) {
            fwrite(STDERR, "\n##DBG ex=".get_class($e).':'.$e->getMessage()."##\n");
        }
        $rec = \Illuminate\Support\Facades\Http::recorded();
        fwrite(STDERR, "\n##DBG2 reqcount=".count($rec)." ".json_encode(array_map(
            fn ($p) => [$p[0]->url(), $p[1] ? $p[1]->status() : null, substr((string) ($p[1] ? $p[1]->body() : ''), 0, 60)],
            $rec
        ))."##\n");
        $chosen = $svc->chooseSteps($this->state(), $this->sm(), 10);

        // Motor hint'ini kullandı: moveB seçildi (ilk hint)
        $this->assertSame($this->moveB, $chosen);

        // Motor çağrıldı, gnubg çağrılmadı
        Http::assertSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
    }

    /**
     * flag 'all' + motor down → BotUnavailableException; gnubg'ye düşmez.
     */
    public function test_flag_on_motor_down_throws_bot_unavailable(): void
    {
        config()->set('gnubg.motor_bot', 'all');

        Http::fake([
            'validator.test/legal-moves' => Http::response(['moves' => [
                ['steps' => $this->moveA, 'resultKey' => 'A'],
                ['steps' => $this->moveB, 'resultKey' => 'B'],
            ]]),
            '127.0.0.1:8200/analyze' => Http::response('motor-down', 500),
            // gnubg ayakta ama çağrılmamalı
            '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [
                ['move' => '24/20 20/19', 'steps' => $this->gnubgSteps($this->moveB)],
            ]]]),
        ]);

        try {
            $this->service()->chooseSteps($this->state(), $this->sm(), 10);
            $this->fail('BotUnavailableException beklendi');
        } catch (BotUnavailableException) {
            Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        }
    }

    /**
     * flag 'off' → mevcut gnubg davranışı korunur (8092 çağrılır, motor çağrılmaz).
     */
    public function test_flag_off_bot_uses_gnubg(): void
    {
        config()->set('gnubg.motor_bot', 'off');

        Http::fake([
            'validator.test/legal-moves' => Http::response(['moves' => [
                ['steps' => $this->moveA, 'resultKey' => 'A'],
                ['steps' => $this->moveB, 'resultKey' => 'B'],
            ]]),
            '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [
                ['move' => '24/20 20/19', 'steps' => $this->gnubgSteps($this->moveB)],
                ['move' => '13/10 6/5', 'steps' => $this->gnubgSteps($this->moveA)],
            ]]]),
            '127.0.0.1:8200/analyze' => Http::response('motor-must-not-be-called', 500),
        ]);

        $chosen = $this->service()->chooseSteps($this->state(), $this->sm(), 10);

        $this->assertSame($this->moveB, $chosen);

        Http::assertSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
    }
}
