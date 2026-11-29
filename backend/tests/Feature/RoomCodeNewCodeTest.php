<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Benzersiz 6-haneli sayisal kod: rooms.code VE match_results.room_code'a karsi benzersiz. */
class RoomCodeNewCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_newcode_is_six_digits(): void
    {
        $this->assertMatchesRegularExpression('/^\d{6}$/', Room::newCode());
    }

    public function test_newcode_avoids_existing_rooms_and_match_results(): void
    {
        $u = User::create([
            'first_name' => 'A', 'last_name' => 'T', 'country' => '',
            'nickname' => 'na', 'email' => 'na@e.com', 'password' => bcrypt('secret123'),
        ]);
        Room::create([
            'code' => Room::newCode(), 'p1_token' => 't', 'p1_name' => 'A',
            'status' => 'finished', 'version' => 0,
        ]);
        MatchResult::create([
            'user_id' => $u->id, 'won' => true, 'opponent_rating' => 1500,
            'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => Room::newCode(),
        ]);

        $roomCodes = Room::pluck('code')->all();
        $mrCodes = MatchResult::pluck('room_code')->all();

        $code = Room::newCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertNotContains($code, $roomCodes);
        $this->assertNotContains($code, $mrCodes);
    }
}
