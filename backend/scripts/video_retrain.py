#!/usr/bin/env python3
"""
Düzeltilmiş (İncele) crop'ları + yerel korpus ile point-reader'ı yeniden eğit, held-out düelloda ölç.

Zincir (yenimodel modülleri, YENIMODEL_PATH):
  <crops_dir>/*/train_crops/* (web düzeltmeleri) + <YENI>/train_crops/* (yerel korpus)
  -> train_pointreader (--crops ... --out out_retrain_web) -> aday pointreader.onnx
  -> eval_heldout.eval_rec held-out recs (dolu-nokta-acc) -> aday & canlı metriği

stdout: JSON {"ok":bool,"candidate":float,"current":float,"path":str,"log":str}
(PointReaderRetrainer::retrain bunu okur; ok=false ya da candidate<current -> KURMA.)

Ortam: YENIMODEL_PATH (modül+korpus dizini), TRAIN_POINTREADER (trainer .py yolu; yoksa
<YENI>/../lazybg/ml/train_pointreader.py), RETRAIN_EPOCHS (vars 30).
"""
import sys
import os
import json
import glob
import subprocess

try:
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stderr.reconfigure(encoding="utf-8")
except Exception:
    pass

YENI = os.environ.get("YENIMODEL_PATH", "")
if YENI:
    sys.path.insert(0, YENI)


def _emit(obj):
    print(json.dumps(obj, ensure_ascii=False))


def heldout_score(onnx_path):
    """Held-out recs ortalama dolu-nokta doğruluğu (eval_heldout.eval_rec yeniden kullanılır)."""
    import onnxruntime as ort
    import eval_heldout as E
    if not os.path.exists(onnx_path):
        return None
    sess = ort.InferenceSession(onnx_path, providers=["CPUExecutionProvider"])
    inp = sess.get_inputs()[0].name
    accs = []
    for rec in E.RECS:
        if os.path.exists(os.path.join(E.TC, rec, "labels.csv")):
            _, _, nz = E.eval_rec(sess, inp, rec)
            accs.append(float(nz))
    return sum(accs) / len(accs) if accs else None


def main():
    if len(sys.argv) < 2:
        _emit({"ok": False, "log": "kullanım: video_retrain.py <crops_dir>"})
        return
    crops_dir = sys.argv[1]

    web = glob.glob(os.path.join(crops_dir, "*", "train_crops", "*"))
    local = glob.glob(os.path.join(YENI, "train_crops", "*"))
    dirs = [d for d in (local + web) if os.path.isdir(d) and os.path.exists(os.path.join(d, "labels.csv"))]
    if not dirs:
        _emit({"ok": False, "log": "etiketli crop dizini yok (önce tavla:video-labels-export)"})
        return

    import eval_heldout as E
    trainer = os.environ.get("TRAIN_POINTREADER") or os.path.join(YENI, "..", "lazybg", "ml", "train_pointreader.py")
    out = os.path.join(YENI, "out_retrain_web")
    epochs = os.environ.get("RETRAIN_EPOCHS", "30")
    cmd = [sys.executable, trainer, "--crops", *dirs, "--out", out,
           "--val-recordings", ",".join(E.RECS), "--epochs", epochs]
    r = subprocess.run(cmd, capture_output=True, text=True, encoding="utf-8", errors="replace")
    if r.returncode != 0:
        _emit({"ok": False, "log": "train_pointreader hata: " + (r.stderr or "")[-300:]})
        return

    cand = os.path.join(out, "pointreader.onnx")
    # Canli onnx: sunucuda POINTREADER_ONNX (models/pointreader.onnx) -> out_final DEGIL.
    current = os.environ.get("POINTREADER_ONNX") or os.environ.get("RECOGNITION_ONNX") or os.path.join(YENI, "out_final", "pointreader.onnx")
    cs = heldout_score(cand)
    cur = heldout_score(current)
    if cs is None:
        _emit({"ok": False, "log": "aday onnx üretilemedi / held-out crop yok"})
        return
    _emit({"ok": True, "candidate": round(cs, 4), "current": round(cur or 0.0, 4), "path": cand,
           "crops": len(dirs)})


if __name__ == "__main__":
    main()
