<?php

namespace Tests\Feature;

use App\Models\MatchResult;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Task 4: myMatches PR alanları motor_* → motorAuthoritative maçlarda motor değerleri,
 * gnubg değerleri DB'de DEĞİŞMEZ, engine alanı doğru yansır.
 */
class MotorAuthoritativePrTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $suffix = 'a'): User
    {
        $u = User::create([
            'first_name' => 'Admin', 'last_name' => 'U', 'country' => '',
            'nickname' => 'admin_'.$suffix, 'email' => 'admin_'.$suffix.'@example.com',
            'password' => bcrypt('secret'), 'email_verified_at' => now(),
        ]);
        // is_admin is not fillable — write directly to DB (same pattern as prod tinker/migrations)
        \Illuminate\Support\Facades\DB::table('users')->where('id', $u->id)->update(['is_admin' => 1]);

        return $u->fresh();
    }

    private function regular(string $suffix = 'r'): User
    {
        return User::create([
            'first_name' => 'Reg', 'last_name' => 'U', 'country' => '',
            'nickname' => 'reg_'.$suffix, 'email' => 'reg_'.$suffix.'@example.com',
            'password' => bcrypt('secret'), 'email_verified_at' => now(),
            'is_admin' => false,
        ]);
    }

    /**
     * Bayrak=admin, admin kullanıcı, motor_pr dolu maç → liste motor_pr döner, engine='motor'.
     * gnubg_pr DB değeri değişmez (saf gösterim tercihi).
     */
    public function test_my_matches_serves_motor_pr_for_admin_match(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->admin();
        $mr = MatchResult::create([
            'user_id' => $admin->id, 'won' => true,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => 'ADMRM',
        ]);
        // motor_pr fillable değil (güvenlik) → forceFill
        $mr->forceFill([
            'gnubg_pr'         => 4.5,
            'gnubg_checker_pr' => 3.0,
            'gnubg_cube_pr'    => 1.5,
            'motor_pr'         => 2.1,
            'motor_checker_pr' => 1.4,
            'motor_cube_pr'    => 0.7,
        ])->save();
        $origGnubgPr = $mr->gnubg_pr; // 4.5

        Sanctum::actingAs($admin);

        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'ADMRM');

        $this->assertNotNull($row, 'Admin maç listede olmalı');

        // Motor değerleri displayed alanlarına yansımalı
        $this->assertSame(2.1, $row['gnubg_pr'],         'motor_pr → gnubg_pr alanı');
        $this->assertSame(1.4, $row['gnubg_checker_pr'], 'motor_checker_pr → gnubg_checker_pr');
        $this->assertSame(0.7, $row['gnubg_cube_pr'],    'motor_cube_pr → gnubg_cube_pr');
        $this->assertSame('motor', $row['engine'],       'engine=motor');

        // DB değerleri değişmemeli
        $this->assertSame(4.5, (float) $mr->fresh()->gnubg_pr, 'DB gnubg_pr dokunulmaz');
    }

    /**
     * MIN_PR_DECISIONS kapısı: MIN_PR_DECISIONS'tan (10) az kararlı maçta motor PR "—" (null); yeterli kararda gösterilir.
     */
    public function test_motor_pr_hidden_below_min_decisions(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->admin('m');
        foreach (['FEWRM' => 1, 'OKRM' => 12] as $room => $dec) {
            $mr = MatchResult::create([
                'user_id' => $admin->id, 'won' => true,
                'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
                'match_length' => 5, 'match_type' => 'match', 'room_code' => $room,
            ]);
            $mr->forceFill(['gnubg_pr' => 3.0, 'motor_pr' => 0.0, 'motor_pr_decisions' => $dec])->save();
        }

        Sanctum::actingAs($admin);
        $rows = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'));

        $this->assertNull($rows->firstWhere('room_code', 'FEWRM')['gnubg_pr'], '1 karar -> PR yok');
        $this->assertSame(0.0, (float) $rows->firstWhere('room_code', 'OKRM')['gnubg_pr'], '12 karar -> PR gösterilir');
    }

    /**
     * Bayrak=admin, motor_pr NULL bile olsa gnubg_pr'a DÜŞMEMELİ.
     */
    public function test_motor_null_does_not_fall_back_to_gnubg(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->admin('b');
        $mr = MatchResult::create([
            'user_id' => $admin->id, 'won' => true,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => 'NULLRM',
        ]);
        $mr->forceFill(['gnubg_pr' => 3.8, 'motor_pr' => null])->save();

        Sanctum::actingAs($admin);

        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'NULLRM');

        // motor_pr NULL → NULL döner (gnubg 3.8'e DÜŞMEMELİ)
        $this->assertNull($row['gnubg_pr'], 'motor=null iken gnubg fallback yapmamalı');
        $this->assertSame('motor', $row['engine']);
    }

    /**
     * Bayrak=off → gnubg_pr döner, engine='gnubg'. (Regresyon testi)
     */
    public function test_my_matches_unchanged_when_flag_off(): void
    {
        config(['gnubg.motor_authoritative' => 'off']);

        $admin = $this->admin('c');
        $mr = MatchResult::create([
            'user_id' => $admin->id, 'won' => true,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => 'OFFRM',
        ]);
        $mr->forceFill([
            'gnubg_pr' => 5.5,
            'motor_pr' => 1.0,
        ])->save();

        Sanctum::actingAs($admin);

        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'OFFRM');

        $this->assertSame(5.5, (float) $row['gnubg_pr'], 'bayrak off → gnubg_pr');
        $this->assertSame('gnubg', $row['engine'],        'engine=gnubg');
    }

    /**
     * Bayrak=admin ama regular kullanıcının maçı → gnubg_pr, engine='gnubg'.
     */
    public function test_my_matches_non_admin_match_unchanged(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $reg = $this->regular();
        $mr = MatchResult::create([
            'user_id' => $reg->id, 'won' => true,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => 'REGRM',
        ]);
        $mr->forceFill([
            'gnubg_pr' => 6.0,
            'motor_pr' => 1.0,
        ])->save();

        Sanctum::actingAs($reg);

        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'REGRM');

        $this->assertSame(6.0, (float) $row['gnubg_pr'], 'non-admin maç → gnubg_pr');
        $this->assertSame('gnubg', $row['engine'],        'engine=gnubg');
    }

    /**
     * pvb/bot maçı (room_code var, rakip MatchResult SATIRI YOK, motor_opponent_pr dolu)
     * → flag=admin, admin self → displayed opponent PR = motor_opponent_pr (null değil, gnubg_opponent_pr değil).
     */
    public function test_pvb_bot_match_opponent_uses_motor(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->admin('pvb');
        $mr = MatchResult::create([
            'user_id'          => $admin->id,
            'won'              => true,
            'opponent_rating'  => 1500,
            'rating_before'    => 1500,
            'rating_after'     => 1500,
            'delta'            => 0,
            'match_length'     => 5,
            'match_type'       => 'match',
            'room_code'        => 'PVBRM1',  // bot maç: rakip satırı yok
        ]);
        $mr->forceFill([
            'gnubg_pr'               => 3.0,
            'gnubg_opponent_pr'      => 5.5,  // gnubg rakip değeri — motor yolunda KULLANILMAMALI
            'motor_pr'               => 1.8,
            'motor_opponent_pr'      => 4.2,  // motor rakip değeri — BUNU döndürmeli
        ])->save();

        // Rakip MatchResult SATIRI YOK — saf pvb/bot senaryosu
        $this->assertSame(0,
            MatchResult::where('room_code', 'PVBRM1')->where('user_id', '!=', $admin->id)->count(),
            'Bot maç: rakip satırı olmamalı'
        );

        Sanctum::actingAs($admin);

        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'PVBRM1');

        $this->assertNotNull($row, 'Maç listede görünmeli');

        // Self motor_pr
        $this->assertSame(1.8, (float) $row['gnubg_pr'], 'self: motor_pr yansımalı');
        $this->assertSame('motor', $row['engine'],        'engine=motor');

        // Bot rakip: motor_opponent_pr döndürmeli; gnubg_opponent_pr (5.5) DEĞİL, null DEĞİL
        $this->assertNotNull($row['opponent_gnubg_pr'],   'motor_opponent_pr null OLMAMALI');
        $this->assertSame(4.2, (float) $row['opponent_gnubg_pr'], 'motor_opponent_pr → opponent_gnubg_pr');
        $this->assertNotSame(5.5, (float) $row['opponent_gnubg_pr'], 'gnubg_opponent_pr (5.5) dönmemeli');
    }

    /**
     * Rakip satırından çekilen opponent_gnubg_pr da motor_opponent_pr'a yönlendirilmeli
     * (admin maç, bayrak=admin, her iki satır online maç gibi room_code ile eşleşiyor).
     */
    public function test_opponent_pr_also_uses_motor_for_admin_match(): void
    {
        config(['gnubg.motor_authoritative' => 'admin']);

        $admin = $this->admin('d');
        $opp   = $this->regular('opp');

        // Admin'in satırı
        $mine = MatchResult::create([
            'user_id' => $admin->id, 'won' => true,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => 'OPPRM',
        ]);
        $mine->forceFill([
            'gnubg_pr' => 4.0, 'motor_pr' => 2.0,
        ])->save();

        // Rakibin satırı (aynı room)
        $oppRow = MatchResult::create([
            'user_id' => $opp->id, 'won' => false,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => 1500, 'delta' => 0,
            'match_length' => 5, 'match_type' => 'match', 'room_code' => 'OPPRM',
        ]);
        $oppRow->forceFill([
            'gnubg_pr' => 7.0, 'motor_pr' => 3.5,
        ])->save();

        Sanctum::actingAs($admin);

        $row = collect($this->getJson('/api/me/matches')->assertOk()->json('matches'))
            ->firstWhere('room_code', 'OPPRM');

        $this->assertSame(2.0, (float) $row['gnubg_pr'],          'self: motor_pr');
        $this->assertSame(3.5, (float) $row['opponent_gnubg_pr'], 'opp: motor_opponent değil motor_pr (opp satırından)');
        $this->assertSame('motor', $row['engine']);
    }
}
