#!/usr/bin/env python3
"""
Video + oturtulan geometri -> kompakt turlar JSON (stdout).

Pipeline (Desktop/yenimodel modülleri, YENIMODEL_PATH ile sys.path'e eklenir):
  fmgammon.capture_native(video, geom) -> settled kareler
  -> her karede onnx point-reader (pointreader.onnx) ile renkli occ
  -> reconstruct.replay -> hamle dizisi
  -> [{p,d,m}] kompakt turlar (MatFromLog::build tüketir)

Kullanım: python video_transcribe.py <video_path> <geometry_json>
Ortam: YENIMODEL_PATH (modül dizini), POINTREADER_ONNX (opsiyonel model yolu override).

Hata -> non-zero exit (VideoTranscriber bunu RuntimeException'a çevirir, iş FAILED olur).
"""
import sys
import os
import json

# ASCII olmayan notasyon/log'da cp1252 çökmesini önle (yenimodel dersi).
try:
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")
except Exception:
    pass

YENI = os.environ.get("YENIMODEL_PATH", "")
if YENI:
    sys.path.insert(0, YENI)

import numpy as np  # noqa: E402
import cv2  # noqa: E402
from PIL import Image  # noqa: E402
import onnxruntime as ort  # noqa: E402
import fmgammon  # noqa: E402
import fmgammon_crops  # noqa: E402
import reconstruct  # noqa: E402

ONNX = os.environ.get("POINTREADER_ONNX") or os.path.join(YENI, "out_final", "pointreader.onnx")


def onnx_colored(sess, inp, rgb, sgeom):
    """Tek karede 24 noktayı point-reader ile oku -> {nokta: (renk, sayı)}."""
    batch, pts = [], []
    for p in range(1, 25):
        x0, y0, x1, y1 = fmgammon_crops.crop_box_native(sgeom, p)
        if x1 <= x0 or y1 <= y0:
            continue
        patch = rgb[max(0, y0):y1, max(0, x0):x1]
        if patch.size == 0:
            continue
        img = Image.fromarray(patch)
        if p <= 12:
            img = img.transpose(Image.FLIP_TOP_BOTTOM)   # eğitim flip kuralı
        img = img.resize((32, 160), Image.BILINEAR)
        batch.append((np.asarray(img, dtype=np.float32) / 255.0).transpose(2, 0, 1))
        pts.append(p)
    if not batch:
        return {}
    pred = sess.run(None, {inp: np.stack(batch).astype(np.float32)})[0].argmax(1)
    occ = {}
    for p, k in zip(pts, pred):
        k = int(k)
        if k == 0:
            continue
        occ[p] = ("X", k) if k <= 6 else ("O", k - 6)    # A=koyu->X, B=açık->O
    return occ


def main():
    if len(sys.argv) < 3:
        print("kullanım: video_transcribe.py <video> <geometry_json>", file=sys.stderr)
        sys.exit(2)
    video = sys.argv[1]
    geom = json.loads(sys.argv[2])

    cv2m = fmgammon.capture_native(video, geom, rec="video_job")   # settled kareler
    sess = ort.InferenceSession(ONNX, providers=["CPUExecutionProvider"])
    inp = sess.get_inputs()[0].name

    cap = cv2.VideoCapture(video)
    fps = cap.get(cv2.CAP_PROP_FPS) or 30.0
    fw = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH))
    fh = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))
    sgeom = fmgammon.scale_geom(geom, fw, fh)

    states = []
    for rec in cv2m:
        t = rec[0]
        cap.set(cv2.CAP_PROP_POS_FRAMES, int(t * fps))
        ok, fr = cap.read()
        if not ok:
            continue
        rgb = cv2.cvtColor(fr, cv2.COLOR_BGR2RGB)
        states.append((t, None, [], onnx_colored(sess, inp, rgb, sgeom)))
    cap.release()

    moves = reconstruct.replay(states, guard=4, with_occ=True)
    # replay tuple: (t, notation, [dice], score, color 'X'/'O', occ)
    turns = []
    for m in moves:
        roll = m[2] or []
        turns.append({
            "p": "W" if m[4] == "X" else "B",
            "d": "".join(str(int(x)) for x in roll),
            "m": m[1] or "",
            "t": round(float(m[0]), 2),   # saniye zaman damgası -> editör videoyu bu ana saplar
        })
    print(json.dumps(turns, ensure_ascii=False))


if __name__ == "__main__":
    main()
