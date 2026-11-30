<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/**
 * Video + oturtulan geometri -> kompakt turlar (capture_native + onnx reader + reconstruct.replay).
 * Python pipeline'ı (scripts/video_transcribe.py) çağırır; çıktı JSON tur listesi
 * ([{p,d,m}...]) olarak MatFromLog::build'e verilir.
 *
 * Mock'lanabilir instance servisi (test python ÇALIŞTIRMAZ; VideoFrame ile aynı desen).
 */
class VideoTranscriber
{
    /**
     * @return list<array{p:string,d?:string,m?:string,k?:string,s?:int}>
     */
    public function run(string $videoPath, array $geometry): array
    {
        $script = base_path('scripts/video_transcribe.py');
        $python = (string) config('video.python', 'python3');

        $proc = new Process(
            [$python, $script, $videoPath, json_encode($geometry)],
            null,
            // ML modülleri (fmgammon/reconstruct/pointreader.onnx) sunucuda ayrı dizinde;
            // yol provizyonla verilir (recognition servisi deseni).
            ['YENIMODEL_PATH' => (string) config('video.yenimodel_path', '')],
        );
        $proc->setTimeout(1500)->run();

        if (! $proc->isSuccessful()) {
            throw new \RuntimeException('Transkripsiyon başarısız: '.mb_substr($proc->getErrorOutput(), 0, 300));
        }

        $turns = json_decode(trim($proc->getOutput()), true);
        if (! is_array($turns)) {
            throw new \RuntimeException('Transkripsiyon geçersiz JSON döndürdü');
        }

        /** @var list<array{p:string,d?:string,m?:string,k?:string,s?:int}> $turns */
        return $turns;
    }
}
