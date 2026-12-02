<?php

namespace Tests\Feature;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use App\Support\MotorShadow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MotorShadowDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function makeMatchResult(bool $ownerIsAdmin): MatchResult
    {
        $owner = User::factory()->create(['is_admin' => $ownerIsAdmin]);

        return MatchResult::create([
            'user_id' => $owner->id,
            'opponent_user_id' => null,
            'won' => true,
            'opponent_rating' => 1600,
            'rating_before' => 1800,
            'rating_after' => 1850,
            'delta' => 50,
        ]);
    }

    public function test_dispatches_when_shadow_enabled_admin_match(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => true,
            'gnubg.motor_url' => 'http://127.0.0.1:8200',
            'gnubg.motor_shadow_admin_only' => true,
        ]);

        $mr = $this->makeMatchResult(true);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertPushed(MotorShadowPrJob::class, fn ($job) => $job->matchResultId === $mr->id);
    }

    public function test_does_not_dispatch_non_admin_match_when_admin_only(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => true,
            'gnubg.motor_url' => 'http://127.0.0.1:8200',
            'gnubg.motor_shadow_admin_only' => true,
        ]);

        $mr = $this->makeMatchResult(false);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }

    public function test_does_not_dispatch_when_motor_shadow_false(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => false,
            'gnubg.motor_url' => 'http://127.0.0.1:8200',
            'gnubg.motor_shadow_admin_only' => false,
        ]);

        $mr = $this->makeMatchResult(true);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }

    public function test_does_not_dispatch_when_motor_url_empty(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => true,
            'gnubg.motor_url' => '',
            'gnubg.motor_shadow_admin_only' => false,
        ]);

        $mr = $this->makeMatchResult(true);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }

    public function test_dispatches_non_admin_when_admin_only_false(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => true,
            'gnubg.motor_url' => 'http://127.0.0.1:8200',
            'gnubg.motor_shadow_admin_only' => false,
        ]);

        $mr = $this->makeMatchResult(false);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertPushed(MotorShadowPrJob::class, fn ($job) => $job->matchResultId === $mr->id);
    }

    /** Faz-4 gecis: motor_url bos ama motor_heavy_urls dolu -> yine dispatch. */
    public function test_dispatches_with_heavy_pool_only(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => true,
            'gnubg.motor_shadow_admin_only' => false,
            'gnubg.motor_url' => '',
            'gnubg.motor_heavy_urls' => 'http://127.0.0.1:8216',
        ]);

        $mr = $this->makeMatchResult(false);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertPushed(MotorShadowPrJob::class, fn ($job) => $job->matchResultId === $mr->id);
    }

    /** motor_url ve motor_heavy_urls tamamen bos -> dispatch YOK. */
    public function test_no_dispatch_when_all_motor_empty(): void
    {
        Queue::fake();
        config([
            'gnubg.motor_shadow' => true,
            'gnubg.motor_shadow_admin_only' => false,
            'gnubg.motor_url' => '',
            'gnubg.motor_heavy_urls' => '',
            'gnubg.motor_analysis_urls' => '',
        ]);

        $mr = $this->makeMatchResult(false);

        MotorShadow::dispatchIfEnabled($mr->id);

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }
}
