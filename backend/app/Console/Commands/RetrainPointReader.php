<?php

namespace App\Console\Commands;

use App\Support\PointReaderRetrainer;
use Illuminate\Console\Command;

/**
 * Düzeltilmiş (İncele) crop'larıyla point-reader'ı yeniden eğitir, held-out düelloda değerlendirir.
 * REGRESYON KALKANI: aday onnx canlıdan KÖTÜ (candidate < current) VEYA eşik altı ise KURULMAZ —
 * canlı onnx aynen korunur. Eğitim başarısız -> hata (SAHTE kurma yok). Faz-4 Filament bunu kuyruğa atar.
 */
class RetrainPointReader extends Command
{
    protected $signature = 'tavla:video-retrain {--dir=} {--threshold=0}';

    protected $description = 'Düzeltilmiş crop\'larla point-reader\'ı yeniden eğit; eşik+regresyon kalkanı geçerse kur';

    public function handle(PointReaderRetrainer $r): int
    {
        $dir = $this->option('dir') ?: storage_path('app/video-training');
        $threshold = (float) $this->option('threshold');

        $res = $r->retrain($dir);
        if (! ($res['ok'] ?? false)) {
            $this->error('Eğitim başarısız -> canlı onnx KORUNDU. '.($res['log'] ?? ''));

            return self::FAILURE;
        }

        $cand = (float) ($res['candidate'] ?? 0);
        $cur = (float) ($res['current'] ?? 0);

        // Regresyon kalkanı: aday canlıdan iyi DEĞİLSE ya da eşiği geçmiyorsa kurma (hata değil — kalkan).
        if ($cand < $cur || $cand < $threshold) {
            $this->warn(sprintf(
                'Aday REDDEDİLDİ (aday=%.4f, canlı=%.4f, eşik=%.4f) -> canlı onnx KORUNDU (regresyon kalkanı).',
                $cand, $cur, $threshold,
            ));

            return self::SUCCESS;
        }

        if ($r->install((string) ($res['path'] ?? ''))) {
            $this->info(sprintf('✓ Yeni onnx KURULDU (aday=%.4f >= canlı=%.4f, eşik=%.4f).', $cand, $cur, $threshold));

            return self::SUCCESS;
        }

        $this->error('Kurulum başarısız -> canlı onnx KORUNDU.');

        return self::FAILURE;
    }
}
