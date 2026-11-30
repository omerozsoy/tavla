<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Video işleme: geometri + video -> Python pipeline (capture+reader+reconstruct) -> .mat -> analiz.
 * İskelet (Task 3); gerçek işleme Task 6/7'de doldurulur.
 */
class ProcessVideoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 1800;   // uzun video işleme

    public function __construct(public int $videoJobId) {}

    public function handle(): void
    {
        // Task 6/7: VideoTranscriber -> MatFromLog::build -> gnubg analiz.
    }
}
