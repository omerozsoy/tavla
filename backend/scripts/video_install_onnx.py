#!/usr/bin/env python3
"""
Aday point-reader onnx'unu recognition servisine kur: hedef onnx'u YEDEKLE + değiştir + daemon restart.

Yalnız RetrainPointReader regresyon kalkanını GEÇEN aday için çağrılır (aday >= canlı & >= eşik).
Atomik-ish: hedefi .bak'a kopyala, adayı hedefe yaz, daemon'u yeniden başlat. Restart komutu yoksa
dosya değişir (servis sonraki başlatmada yükler).

Kullanım: python video_install_onnx.py <candidate.onnx>
Ortam:
  RECOGNITION_ONNX        = canlı point-reader onnx hedef yolu (recognition servisinin yüklediği).
                            Yoksa <YENIMODEL_PATH>/out_final/pointreader.onnx (yerel geliştirme).
  RECOGNITION_RESTART_CMD = daemon restart komutu (örn "sudo -n supervisorctl restart recognition:").
                            Boşsa restart atlanır (dosya yine değişir).
Hata -> non-zero exit (PointReaderRetrainer::install false; komut "kurulum başarısız" der, canlı .bak'tan dönebilir).
"""
import sys
import os
import shutil
import subprocess

try:
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")
except Exception:
    pass

YENI = os.environ.get("YENIMODEL_PATH", "")


def main():
    if len(sys.argv) < 2:
        print("kullanım: video_install_onnx.py <candidate.onnx>", file=sys.stderr)
        sys.exit(2)
    cand = sys.argv[1]
    if not os.path.exists(cand):
        print(f"aday onnx yok: {cand}", file=sys.stderr)
        sys.exit(1)

    target = os.environ.get("RECOGNITION_ONNX") or (
        os.path.join(YENI, "out_final", "pointreader.onnx") if YENI else "")
    if not target:
        print("RECOGNITION_ONNX / YENIMODEL_PATH tanımsız -> hedef bilinmiyor", file=sys.stderr)
        sys.exit(1)

    os.makedirs(os.path.dirname(target), exist_ok=True)
    if os.path.exists(target):
        shutil.copy2(target, target + ".bak")   # geri-dönüş için yedek
    shutil.copy2(cand, target)
    print(f"kuruldu: {cand} -> {target}")

    restart = os.environ.get("RECOGNITION_RESTART_CMD", "").strip()
    if restart:
        r = subprocess.run(restart, shell=True, capture_output=True, text=True, encoding="utf-8", errors="replace")
        if r.returncode != 0:
            print("restart başarısız: " + (r.stderr or "")[-300:], file=sys.stderr)
            sys.exit(1)
        print("daemon yeniden başlatıldı")
    else:
        print("restart komutu yok -> dosya değişti, servis sonraki başlatmada yükler")


if __name__ == "__main__":
    main()
