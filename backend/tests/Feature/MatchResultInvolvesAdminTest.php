<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchResultInvolvesAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_involves_admin_true_when_owner_is_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $nonAdmin = User::factory()->create(['is_admin' => false]);

        $mr = MatchResult::create([
            'user_id' => $admin->id,
            'opponent_user_id' => $nonAdmin->id,
            'won' => true,
            'opponent_rating' => 1600,
            'rating_before' => 1800,
            'rating_after' => 1850,
            'delta' => 50,
        ]);

        $this->assertTrue($mr->involvesAdmin());
    }

    public function test_involves_admin_false_when_both_non_admin(): void
    {
        $user1 = User::factory()->create(['is_admin' => false]);
        $user2 = User::factory()->create(['is_admin' => false]);

        $mr = MatchResult::create([
            'user_id' => $user1->id,
            'opponent_user_id' => $user2->id,
            'won' => true,
            'opponent_rating' => 1600,
            'rating_before' => 1800,
            'rating_after' => 1850,
            'delta' => 50,
        ]);

        $this->assertFalse($mr->involvesAdmin());
    }

    public function test_involves_admin_true_when_owner_admin_opponent_null(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $mr = MatchResult::create([
            'user_id' => $admin->id,
            'opponent_user_id' => null,
            'won' => true,
            'opponent_rating' => 1600,
            'rating_before' => 1800,
            'rating_after' => 1850,
            'delta' => 50,
        ]);

        $this->assertTrue($mr->involvesAdmin());
    }

    public function test_involves_admin_true_when_opponent_is_admin(): void
    {
        $nonAdmin = User::factory()->create(['is_admin' => false]);
        $admin = User::factory()->create(['is_admin' => true]);

        $mr = MatchResult::create([
            'user_id' => $nonAdmin->id,
            'opponent_user_id' => $admin->id,
            'won' => false,
            'opponent_rating' => 1800,
            'rating_before' => 1600,
            'rating_after' => 1550,
            'delta' => -50,
        ]);

        $this->assertTrue($mr->involvesAdmin());
    }

    public function test_involves_admin_false_when_opponent_null_owner_non_admin(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $mr = MatchResult::create([
            'user_id' => $user->id,
            'opponent_user_id' => null,
            'won' => true,
            'opponent_rating' => 1600,
            'rating_before' => 1800,
            'rating_after' => 1850,
            'delta' => 50,
        ]);

        $this->assertFalse($mr->involvesAdmin());
    }
}
