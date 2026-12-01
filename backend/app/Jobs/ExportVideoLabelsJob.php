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
 * "training" kuyruğunda tavla:video-labels-export çalıştırır (düzeltilmiş video'lar -> nokta-crop).
 * Ağır (python crop, video başı dakikalar) -> HTTP'yi kilitlememek için kuyrukta. WithoutOverlapping:
 * export + retrain aynı crop dizinini ellediğinden ÇAKIŞMASIN (dontRelease: kilitliyse sessiz atla).
 */
class ExportVideoLabelsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 7200;

    public function __construct()
    {
        $this->onQueue('training'); // ağır iş canlı kuyruğu aç bırakmasın (izole worker)
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('video-training'))->dontRelease()];
    }

    public function handle(): void
    {
        Artisan::call('tavla:video-labels-export');
    }
}
