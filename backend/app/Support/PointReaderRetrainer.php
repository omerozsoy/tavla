<?php

namespace App\Support;

use Symfony\Component\Process\Process;

/**
 * Düzeltilmiş crop'larla point-reader'ı yeniden eğit + held-out düello değerlendir, kazanırsa kur.
 * Python pipeline'ı çağırır (yenimodel: train_pointreader + eval_heldout):
 *   retrain(cropsDir) -> scripts/video_retrain.py -> JSON {ok, candidate, current, path, log}
 *   install(path)     -> scripts/video_install_onnx.py -> recognition onnx değiştir + daemon restart
 *
 * Mock'lanabilir instance servisi (test python ÇALIŞTIRMAZ). Python hata -> ok=false / install=false
 * (SAHTE kurma yok; çağıran regresyon kalkanıyla canlı onnx'u korur).
 */
class PointReaderRetrainer
{
    /**
     * @return array{ok:bool,candidate?:float,current?:float,path?:string,log?:string}
     */
    public function retrain(string $cropsDir): array
    {
        $script = base_path('scripts/video_retrain.py');
        $python = (string) config('video.python', 'python3');
        $proc = new Process(
            [$python, $script, $cropsDir],
            null,
            ['YENIMODEL_PATH' => (string) config('video.yenimodel_path', '')],
        );
        $proc->setTimeout(0)->run(); // eğitim uzun sürer -> zaman aşımı yok

        if (! $proc->isSuccessful()) {
            return ['ok' => false, 'log' => mb_substr($proc->getErrorOutput(), 0, 400)];
        }
        $res = json_decode(trim($proc->getOutput()), true);

        return is_array($res) ? $res : ['ok' => false, 'log' => 'retrain geçersiz JSON döndürdü'];
    }

    public function install(string $candidatePath): bool
    {
        $script = base_path('scripts/video_install_onnx.py');
        $python = (string) config('video.python', 'python3');
        $proc = new Process(
            [$python, $script, $candidatePath],
            null,
            ['YENIMODEL_PATH' => (string) config('video.yenimodel_path', '')],
        );
        $proc->setTimeout(300)->run();

        return $proc->isSuccessful();
    }
}
