<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BotMoveService;
use App\Support\Backgammon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BotMoveService Faz-6 Task 3: motor_bot off|admin|all — admin-scoped yönlendirme.
 *
 * KRİTİK DEĞIŞMEZ: admin modunda, insanı is_admin=false olan bot maçı ASLA motora gitmez.
 */
class MotorBotAdminScopeTest extends TestCase
{
    use RefreshDatabase;
    private array $moveA = [['from' => 11, 'to' => 8, 'die' => 3], ['from' => 5, 'to' => 4, 'die' => 1]];

    private array $moveB = [['from' => 23, 'to' => 20, 'die' => 3], ['from' => 20, 'to' => 19, 'die' => 1]];

    private function gnubgSteps(array $steps): array
    {
        return array_map(fn ($s) => ['from' => $s['from'], 'to' => $s['to'], 'die' => 0], $steps);
    }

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

    private function fakeBothPools(): void
    {
        Http::fake([
            'validator.test/legal-moves' => Http::response(['moves' => [
                ['steps' => $this->moveA, 'resultKey' => 'A'],
                ['steps' => $this->moveB, 'resultKey' => 'B'],
            ]]),
            '127.0.0.1:8200/analyze' => Http::response(['result' => ['hint' => [
                ['move' => '24/20 20/19', 'steps' => $this->gnubgSteps($this->moveB)],
                ['move' => '13/10 6/5', 'steps' => $this->gnubgSteps($this->moveA)],
            ]]]),
            '127.0.0.1:8092/analyze' => Http::response(['result' => ['hint' => [
                ['move' => '24/20 20/19', 'steps' => $this->gnubgSteps($this->moveB)],
                ['move' => '13/10 6/5', 'steps' => $this->gnubgSteps($this->moveA)],
            ]]]),
        ]);
    }

    // admin mode + human is_admin → motor (8200), gnubg (8092) vurulmaz
    public function test_admin_mode_admin_human_uses_motor(): void
    {
        config()->set('gnubg.motor_bot', 'admin');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->fakeBothPools();

        $this->service()->chooseSteps($this->state(), $this->sm(), 10, $admin->id);

        Http::assertSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
    }

    // admin mode + human NON-admin → gnubg (motor ASLA) [KRİTİK invariant]
    public function test_admin_mode_regular_human_uses_gnubg(): void
    {
        config()->set('gnubg.motor_bot', 'admin');
        $user = User::factory()->create(['is_admin' => false]);
        $this->fakeBothPools();

        $this->service()->chooseSteps($this->state(), $this->sm(), 10, $user->id);

        Http::assertSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
    }

    // all mode → motor (humanId null olsa bile)
    public function test_all_mode_uses_motor_even_without_human(): void
    {
        config()->set('gnubg.motor_bot', 'all');
        $this->fakeBothPools();

        $this->service()->chooseSteps($this->state(), $this->sm(), 10, null);

        Http::assertSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
    }

    // off mode → gnubg (admin human olsa bile)
    public function test_off_mode_uses_gnubg(): void
    {
        config()->set('gnubg.motor_bot', 'off');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->fakeBothPools();

        $this->service()->chooseSteps($this->state(), $this->sm(), 10, $admin->id);

        Http::assertSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
    }

    // admin mode + humanId null (turnuva) → gnubg
    public function test_admin_mode_no_human_uses_gnubg(): void
    {
        config()->set('gnubg.motor_bot', 'admin');
        $this->fakeBothPools();

        $this->service()->chooseSteps($this->state(), $this->sm(), 10, null);

        Http::assertSent(fn ($r) => str_contains($r->url(), '8092/analyze'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '8200/analyze'));
    }
}
