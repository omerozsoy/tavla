# Video Eğitim Döngüsü (web-entegre self-improving) — Uygulama Planı

> **Executor için:** TDD, faz faz. Her faz bağımsız test edilebilir + commit. Deploy YALNIZ
> kullanıcı "deploy et" deyince (kök CLAUDE.md kuralı). Türkçe yanıt.

**Hedef:** tavlatv.com → Video Analiz → İncele'de yapılan hamle düzeltmeleri **eğitim etiketi**
olsun; biriken düzeltmelerden **point-reader modeli yeniden eğitilsin** (foto-analizdeki
kendini-geliştiren döngünün video sürümü). Tek düzeltme arayüzü = web İncele; local 8750/8770
correction UI'ları emekli (ML eğitim kodu + korpus KORUNUR).

**Mimari:** `video_jobs`'a foto-ikizi eğitim kolonları (`review_status`,`trained_at`,`reported_at`).
İncele `/correct` düzeltmeyi `review_status='labeled'` işaretler (etiket kaynağı = zaten saklanan
`mat_text`+`geometry`+optimized video). `ExportVideoLabels` komutu train-ready job'ların video+geom+mat'ını
sunucudaki python pipeline'a (`build_crops`) verip crop+label üretir. `RetrainPointReader` biriken
crop'larla `train_pointreader` → yeni onnx → held-out eval → recognition servisine kur. Filament
"Video Eğitim" sayfası sayaç + crop-üret + retrain + eval tek ekran.

**Tech:** Laravel 12 (backend/), Filament admin, python pipeline (yenimodel: build_crops, train_pointreader),
onnx recognition servisi. Queue=database (kuyruk-izole worker'lar).

**Spec:** bu plan kendi-yeterli (precedent: PhotoAnalysis ground_truth döngüsü).

## Global Kısıtlar
- Deploy'a YALNIZ kullanıcı basar; Claude commit→push→doğrula.
- Analiz/eğitim job'ları gnubg/motor degrade iken SAHTE 0.0/boş yazmaz (TransientAnalysisException).
- Yeni ağır job'u canlı kuyruğa SOKMA → ayrı kuyruk (eğitim = `training` kuyruğu, backfill gibi izole).
- ML eğitim kodu/korpus/onnx SİLİNMEZ. Local 8750/8770 UI emekli (silme değil, kullanımdan kaldırma).
- Admin-gated: tüm video eğitim rotaları/sayfaları `admin` middleware + Filament admin.

## Fazlar (A→Z)

### Faz 1 — DB temeli + düzeltme=etiket (deploy'suz, backend)
- `video_jobs` migration: `review_status` (string null), `trained_at` (ts null), `reported_at` (ts null).
- `VideoJob` model: fillable + casts (trained_at/reported_at datetime) + `scopeTrainReady`
  (status=ready + review_status NOT NULL + trained_at NULL) + `markLabeled()`.
- `VideoAnalysisController::correct`: başarılı analizden sonra `review_status='labeled'` yaz.
- (Opsiyonel) son-kullanıcı "hatalı tarama bildir" → `reported_at` (foto ikizi; video İncele admin-only
  olduğundan şimdilik admin düzeltmesi yeterli, reported_at ileriye hazır).
- Test: VideoEgitimLabelTest — correct sonrası review_status='labeled'; trainReady scope doğru süzer.

### Faz 2 — Etiket dışa aktarım + crop üretimi
- `ExportVideoLabels` komutu (`tavla:video-labels-export`): trainReady job'lar → her biri için
  video(optimized ya da orijinal)+geometry+mat_text → python `build_crops` çağrısı (Process, VIDEO_PYTHON,
  YENIMODEL_PATH) → crop+labels çıktısı `storage/video-training/<job>/`. Başarılıda `trained_at=now()`.
- Python köprü: mat_text → gt.json (validate_mat.replay_positions mantığı) → fmgammon_crops.extract.
  (yenimodel'de process_match.py zaten bu zinciri yapıyor; komut onu/çekirdeğini çağırır.)
- Resumable + SAHTE yazma yok (python hata → job atlanır, trained_at yazılmaz, log).
- Test: export komutu trainReady'leri seçer, başarılıda trained_at işaretler, hata'da atlar (python mock).

### Faz 3 — Yeniden eğitim + eval + kurulum
- `RetrainPointReader` komutu (`tavla:video-retrain`): biriken crop'lar → `train_pointreader` →
  yeni `pointreader.onnx` (aday) → `eval_heldout` held-out düello → metrik eşiği geçerse recognition
  servisine kur (onnx değiştir + daemon restart), geçmezse adayı reddet + rapor.
- Eşik altıysa SAHTE kurma yok; mevcut onnx korunur.
- Test: retrain komutu eval metriğini okur, eşik-altı adayı reddeder (python mock).

### Faz 4 — Admin "Video Eğitim" Filament sayfası
- `VideoEgitim` Filament sayfası (EgitimGonderimi ikizi): trainReady sayısı, "Crop Üret"
  (ExportVideoLabels dispatch), "Yeniden Eğit" (RetrainPointReader dispatch), son eval sonucu + onnx sürümü.
- Admin-only. İş kuyruğa (training) atılır, durum gösterilir.

### Faz 5 — Local UI emekliliği + web tek-arayüz teyidi
- `label_server.py` başına DEPRECATED notu (web İncele'ye yönlendir); 8770 kalıntısı zaten yok.
- README/CLAUDE not: eğitim düzeltmeleri artık web Video Analiz İncele'den.
- yenimodel ML kodu (train_pointreader/build_crops/korpus/onnx) KORUNUR — sunucu pipeline onları kullanır.

## Review Focus
- Export: video dosyası optimize edilip orijinal silinmişse (ProcessVideoJob orijinali siler) crop
  kaynağı optimized_path olmalı; yoksa job atlanır (log), patlamaz.
- Retrain: yeni onnx eval eşiğini geçmezse canlı onnx ASLA değişmez (regresyon kalkanı).
- Çoklu eş-zamanlı export/retrain: training kuyruğu tek-worker / WithoutOverlapping → iki retrain çakışmaz.
- mat_text boş/bozuk job trainReady'e düşmemeli (status=ready + mat_text dolu guard).
- Admin-gate: video eğitim komutları/sayfası admin dışına sızmamalı.
