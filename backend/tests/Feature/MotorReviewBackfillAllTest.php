<?php

namespace Tests\Feature;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Task 1: tavla:motor-review-backfill --all
 *
 * --all: admin filtresi YOK, match_type!=ai + room_code dolu + motor_pr IS NULL → dispatch, reviews-bulk kuyruk.
 * --all YOK: mevcut admin-filtreli yol korunur (Faz-4a regresyon).
 */
class MotorReviewBackfillAllTest extends TestCase
{
    use RefreshDatabase;

    private function mr(array $attrs = []): MatchResult
    {
        $owner = User::factory()->create(['is_admin' => $attrs['is_admin'] ?? false]);

        return MatchResult::create(array_merge([
            'user_id'          => $owner->id,
            'won'              => true,
            'opponent_rating'  => 1600,
            'rating_before'    => 1800,
            'rating_after'     => 1850,
            'delta'            => 50,
            'match_type'       => 'online',
            'room_code'        => 'TEST1',
        ], array_diff_key($attrs, ['is_admin' => null])));
    }

    /** --all: regular + admin, ai hariç, motor_pr dolu hariç → 2 dispatch. */
    public function test_all_flag_dispatches_for_non_admin_eligible_missing_motor_pr(): void
    {
        Queue::fake();

        $this->mr(['is_admin' => false, 'room_code' => 'REG01']); // dispatch bekleniyor
        $this->mr(['is_admin' => true,  'room_code' => 'ADM01']); // dispatch bekleniyor
        $this->mr(['is_admin' => false, 'room_code' => 'AI001', 'match_type' => 'ai']); // HAYIR
        // motor_pr dolu → dispatch ETMEZ (fillable değil → forceFill+save ile set)
        $full = $this->mr(['is_admin' => false, 'room_code' => 'FUL01']);
        $full->forceFill(['motor_pr' => 1.5])->save();

        $this->artisan('tavla:motor-review-backfill --all')->assertSuccessful();

        Queue::assertPushed(MotorShadowPrJob::class, 2);
    }

    /** --all: dispatch reviews-bulk kuyruğuna gitmeli, 'reviews'e değil. */
    public function test_all_dispatches_to_bulk_queue_not_live_reviews(): void
    {
        Queue::fake();

        $this->mr(['room_code' => 'BLK01']);

        $this->artisan('tavla:motor-review-backfill --all')->assertSuccessful();

        Queue::assertPushed(MotorShadowPrJob::class, function ($job) {
            return $job->queue === 'reviews-bulk';
        });
    }

    /** --all: room_code NULL → dispatch ETMEZ (uygun değil). */
    public function test_all_skips_matches_without_room_code(): void
    {
        Queue::fake();

        $owner = User::factory()->create(['is_admin' => false]);
        MatchResult::create([
            'user_id'         => $owner->id,
            'won'             => true,
            'opponent_rating' => 1600,
            'rating_before'   => 1800,
            'rating_after'    => 1850,
            'delta'           => 50,
            'match_type'      => 'online',
            'room_code'       => null,
        ]);

        $this->artisan('tavla:motor-review-backfill --all')->assertSuccessful();

        Queue::assertNotPushed(MotorShadowPrJob::class);
    }

    /** --all YOK: yalnızca admin maçları dispatch edilir (Faz-4a regresyon). */
    public function test_without_all_flag_keeps_admin_only(): void
    {
        Queue::fake();

        $this->mr(['is_admin' => false, 'room_code' => 'REG02']); // admin değil → HAYIR
        $this->mr(['is_admin' => true,  'room_code' => 'ADM02']); // admin → EVET

        $this->artisan('tavla:motor-review-backfill')->assertSuccessful();

        // Yalnızca admin maçı dispatch edilir.
        Queue::assertPushed(MotorShadowPrJob::class, 1);
    }

    /** --all + --limit=1: en fazla 1 dispatch. */
    public function test_all_respects_limit(): void
    {
        Queue::fake();

        $this->mr(['room_code' => 'LIM01']);
        $this->mr(['room_code' => 'LIM02']);

        $this->artisan('tavla:motor-review-backfill --all --limit=1')->assertSuccessful();

        Queue::assertPushed(MotorShadowPrJob::class, 1);
    }
}
