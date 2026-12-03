<?php

namespace Tests\Feature;

use App\Support\PointReaderRetrainer;
use Tests\TestCase;

// Video eğitim döngüsü Faz-3: tavla:video-retrain crop'larla point-reader'ı eğitir, held-out düello
// metriğini okur. REGRESYON KALKANI: aday onnx canlıdan kötüyse VEYA eşik altıysa KURULMAZ (canlı korunur).
// Eğitim başarısız -> hata (SAHTE kurma yok). Python mock'lanır; Laravel orkestrasyon + kalkan test edilir.
class VideoRetrainTest extends TestCase
{
    public function test_installs_when_candidate_beats_current_and_threshold(): void
    {
        $this->mock(PointReaderRetrainer::class, function ($m) {
            $m->shouldReceive('retrain')->once()->andReturn(['ok' => true, 'candidate' => 0.97, 'current' => 0.95, 'path' => '/tmp/cand.onnx']);
            $m->shouldReceive('install')->once()->with('/tmp/cand.onnx')->andReturn(true);
        });

        $this->artisan('tavla:video-retrain --threshold=0.90')->assertExitCode(0);
    }

    public function test_rejects_regression_candidate(): void
    {
        // aday (0.92) < canlı (0.95) -> KURMA (regresyon kalkanı); hata DEĞİL (kalkan çalıştı)
        $this->mock(PointReaderRetrainer::class, function ($m) {
            $m->shouldReceive('retrain')->once()->andReturn(['ok' => true, 'candidate' => 0.92, 'current' => 0.95, 'path' => '/tmp/cand.onnx']);
            $m->shouldReceive('install')->never();
        });

        $this->artisan('tavla:video-retrain --threshold=0.90')->assertExitCode(0);
    }

    public function test_rejects_below_threshold(): void
    {
        // aday (0.88) >= canlı (0.85) ama eşik (0.90) altı -> KURMA
        $this->mock(PointReaderRetrainer::class, function ($m) {
            $m->shouldReceive('retrain')->once()->andReturn(['ok' => true, 'candidate' => 0.88, 'current' => 0.85, 'path' => '/tmp/cand.onnx']);
            $m->shouldReceive('install')->never();
        });

        $this->artisan('tavla:video-retrain --threshold=0.90')->assertExitCode(0);
    }

    public function test_fails_when_training_fails(): void
    {
        $this->mock(PointReaderRetrainer::class, function ($m) {
            $m->shouldReceive('retrain')->once()->andReturn(['ok' => false, 'log' => 'crop yok']);
            $m->shouldReceive('install')->never();
        });

        $this->artisan('tavla:video-retrain')->assertExitCode(1);
    }
}
