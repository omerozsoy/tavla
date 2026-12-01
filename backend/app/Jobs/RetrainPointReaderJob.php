<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;

/**
 * "training" kuyruğunda tavla:video-retrain çalıştırır (crop -> train_pointreader -> eval -> kalkan -> kur).
 * Çok ağır (saatler) -> kuyrukta. WithoutOverlapping('video-training'): export ve diğer retrain ile
 * çakışmasın (iki retrain aynı anda onnx'u ellemesin). Regresyon kalkanı komutun içinde.
 */
class RetrainPointReaderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 21600; // 6 saat

    public function __construct(public float $threshold = 0.0)
    {
        $this->onQueue('training'); // ağır iş canlı kuyruğu aç bırakmasın (izole worker)
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('video-training'))->dontRelease()];
    }

    public function handle(): void
    {
        Artisan::call('tavla:video-retrain', ['--threshold' => (string) $this->threshold]);
    }
}
