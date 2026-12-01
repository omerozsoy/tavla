#!/usr/bin/env python3
"""
Düzeltilmiş .mat + video + oturtulan geometri -> nokta-crop + labels.csv (point-reader eğitim seti).

Zincir (Desktop/yenimodel modülleri, YENIMODEL_PATH ile sys.path'e eklenir; process_match.py ikizi):
  validate_mat.replay_positions(mat) -> pozisyon-başı board doğruları (occ, dice)
  -> gt.json köprüsü
  -> fmgammon_crops.extract(video, gt.json, rec, geom) -> <out_dir>/train_crops/<rec>/ (PNG + labels.csv)

Etiket düzeltilmiş .mat'tan gelir (İncele'de admin-onaylı) -> reader'ı gerçek maçlarla iyileştirir.
Geometri, video_transcribe.py'nin kullandığı AYNI aligner formatı (cols_top/cols_bot/top/bot).

Kullanım: python video_build_crops.py <video> <mat> <geometry_json> <out_dir>
Ortam: YENIMODEL_PATH (modül dizini).
Hata -> non-zero exit (VideoLabelExporter bunu false'a çevirir, iş trained_at YAZILMAZ).
"""
import sys
import os
import json

try:
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")
except Exception:
    pass

YENI = os.environ.get("YENIMODEL_PATH", "")
if YENI:
    sys.path.insert(0, YENI)

import validate_mat  # noqa: E402
import fmgammon_crops  # noqa: E402


def main():
    if len(sys.argv) < 5:
        print("kullanım: video_build_crops.py <video> <mat> <geometry_json> <out_dir>", file=sys.stderr)
        sys.exit(2)
    video = os.path.abspath(sys.argv[1])
    mat = os.path.abspath(sys.argv[2])
    geom = json.loads(sys.argv[3])
    out_dir = os.path.abspath(sys.argv[4])
    os.makedirs(out_dir, exist_ok=True)

    # .mat -> gerçek pozisyonlar -> gt.json (fmgammon_crops.extract'ın beklediği format)
    gt = validate_mat.replay_positions(mat)
    positions = [{"turn": p["turn"], "dice": p["dice"],
                  "occ": {str(k): list(v) for k, v in p["occ"].items()}} for p in gt]
    gtjson = os.path.join(out_dir, "gt.json")
    json.dump({"positions": positions}, open(gtjson, "w", encoding="utf-8"), ensure_ascii=False)

    # extract "train_crops/<rec>/" yolunu cwd'ye göre yazar -> cwd=out_dir ver, rec='crops'
    # -> <out_dir>/train_crops/crops/ (PNG + labels.csv). Retrain bunları glob'lar.
    os.chdir(out_dir)
    fmgammon_crops.extract(video, gtjson, "crops", geom)
    print(f"OK: {len(positions)} pozisyon -> {out_dir}/train_crops/crops")


if __name__ == "__main__":
    main()
