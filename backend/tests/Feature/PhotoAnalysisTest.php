<?php

namespace Tests\Feature;

use App\Filament\Resources\PhotoAnalysisResource;
use App\Jobs\AnalyzePhotoJob;
use App\Models\PhotoAnalysis;
use App\Models\User;
use App\Services\GnuBg\GnuBgClient;
use App\Services\Recognition\RecognitionClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhotoAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_creates_pending_record_and_dispatches_job(): void
    {
        Storage::fake('local');
        Bus::fake();
        $user = User::factory()->create();

        $resp = $this->actingAs($user)->postJson('/api/photo-analysis', [
            'image' => UploadedFile::fake()->image('board.jpg', 800, 600),
        ]);

        $resp->assertStatus(202)->assertJson(['status' => 'pending']);
        $this->assertDatabaseHas('photo_analyses', ['user_id' => $user->id, 'status' => 'pending']);
        Bus::assertDispatched(AnalyzePhotoJob::class);
    }

    public function test_job_recognizes_then_analyzes_and_stores_hint(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        Storage::disk('local')->put('photo-analysis/x.jpg', 'FAKEBYTES');
        $pa = PhotoAnalysis::create([
            'user_id' => $user->id, 'image_path' => 'photo-analysis/x.jpg', 'status' => 'pending',
        ]);

        $position = ['points' => array_fill(0, 24, 0), 'bar' => ['white' => 0, 'black' => 0],
            'turn' => 'white', 'dice' => [3, 1], 'cube' => ['value' => 1, 'owner' => null]];
        $recog = $this->mock(RecognitionClient::class);
        $recog->shouldReceive('recognize')->once()
            ->andReturn(['ok' => true, 'position' => $position, 'debug' => ['valid' => true, 'checkers' => 30]]);
        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('analyze')->once()
            ->andReturn(['gnubgid' => 'abc', 'result' => ['hint' => [['move' => '8/5 6/5']]]]);

        (new AnalyzePhotoJob($pa->id))->handle($recog, $gnubg);

        $pa->refresh();
        $this->assertSame('done', $pa->status);
        $this->assertTrue($pa->valid);
        $this->assertSame('8/5 6/5', $pa->hint['result']['hint'][0]['move']);
    }

    private function donePhoto(User $user): PhotoAnalysis
    {
        return PhotoAnalysis::create([
            'user_id' => $user->id, 'image_path' => 'photo-analysis/z.jpg', 'status' => 'done', 'valid' => true,
            'position' => ['points' => array_fill(0, 24, 0), 'bar' => ['white' => 0, 'black' => 0],
                'turn' => 'white', 'dice' => [], 'cube' => ['value' => 1, 'owner' => null]],
            'hint' => ['cube' => ['proper' => 'No double, take']],
        ]);
    }

    public function test_settings_reanalyze_same_position_with_new_cube(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user);

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('analyze')->once()
            ->withArgs(fn (array $p) => $p['cube'] === ['value' => 2, 'owner' => 'white'] && $p['matchLength'] === 0
                && $p['score'] === ['white' => 0, 'black' => 0] && $p['crawford'] === false && $p['plies'] === 2)
            ->andReturn(['cube' => ['proper' => 'No redouble, take']]);

        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/settings", ['cube_value' => 2, 'cube_owner' => 'white'])
            ->assertOk()
            ->assertJsonPath('position.cube.value', 2)
            ->assertJsonPath('position.cube.owner', 'white')
            ->assertJsonPath('hint.cube.proper', 'No redouble, take');

        $this->assertSame(2, $pa->refresh()->position['cube']['value']);
    }

    public function test_settings_dice_override_reaches_gnubg_and_persists(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user);

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('analyze')->twice()
            ->withArgs(fn (array $p) => $p['dice'] === [5, 2])
            ->andReturn(['result' => ['hint' => [['move' => '24/19 13/11']]]]);

        // kullanici zari 5-2 olarak duzeltir
        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/settings", [
            'cube_value' => 1, 'dice' => [5, 2],
        ])->assertOk()->assertJsonPath('position.dice.0', 5)->assertJsonPath('position.dice.1', 2);

        // kalici: sonraki (zarsiz) kup/mac degisimi de duzeltilmis zari kullanir
        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/settings", [
            'cube_value' => 1,
        ])->assertOk()->assertJsonPath('position.dice.0', 5);
    }

    public function test_settings_turn_override_reaches_gnubg_and_persists(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user); // varsayilan sira white

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('analyze')->twice()
            ->withArgs(fn (array $p) => ($p['turn'] ?? null) === 'black')
            ->andReturn(['result' => ['hint' => [['move' => '24/18']]]]);

        // kullanici sirayi rakibe (karsida = black) ceker
        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/settings", [
            'cube_value' => 1, 'turn' => 'black',
        ])->assertOk()->assertJsonPath('position.turn', 'black');

        // kalici: sonraki (sirasiz) kup/mac degisimi de duzeltilmis sirayi kullanir
        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/settings", [
            'cube_value' => 1,
        ])->assertOk()->assertJsonPath('position.turn', 'black');
    }

    public function test_settings_match_score_and_crawford_reach_gnubg(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user);

        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('analyze')->once()
            ->withArgs(fn (array $p) => $p['matchLength'] === 7 && $p['score'] === ['white' => 6, 'black' => 4]
                && $p['crawford'] === true)
            ->andReturn(['cube' => ['proper' => 'No double, take']]);

        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/settings", [
            'cube_value' => 1, 'match_length' => 7, 'score_me' => 6, 'score_opp' => 4, 'crawford' => true,
        ])->assertOk()->assertJsonPath('position.matchLength', 7)->assertJsonPath('position.score.white', 6);
    }

    public function test_settings_cube_offer_sends_pre_offer_cube_on_doublers_turn(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user);
        $pa->update(['position' => array_merge($pa->position, ['turn' => 'black', 'dice' => [3, 1]])]);

        $gnubg = $this->mock(GnuBgClient::class);
        // 4'e cekildi (rakip cekti): once kup 2 rakipte; sira rakipte, zar yok
        $gnubg->shouldReceive('analyze')->once()
            ->withArgs(fn (array $p) => $p['cube'] === ['value' => 2, 'owner' => 'black'] && $p['turn'] === 'black'
                && $p['dice'] === [])
            ->andReturn(['cube' => ['proper' => 'Redouble, take']]);
        // teklif kaldirilinca sira/zar tanimaya doner
        $gnubg->shouldReceive('analyze')->once()
            ->withArgs(fn (array $p) => $p['turn'] === 'black' && $p['dice'] === [3, 1] && $p['cube_offer'] === null)
            ->andReturn(['result' => ['hint' => [['move' => '8/5 6/5']]]]);

        $url = "/api/photo-analysis/{$pa->id}/settings";
        $this->actingAs($user)->postJson($url, ['cube_value' => 4, 'cube_offer' => 'black'])
            ->assertOk()->assertJsonPath('position.cube_offer.by', 'black')->assertJsonPath('position.cube_offer.value', 4);
        $this->actingAs($user)->postJson($url, ['cube_value' => 1])->assertOk();
        // teklif degeri >= 2 olmali
        $this->actingAs($user)->postJson($url, ['cube_value' => 1, 'cube_offer' => 'white'])->assertStatus(422);
    }

    public function test_settings_rules_and_ownership(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user);
        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldReceive('analyze')->once()->andReturn(['cube' => ['proper' => 'Double, take']]);

        $url = "/api/photo-analysis/{$pa->id}/settings";
        // sahipli kup sahipsiz olamaz
        $this->actingAs($user)->postJson($url, ['cube_value' => 4])->assertStatus(422);
        // gecersiz kup degeri
        $this->actingAs($user)->postJson($url, ['cube_value' => 3, 'cube_owner' => 'white'])->assertStatus(422);
        // skor mac uzunlugundan kucuk olmali
        $this->actingAs($user)->postJson($url, ['cube_value' => 1, 'match_length' => 5, 'score_me' => 5])
            ->assertStatus(422);
        // baskasinin kaydi
        $other = User::factory()->create();
        $this->actingAs($other)->postJson($url, ['cube_value' => 1])->assertStatus(403);
        // deger 1 -> sahip zorla null; crawford, kimse maca 1 kala degilken yok sayilir
        $this->actingAs($user)->postJson($url, [
            'cube_value' => 1, 'cube_owner' => 'black', 'match_length' => 7, 'score_me' => 2, 'crawford' => true,
        ])->assertOk()->assertJsonPath('position.cube.owner', null)->assertJsonPath('position.crawford', false);
    }

    public function test_invalid_recognition_does_not_call_gnubg(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('photo-analysis/y.jpg', 'FAKE');
        $pa = PhotoAnalysis::create(['image_path' => 'photo-analysis/y.jpg', 'status' => 'pending']);

        $recog = $this->mock(RecognitionClient::class);
        $recog->shouldReceive('recognize')->once()
            ->andReturn(['ok' => true, 'position' => ['points' => array_fill(0, 24, 0)],
                'debug' => ['valid' => false, 'checkers' => 17]]);
        $gnubg = $this->mock(GnuBgClient::class);
        $gnubg->shouldNotReceive('analyze');

        (new AnalyzePhotoJob($pa->id))->handle($recog, $gnubg);

        $pa->refresh();
        $this->assertSame('invalid', $pa->status);
        $this->assertFalse($pa->valid);
    }

    public function test_report_flags_record_for_admin_review_and_is_idempotent(): void
    {
        $user = User::factory()->create();
        $pa = $this->donePhoto($user);

        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/report")
            ->assertOk()->assertJson(['ok' => true]);
        $first = $pa->refresh()->reported_at;
        $this->assertNotNull($first);

        // tekrar bildir -> zaman degismez (idempotent)
        $this->actingAs($user)->postJson("/api/photo-analysis/{$pa->id}/report")->assertOk();
        $this->assertEquals($first, $pa->refresh()->reported_at);

        // baskasinin kaydini bildiremez
        $other = User::factory()->create();
        $this->actingAs($other)->postJson("/api/photo-analysis/{$pa->id}/report")->assertStatus(403);
    }

    public function test_parse_ground_truth_turns_admin_json_into_training_label(): void
    {
        $pos = ['points' => array_fill(0, 24, 0), 'turn' => 'white', 'dice' => [3, 1]];
        $this->assertSame($pos, PhotoAnalysis::parseGroundTruth(json_encode($pos)));
        // bos / gecersiz -> etiket yazilmaz (null)
        $this->assertNull(PhotoAnalysis::parseGroundTruth(''));
        $this->assertNull(PhotoAnalysis::parseGroundTruth(null));
        $this->assertNull(PhotoAnalysis::parseGroundTruth('not json'));
    }

    // Review listesi (resource query) YALNIZ bildirilen + ele-alinmamis kayitlari gosterir; basarili
    // (bildirilmemis valid+done) VE etiketlenmis (review_status dolu) kayitlar listede YOK.
    public function test_review_list_only_reported_and_unreviewed(): void
    {
        $reported = PhotoAnalysis::create(['image_path' => 'p/r.jpg', 'status' => 'invalid', 'reported_at' => now()]);
        $successCandidate = PhotoAnalysis::create(['image_path' => 'p/g.jpg', 'status' => 'done', 'valid' => true]); // basarili, bildirilmemis
        $alreadyLabeled = PhotoAnalysis::create(['image_path' => 'p/l.jpg', 'status' => 'done', 'reported_at' => now(), 'review_status' => 'labeled']);

        $ids = PhotoAnalysisResource::getEloquentQuery()->pluck('id')->all();

        $this->assertContains($reported->id, $ids);
        $this->assertNotContains($successCandidate->id, $ids); // basarili resimler listede YOK
        $this->assertNotContains($alreadyLabeled->id, $ids);   // eğitime hazir listede YOK
    }

    public function test_single_or_missing_die_is_treated_as_cube_decision(): void
    {
        // Gecerli atis TAM 2 zar; tek zar (masada kalmis) atis degil -> gnubg'ye bos gider = kup karari
        $this->assertSame([], AnalyzePhotoJob::validDice([2]));       // tek zar
        $this->assertSame([], AnalyzePhotoJob::validDice([]));        // zar yok
        $this->assertSame([], AnalyzePhotoJob::validDice([1, 2, 3])); // 3 zar (hatali)
        $this->assertSame([5, 3], AnalyzePhotoJob::validDice([5, 3])); // gecerli atis korunur
        $this->assertSame([4, 4], AnalyzePhotoJob::validDice([4, 4])); // cift (doubles) korunur
        $this->assertSame([], AnalyzePhotoJob::gnubgPosition(['dice' => [2]])['dice']);
    }
}
