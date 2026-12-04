<?php

namespace Tests\Feature;

use App\Models\MatchMove;
use App\Models\MatchResult;
use App\Models\Room;
use App\Models\User;
use App\Models\UserAchievement;
use App\Models\UserStat;
use App\Services\Achievements\AchievementService;
use App\Services\Achievements\MatchContext;
use App\Services\Achievements\StatsUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Basarim (achievement) motoru — uctan uca: threshold/event unlock, idempotency,
 * coin odul tekrarsizligi, settle entegrasyonu, featured API, katalog API, backfill.
 */
class AchievementTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $nick = 'p1', array $attrs = []): User
    {
        $u = User::create([
            'first_name' => $nick, 'last_name' => 'T', 'country' => '',
            'nickname' => $nick, 'email' => $nick.'@example.com',
            'password' => bcrypt('secret123'),
        ]);
        // wins/games_played/coins/rating fillable DEGIL -> forceFill (gercek akista da dogrudan atanir).
        if ($attrs) {
            $u->forceFill($attrs)->save();
        }

        return $u;
    }

    private function mr(User $u, bool $won, ?int $length = 7, int $daysAgo = 0): MatchResult
    {
        $mr = MatchResult::create([
            'user_id' => $u->id, 'won' => $won,
            'opponent_rating' => 1500, 'rating_before' => 1500, 'rating_after' => $won ? 1516 : 1484,
            'delta' => $won ? 16 : -16, 'match_length' => $length, 'match_type' => 'match',
        ]);
        if ($daysAgo > 0) {
            $mr->created_at = now()->subDays($daysAgo);
            $mr->saveQuietly();
        }

        return $mr;
    }

    // ==================== THRESHOLD ====================
    public function test_threshold_unlock_and_idempotent(): void
    {
        $u = $this->makeUser('t', ['wins' => 100, 'losses' => 5, 'games_played' => 105]);
        $svc = app(AchievementService::class);

        $new = $svc->evaluate($u);
        $slugs = array_column($new, 'slug');

        // 100 galibiyet -> wins_1(1),wins_2(10),wins_3(50),wins_4(100)
        $this->assertContains('wins_1', $slugs);
        $this->assertContains('wins_4', $slugs);
        // 105 mac -> match_1(10),match_2(50),match_3(100) ; match_4(500) HAYIR
        $this->assertContains('match_3', $slugs);
        $this->assertNotContains('match_4', $slugs);

        $countAfterFirst = UserAchievement::where('user_id', $u->id)->count();
        // Ikinci degerlendirme -> yeni unlock YOK (idempotent)
        $this->assertCount(0, $svc->evaluate($u->fresh()));
        $this->assertSame($countAfterFirst, UserAchievement::where('user_id', $u->id)->count());
    }

    public function test_coin_reward_awarded_once(): void
    {
        $u = $this->makeUser('c', ['coins' => 1000]);
        $svc = app(AchievementService::class);

        // Odul miktarini CONFIG'ten turet (tier-tabanli rescale'e dayanikli). coin_1 = bronze.
        $coin1 = collect(config('achievements.list'))->firstWhere('slug', 'coin_1');
        $reward = (int) $coin1['reward_coin'];
        $this->assertGreaterThan(0, $reward); // odul tanimli olmali

        $svc->evaluate($u); // coin_1 (1000 coin esigi) -> +reward coin
        $u->refresh();
        $this->assertSame(1000 + $reward, (int) $u->coins);
        $this->assertSame(1, UserAchievement::where('user_id', $u->id)->where('achievement_slug', 'coin_1')->count());

        // Tekrar: coin_1 sahipli, coin_2 (5000) henuz degil -> coin DEGISMEZ (odul bir kez).
        $svc->evaluate($u->fresh());
        $this->assertSame(1000 + $reward, (int) $u->fresh()->coins);
    }

    // ==================== EVENT ====================
    public function test_event_unlock_via_context(): void
    {
        $u = $this->makeUser('e');
        $ctx = (new MatchContext)->set('flag_first_66')->set('flag_win_high_luck');

        $new = app(AchievementService::class)->evaluate($u, $ctx);
        $slugs = array_column($new, 'slug');
        $this->assertContains('dice_first_66', $slugs);
        $this->assertContains('dice_win_high_luck', $slugs);
        // Bayragi olmayan event acilmamali
        $this->assertNotContains('dice_first_22', $slugs);
    }

    public function test_unlock_is_idempotent_at_db_level(): void
    {
        $u = $this->makeUser('i');
        $def = ['slug' => 'wins_1', 'name' => 'x', 'desc' => 'x', 'icon' => 'trophy', 'tier' => 'bronze', 'reward_coin' => 100];
        $svc = app(AchievementService::class);
        $this->assertTrue($svc->unlock($u, $def));
        $this->assertFalse($svc->unlock($u, $def)); // ikinci kez -> false
        $this->assertSame(1, UserAchievement::where('user_id', $u->id)->where('achievement_slug', 'wins_1')->count());
    }

    // ==================== SETTLE ENTEGRASYONU ====================
    public function test_report_rating_unlocks_and_returns_achievements(): void
    {
        $u = $this->makeUser('s');
        $opp = $this->makeUser('s-opp');
        Room::create([
            'code' => 'ACHR1', 'p1_user_id' => $u->id, 'p1_token' => 'a1', 'p1_name' => $u->nickname,
            'p2_user_id' => $opp->id, 'p2_token' => 'a2', 'p2_name' => $opp->nickname,
            'status' => 'finished', 'mode' => 'ranked', 'authoritative' => true, 'target' => 1,
            'server_match' => ['target' => 1, 'score' => ['white' => 1, 'black' => 0], 'done' => true, 'winner' => 'white'],
        ]);
        Sanctum::actingAs($u);

        $res = $this->postJson('/api/rating/report', [
            'won' => true, 'opponent_rating' => 1500, 'match_length' => 7, 'ranked' => true, 'room_code' => 'ACHR1',
        ]);
        $res->assertOk();
        $slugs = array_column($res->json('achievements'), 'slug');
        // Ilk galibiyet + ilk rutbe yukselisi (delta>0)
        $this->assertContains('wins_1', $slugs);
        $this->assertContains('rating_firstup', $slugs);

        $this->assertSame(1, (int) $u->fresh()->wins);
        $this->assertTrue(UserAchievement::where('user_id', $u->id)->where('achievement_slug', 'wins_1')->exists());
        // Sayac satiri kuruldu (seri = 1)
        $this->assertSame(1, (int) UserStat::forUser($u->id)->best_win_streak);
    }

    // Zar başarıları sunucu match_moves'tan (ödül akışı client log'u siler): yalnız KENDİ zarı sayılır.
    public function test_dice_achievements_from_server_match_moves(): void
    {
        $u = $this->makeUser('dz');
        $opp = $this->makeUser('dz-opp');
        $room = Room::create([
            'code' => 'ACHD1', 'p1_user_id' => $u->id, 'p1_token' => 'a1', 'p1_name' => $u->nickname,
            'p2_user_id' => $opp->id, 'p2_token' => 'a2', 'p2_name' => $opp->nickname,
            'status' => 'finished', 'mode' => 'ranked', 'authoritative' => true, 'target' => 1,
            'server_match' => ['target' => 1, 'score' => ['white' => 1, 'black' => 0], 'done' => true, 'winner' => 'white'],
        ]);
        $seq = 0;
        foreach ([['white', [6, 6]], ['white', [3, 1]], ['black', [2, 2]], ['black', [5, 5]]] as [$p, $d]) {
            MatchMove::create(['room_id' => $room->id, 'room_code' => 'ACHD1', 'seq' => ++$seq,
                'player' => $p, 'kind' => 'move', 'dice' => $d]);
        }
        Sanctum::actingAs($u);
        $this->postJson('/api/rating/report', [
            'won' => true, 'opponent_rating' => 1500, 'match_length' => 7, 'ranked' => true, 'room_code' => 'ACHD1',
        ])->assertOk();

        $this->assertSame(1, (int) UserStat::forUser($u->id)->total_doubles);
        $has = fn ($s) => UserAchievement::where('user_id', $u->id)->where('achievement_slug', $s)->exists();
        $this->assertTrue($has('dice_first_66'));
        $this->assertFalse($has('dice_first_22')); // 2-2'yi rakip attı
    }

    // Mars / 6'lı kapı / kapalı ev / küp-al-kazan: sunucu match_moves'tan (rapor anında).
    public function test_board_and_gammon_achievements_from_server_match_moves(): void
    {
        $u = $this->makeUser('bd');
        $opp = $this->makeUser('bd-opp');
        $room = Room::create([
            'code' => 'ACHB1', 'p1_user_id' => $u->id, 'p1_token' => 'a1', 'p1_name' => $u->nickname,
            'p2_user_id' => $opp->id, 'p2_token' => 'a2', 'p2_name' => $opp->nickname,
            'status' => 'finished', 'mode' => 'ranked', 'authoritative' => true, 'target' => 3,
            'server_match' => ['target' => 3, 'score' => ['white' => 3, 'black' => 0], 'done' => true, 'winner' => 'white'],
        ]);
        // Beyaz (p1): 0..5 kapalı (6'lı kapı + kapalı ev), siyah barda.
        $pts = array_fill(0, 24, 0);
        for ($i = 0; $i < 6; $i++) {
            $pts[$i] = 2;
        }
        $pts[20] = -5;
        $pos = ['points' => $pts, 'bar' => ['white' => 0, 'black' => 1], 'off' => ['white' => 0, 'black' => 0]];
        $mk = fn ($a) => MatchMove::create(array_merge(['room_id' => $room->id, 'room_code' => 'ACHB1'], $a));
        $mk(['seq' => 1, 'player' => 'black', 'kind' => 'double', 'pos' => $pos]);
        $mk(['seq' => 1, 'player' => 'white', 'kind' => 'take', 'pos' => $pos]);
        $mk(['seq' => 2, 'player' => 'white', 'kind' => 'move', 'dice' => [3, 1], 'pos' => $pos]);
        $mk(['seq' => 3, 'player' => 'white', 'kind' => 'end', 'winner' => 'white', 'points' => 4, 'cube_value' => 2]);
        Sanctum::actingAs($u);
        $this->postJson('/api/rating/report', [
            'won' => true, 'opponent_rating' => 1500, 'match_length' => 3, 'ranked' => true, 'room_code' => 'ACHB1',
        ])->assertOk();

        $this->assertSame(1, (int) UserStat::forUser($u->id)->total_gammons);
        $has = fn ($s) => UserAchievement::where('user_id', $u->id)->where('achievement_slug', $s)->exists();
        foreach (['gammon_1', 'tavla_prime6', 'tavla_closeout', 'cube_take_win'] as $s) {
            $this->assertTrue($has($s), $s);
        }
        $this->assertFalse($has('backgammon_1'));
    }

    // Terk/timeout ile biten maçın SON oyunundaki (pozisyon değeriyle yazılan) mars sayılmaz; önceki oyunlar sayılır.
    public function test_forfeit_final_game_gammon_not_counted(): void
    {
        $u = $this->makeUser('ff');
        $opp = $this->makeUser('ff-opp');
        $room = Room::create([
            'code' => 'ACHF1', 'p1_user_id' => $u->id, 'p1_token' => 'a1', 'p1_name' => $u->nickname,
            'p2_user_id' => $opp->id, 'p2_token' => 'a2', 'p2_name' => $opp->nickname,
            'status' => 'finished', 'mode' => 'ranked', 'authoritative' => true, 'target' => 5,
            'server_match' => ['target' => 5, 'score' => ['white' => 5, 'black' => 0], 'done' => true, 'winner' => 'white'],
        ]);
        $room->forceFill(['end_reason' => 'ABANDON'])->save();
        $mk = fn ($a) => MatchMove::create(array_merge(['room_id' => $room->id, 'room_code' => 'ACHF1', 'player' => 'white'], $a));
        $mk(['game_no' => 1, 'seq' => 1, 'kind' => 'end', 'winner' => 'white', 'points' => 2, 'cube_value' => 1]); // oynanarak mars
        $mk(['game_no' => 2, 'seq' => 1, 'kind' => 'end', 'winner' => 'white', 'points' => 3, 'cube_value' => 1]); // terk -> katmerli yazıldı
        Sanctum::actingAs($u);
        $this->postJson('/api/rating/report', [
            'won' => true, 'opponent_rating' => 1500, 'match_length' => 5, 'ranked' => true, 'room_code' => 'ACHF1',
        ])->assertOk();

        $stat = UserStat::forUser($u->id);
        $this->assertSame(1, (int) $stat->total_gammons);
        $this->assertSame(0, (int) $stat->total_backgammons);
        $this->assertFalse(UserAchievement::where('user_id', $u->id)->where('achievement_slug', 'tavla_katmerli_win')->exists());
    }

    // Analiz-sonrası (PR job): gnubg karar kayıpları/kazanma %/şans/PR -> rozetler; maç başına tek kez.
    public function test_apply_analysis_unlocks_skill_cube_luck_and_is_idempotent(): void
    {
        $u = $this->makeUser('an');
        $mr = $this->mr($u, true, 5);
        $mr->forceFill(['rated' => true, 'luck_emg' => -7.0])->save();

        $chk = ['perDecision' => []];
        for ($i = 1; $i <= 20; $i++) {
            $chk['perDecision'][] = ['loss' => 0.0, 'counts' => true, 'forced' => false, 'logIndex' => $i, 'winProb' => $i === 2 ? 1.5 : 60.0];
        }
        $cube = ['perDecision' => [['chosen' => 'take', 'loss' => 0.0, 'counts' => true, 'logIndex' => 1]]];

        $updater = app(StatsUpdater::class);
        $ctx = $updater->applyAnalysis($mr, $chk, $cube, 1.0);
        foreach (['flag_bestmove20', 'flag_correct_take', 'flag_hard_take', 'flag_low_pr', 'flag_elite_pr',
            'flag_perfect_game', 'flag_win_low_luck', 'flag_anka', 'flag_comeback', 'flag_tavla_god'] as $f) {
            $this->assertTrue($ctx->has($f), $f);
        }
        $stat = UserStat::forUser($u->id);
        $this->assertSame(1, (int) $stat->analysis_count);
        $this->assertSame(1, (int) $stat->clean_matches);
        $this->assertSame(1, (int) $stat->correct_cube_decisions);

        $this->assertNull($updater->applyAnalysis($mr, $chk, $cube, 1.0)); // ikinci kez sayılmaz
        $this->assertSame(1, (int) UserStat::forUser($u->id)->analysis_count);

        $slugs = array_column(app(AchievementService::class)->evaluate($u->fresh(), $ctx), 'slug');
        foreach (['analysis_1', 'clean_1', 'skill_kartal', 'cube_hard_take', 'skill_cerrah', 'hidden_anka', 'hidden_god'] as $s) {
            $this->assertContains($s, $slugs);
        }
    }

    // ==================== FEATURED ====================
    public function test_featured_accepts_only_owned_max_three(): void
    {
        $u = $this->makeUser('f');
        foreach (['wins_1', 'wins_2', 'match_1', 'coin_1'] as $s) {
            UserAchievement::create(['user_id' => $u->id, 'achievement_slug' => $s, 'unlocked_at' => now()]);
        }
        Sanctum::actingAs($u);

        // 4 istenen + 1 sahip-olmayan -> yalniz sahip olunanlardan ilk 3
        $res = $this->postJson('/api/me/achievements/featured', [
            'slugs' => ['wins_1', 'wins_2', 'match_1', 'coin_1', 'hidden_42'],
        ]);
        $res->assertOk();
        $feat = $res->json('featured');
        $this->assertCount(3, $feat);
        $this->assertNotContains('hidden_42', array_column($feat, 'slug'));
        $this->assertCount(3, $u->fresh()->featured_badges);
    }

    // ==================== KATALOG API ====================
    public function test_catalog_api_shape(): void
    {
        $u = $this->makeUser('k', ['wins' => 50, 'games_played' => 50]);
        app(AchievementService::class)->evaluate($u);
        Sanctum::actingAs($u->fresh());

        $res = $this->getJson('/api/me/achievements');
        $res->assertOk()
            ->assertJsonPath('total', count(config('achievements.list')))
            ->assertJsonStructure(['total', 'unlockedCount', 'featured', 'items' => [['slug', 'name', 'unlocked', 'progress', 'target', 'progressPct', 'rarity', 'rarityPct']]]);
        $this->assertGreaterThanOrEqual(100, $res->json('total'));
        // wins_4 (100) henuz kilitli ama progress 50/100
        $item = collect($res->json('items'))->firstWhere('slug', 'wins_4');
        $this->assertFalse($item['unlocked']);
        $this->assertSame(50, $item['progress']);
        $this->assertSame(100, $item['target']);
        $this->assertSame(50, $item['progressPct']);
    }

    // ==================== BACKFILL ====================
    public function test_backfill_grants_silently_and_idempotent(): void
    {
        // 10 galibiyetli gecmis (users sayaclari + match_results)
        $u = $this->makeUser('b', ['wins' => 10, 'games_played' => 10, 'coins' => 500]);
        for ($i = 0; $i < 10; $i++) {
            $this->mr($u, true, 7, 30 - $i); // kronolojik
        }

        $this->artisan('achievements:backfill')->assertSuccessful();

        $owned = UserAchievement::where('user_id', $u->id)->pluck('achievement_slug')->all();
        $this->assertContains('wins_2', $owned);   // 10 galibiyet
        $this->assertContains('match_1', $owned);  // 10 mac
        $this->assertContains('streak_3', $owned); // 10 galibiyet serisi (replay)

        // Sessiz + odulsuz: coin degismedi, notified=true
        $this->assertSame(500, (int) $u->fresh()->coins);
        $this->assertSame(0, UserAchievement::where('user_id', $u->id)->where('reward_coin', '>', 0)->count());
        $this->assertSame(0, UserAchievement::where('user_id', $u->id)->where('notified', false)->count());

        $before = UserAchievement::where('user_id', $u->id)->count();
        $this->artisan('achievements:backfill')->assertSuccessful(); // idempotent
        $this->assertSame($before, UserAchievement::where('user_id', $u->id)->count());
    }

    public function test_backfill_dry_run_writes_nothing(): void
    {
        $u = $this->makeUser('d', ['wins' => 10, 'games_played' => 10]);
        $this->mr($u, true, 7);
        $this->artisan('achievements:backfill --dry-run')->assertSuccessful();
        $this->assertSame(0, UserAchievement::where('user_id', $u->id)->count());
    }

    // ==================== STREAK SAYAci ====================
    public function test_streak_counter_via_stats_updater(): void
    {
        $u = $this->makeUser('st');
        $updater = app(StatsUpdater::class);
        // W W W L W W  -> best streak 3
        foreach ([true, true, true, false, true, true] as $won) {
            $updater->updateForMatch($u->fresh(), $this->mr($u, $won));
        }
        $this->assertSame(3, (int) UserStat::forUser($u->id)->best_win_streak);
        $this->assertSame(2, (int) UserStat::forUser($u->id)->current_win_streak);
    }

    // ==================== MAÇ SİNYALLERİ (payload) ====================
    public function test_match_signals_gammon_winprob_and_board_flags(): void
    {
        $u = $this->makeUser('sig');
        $mr = MatchResult::create([
            'user_id' => $u->id, 'won' => true, 'opponent_rating' => 1500,
            'rating_before' => 1500, 'rating_after' => 1516, 'delta' => 16,
            'match_length' => 7, 'match_type' => 'match', 'luck' => 0,
        ]);
        $ctx = app(StatsUpdater::class)->updateForMatch($u->fresh(), $mr, [
            'gammons' => 1, 'backgammons' => 1, 'min_win_prob' => 1.5,
            'flags' => ['prime6', 'closeout'],
        ]);

        $stat = UserStat::forUser($u->id);
        $this->assertSame(1, (int) $stat->total_gammons);
        $this->assertSame(1, (int) $stat->total_backgammons);
        $this->assertTrue($ctx->has('flag_backgammon_win'));
        $this->assertTrue($ctx->has('flag_prime6'));
        $this->assertTrue($ctx->has('flag_closeout'));
        // min WP 1.5 (kazandi) -> anka + improbable + howcome + comeback
        $this->assertTrue($ctx->has('flag_anka'));
        $this->assertTrue($ctx->has('flag_improbable'));
        $this->assertTrue($ctx->has('flag_comeback'));

        $slugs = array_column(app(AchievementService::class)->evaluate($u->fresh(), $ctx), 'slug');
        $this->assertContains('gammon_1', $slugs);       // İlk mars
        $this->assertContains('backgammon_1', $slugs);   // İlk katmerli mars
        $this->assertContains('tavla_katmerli_win', $slugs);
        $this->assertContains('tavla_prime6', $slugs);
        $this->assertContains('tavla_closeout', $slugs);
        $this->assertContains('tavla_comeback', $slugs);
        $this->assertContains('hidden_anka', $slugs);
    }
}
