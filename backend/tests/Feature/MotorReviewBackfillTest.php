<?php

namespace Tests\Feature;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Task 5: tavla:motor-review-backfill
 * Admin + motor_review IS NULL maçları için MotorShadowPrJob dispatch eder.
 */
class MotorReviewBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function makeMatch(bool $ownerIsAdmin, ?string $motorReview = null): MatchResult
    {
        $user = User::factory()->create(['is_admin' => $ownerIsAdmin]);

        $mr = MatchResult::create([
            'user_id'         => $user->id,
            'won'             => true,
            'opponent_rating' => 1500,
            'rating_before'   => 1500,
            'rating_after'    => 1516,
            'delta'           => 16,
        ]);

        if ($motorReview !== null) {
            DB::table('match_results')->where('id', $mr->id)
                ->update(['motor_review' => $motorReview]);
        }

        return $mr->fresh();
    }

    public function test_backfill_dispatches_only_admin_missing_review(): void
    {
        Queue::fake();

        $adminNull    = $this->makeMatch(true,  null);       // A: dispatch edilmeli
        $adminFilled  = $this->makeMatch(true,  '{"ok":1}'); // B: motor_review dolu -> ETMEZ
        $nonAdminNull = $this->makeMatch(false, null);        // C: admin değil -> ETMEZ

        $this->artisan('tavla:motor-review-backfill')->assertExitCode(0);

        Queue::assertPushed(MotorShadowPrJob::class, 1);
        Queue::assertPushed(
            MotorShadowPrJob::class,
            fn ($job) => $job->matchResultId === $adminNull->id,
        );
    }

    public function test_backfill_does_not_dispatch_non_admin(): void
    {
        Queue::fake();

        $this->makeMatch(false, null);

        $this->artisan('tavla:motor-review-backfill')->assertExitCode(0);

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }

    public function test_backfill_does_not_dispatch_already_reviewed(): void
    {
        Queue::fake();

        $this->makeMatch(true, '{"ok":1}');

        $this->artisan('tavla:motor-review-backfill')->assertExitCode(0);

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }

    public function test_backfill_limit_caps_dispatched_count(): void
    {
        Queue::fake();

        // 3 admin maçı, motor_review null
        $this->makeMatch(true, null);
        $this->makeMatch(true, null);
        $this->makeMatch(true, null);

        $this->artisan('tavla:motor-review-backfill', ['--limit' => 2])->assertExitCode(0);

        Queue::assertPushed(MotorShadowPrJob::class, 2);
    }

    public function test_backfill_opponent_admin_also_dispatches(): void
    {
        Queue::fake();

        $admin    = User::factory()->create(['is_admin' => true]);
        $nonAdmin = User::factory()->create(['is_admin' => false]);

        // opponent_user_id admin -> dispatch edilmeli
        $mr = MatchResult::create([
            'user_id'              => $nonAdmin->id,
            'opponent_user_id'     => $admin->id,
            'won'                  => true,
            'opponent_rating'      => 1500,
            'rating_before'        => 1500,
            'rating_after'         => 1516,
            'delta'                => 16,
        ]);

        $this->artisan('tavla:motor-review-backfill')->assertExitCode(0);

        Queue::assertPushed(MotorShadowPrJob::class, fn ($job) => $job->matchResultId === $mr->id);
    }
}
