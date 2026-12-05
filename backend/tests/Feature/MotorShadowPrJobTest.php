<?php

namespace Tests\Feature;

use App\Jobs\MotorShadowPrJob;
use App\Models\MatchResult;
use App\Models\User;
use App\Services\Analysis\AnalysisOrchestrator;
use App\Services\GnuBg\GnuBgClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * MotorShadowPrJob: motor-EMG PR'ı motor_* kolonlara yazar; gnubg_pr/pr ASLA dokunulmaz.
 * BEST-EFFORT: motor down -> no-op, gnubg kolonları korunur.
 */
class MotorShadowPrJobTest extends TestCase
{
    use RefreshDatabase;

    private const MOTOR_URL = 'http://motor.test';

    /** reviewMatch logunda bilinen cands+loss çifti (2 yasal hamle, spread>OBVIOUS) */
    private function knownLog(string $player = 'white'): array
    {
        return [
            [
                'player' => $player,
                'cands' => [
                    ['equity' => 0.100],
                    ['equity' => -0.300],
                ],
                'loss' => 0.400 / 500, // loss = EMG-PR / 500 -> checker_pr = 0.400 ... ama prFromReviewLog hesaplar
            ],
        ];
    }

    /** Beklenen motor-EMG PR: knownLog tek checker karar, loss=0.400/500=0.0008 -> pr=0.0008*500=0.4 */
    private function expectedPr(): float
    {
        return app(AnalysisOrchestrator::class)->prFromReviewLog($this->knownLog('white'), 'white')['pr'];
    }

    private function row(string $room, string $hc, array $extra = []): MatchResult
    {
        return MatchResult::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'won' => true,
            'opponent_rating' => 1500,
            'rating_before' => 1500,
            'rating_after' => 1516,
            'delta' => 16,
            'match_length' => 5,
            'match_type' => 'coin',
            'room_code' => $room,
            'stake' => 100,
            'log' => json_encode(['hc' => $hc, 'log' => [
                ['player' => 'white', 'notation' => '8/5 6/5', 'dice' => [3, 1], 'seq' => 0],
                ['player' => 'black', 'notation' => '24/21 13/11', 'dice' => [3, 2], 'seq' => 0],
            ]]),
        ], $extra));
    }

    /** Test 1: motor OK log -> motor_pr yazılır, gnubg_pr DOKUNULMAZ. */
    public function test_writes_motor_pr_and_leaves_gnubg_pr_untouched(): void
    {
        config(['gnubg.motor_url' => self::MOTOR_URL]);

        $mr = $this->row('MTEST1', 'white');
        MatchResult::where('id', $mr->id)->update(['gnubg_pr' => 5.0]);

        $log = $this->knownLog('white');
        Http::fake([
            self::MOTOR_URL.'/reviewmatch' => Http::response(['ok' => true, 'log' => $log], 200),
        ]);

        (new MotorShadowPrJob($mr->id))->handle();

        $mr->refresh();
        $expected = $this->expectedPr();
        $this->assertNotNull($mr->motor_pr, 'motor_pr yazılmalı');
        $this->assertEqualsWithDelta($expected, (float) $mr->motor_pr, 1e-6, 'motor_pr beklenen EMG-PR değeri olmalı');
        $this->assertNotNull($mr->motor_pr_at, 'motor_pr_at set edilmeli');
        // KRİTİK: gnubg_pr DOKUNULMAZLIK garantisi
        $this->assertEqualsWithDelta(5.0, (float) $mr->gnubg_pr, 1e-6, 'gnubg_pr ASLA değişmemeli');
    }

    /** Test 2: motor down (ok=false) -> no-op, hiçbir motor_* yazılmaz, gnubg_pr korunur. */
    public function test_noop_when_motor_returns_ok_false(): void
    {
        config(['gnubg.motor_url' => self::MOTOR_URL]);

        $mr = $this->row('MTEST2', 'white');
        MatchResult::where('id', $mr->id)->update(['gnubg_pr' => 5.0]);

        Http::fake([
            self::MOTOR_URL.'/reviewmatch' => Http::response(['ok' => false], 200),
        ]);

        (new MotorShadowPrJob($mr->id))->handle();

        $mr->refresh();
        $this->assertNull($mr->motor_pr, 'motor down -> motor_pr null kalmalı');
        $this->assertNull($mr->motor_pr_at, 'motor_pr_at null kalmalı');
        $this->assertEqualsWithDelta(5.0, (float) $mr->gnubg_pr, 1e-6, 'gnubg_pr ASLA değişmemeli (motor down)');
    }

    /** Test 3: motor_url boş -> early return, hiçbir HTTP çağrısı yapılmaz. */
    public function test_noop_when_motor_url_empty(): void
    {
        config(['gnubg.motor_url' => '']);

        $mr = $this->row('MTEST3', 'white');
        MatchResult::where('id', $mr->id)->update(['gnubg_pr' => 5.0]);

        Http::fake(); // hiçbir çağrı yapılmamalı

        (new MotorShadowPrJob($mr->id))->handle();

        $mr->refresh();
        $this->assertNull($mr->motor_pr, 'motor_url boş -> motor_pr null kalmalı');
        $this->assertEqualsWithDelta(5.0, (float) $mr->gnubg_pr, 1e-6, 'gnubg_pr korunmalı');
        Http::assertNothingSent();
    }

    /** Test 4: room_code ile 2 satır -> her ikisine de renk-eşlemeli motor_pr yazılır. */
    public function test_room_code_writes_both_rows_color_mapped(): void
    {
        config(['gnubg.motor_url' => self::MOTOR_URL]);

        $w = $this->row('MROOM1', 'white');
        $b = $this->row('MROOM1', 'black');

        // white için log (white=player, loss=0.4/500), black için ters renk
        $log = array_merge($this->knownLog('white'), $this->knownLog('black'));
        Http::fake([
            self::MOTOR_URL.'/reviewmatch' => Http::response(['ok' => true, 'log' => $log], 200),
        ]);

        (new MotorShadowPrJob($w->id))->handle();

        $w->refresh();
        $b->refresh();

        // white satırı: self=white, opp=black
        $whiteSelfPr = app(AnalysisOrchestrator::class)->prFromReviewLog($log, 'white')['pr'];
        $blackSelfPr = app(AnalysisOrchestrator::class)->prFromReviewLog($log, 'black')['pr'];

        $this->assertEqualsWithDelta($whiteSelfPr, (float) $w->motor_pr, 1e-6, 'white.motor_pr = white EMG-PR');
        $this->assertEqualsWithDelta($blackSelfPr, (float) $w->motor_opponent_pr, 1e-6, 'white.motor_opponent_pr = black EMG-PR');
        $this->assertEqualsWithDelta($blackSelfPr, (float) $b->motor_pr, 1e-6, 'black.motor_pr = black EMG-PR');
        $this->assertEqualsWithDelta($whiteSelfPr, (float) $b->motor_opponent_pr, 1e-6, 'black.motor_opponent_pr = white EMG-PR');
        $this->assertNotNull($w->motor_pr_at);
        $this->assertNotNull($b->motor_pr_at);
    }

    /** Test 5: job reviewMatch'i HAVUZ dizisiyle cagirir; motor_url-only Faz-3 -> [motor_url] */
    public function test_job_calls_reviewmatch_with_pool(): void
    {
        $mr = $this->row('MPOOL1', 'white');

        $pool = ['http://127.0.0.1:8216', 'http://127.0.0.1:8217'];
        $log = $this->knownLog('white');

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('motorHeavyBases')
            ->andReturn($pool);
        $gnubg->shouldReceive('reviewMatch')
            ->withArgs(fn ($mat, $plies, $pk, $aff, $to, $base) =>
                is_array($base) && in_array('http://127.0.0.1:8216', $base, true)
            )
            ->andReturn(['ok' => true, 'log' => $log]);

        (new MotorShadowPrJob($mr->id))->handle($gnubg);

        $mr->refresh();
        $this->assertNotNull($mr->motor_pr, 'havuz ile reviewMatch cagrildiktan sonra motor_pr yazilmali');
    }

    /** Test 6: motor_url-only (Faz-3 uyum) -> motorHeavyBases [motor_url] doner, job no-op YAPMAZ. */
    public function test_job_faz3_motor_url_only_still_works(): void
    {
        config(['gnubg.motor_url' => 'http://motor-faz3.test', 'gnubg.motor_heavy_urls' => '']);

        $mr = $this->row('MFAZ3', 'white');
        $log = $this->knownLog('white');

        Http::fake([
            'http://motor-faz3.test/reviewmatch' => Http::response(['ok' => true, 'log' => $log], 200),
        ]);

        (new MotorShadowPrJob($mr->id))->handle();

        $mr->refresh();
        $this->assertNotNull($mr->motor_pr, 'Faz-3 motor_url-only: motor_pr yazilmali');
    }

    /** Test 7: motorHeavyBases bos -> early return, motor_pr null kalir. */
    public function test_job_noop_when_motor_heavy_bases_empty(): void
    {
        config(['gnubg.motor_url' => '', 'gnubg.motor_heavy_urls' => '']);

        $mr = $this->row('MNOBASES', 'white');

        Http::fake();

        (new MotorShadowPrJob($mr->id))->handle();

        $mr->refresh();
        $this->assertNull($mr->motor_pr, 'motorHeavyBases bos -> motor_pr null kalir');
        Http::assertNothingSent();
    }
}
