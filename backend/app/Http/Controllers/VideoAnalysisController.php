<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessVideoJob;
use App\Models\VideoJob;
use App\Services\GnuBg\GnuBgClient;
use App\Support\MatFromLog;
use App\Support\VideoFrame;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class VideoAnalysisController extends Controller
{
    /** Video yükle -> kaydet + ffmpeg kare çıkar -> VideoJob (geometri oturtmaya hazır). */
    public function store(Request $request, VideoFrame $frame)
    {
        $data = $request->validate([
            'video' => [
                'required', 'file',
                'mimetypes:video/mp4,video/x-msvideo,video/quicktime,video/x-matroska',
                'max:512000',   // 500 MB (KB cinsi)
            ],
            'match_length' => [
                'required', 'integer', 'between:1,25',
                function (string $attr, mixed $value, \Closure $fail) {
                    if ((int) $value % 2 === 0) {
                        $fail('Maç uzunluğu tek sayı olmalı (1–25).');
                    }
                },
            ],
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'winner' => ['sometimes', 'nullable', 'string', 'max:60'],
            'loser' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        $path = $request->file('video')->store('video-analysis', 'local');
        $framePath = $frame->extract(Storage::disk('local')->path($path));

        $job = VideoJob::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'] ?? null,
            'winner' => $data['winner'] ?? null,
            'loser' => $data['loser'] ?? null,
            'match_length' => $data['match_length'],
            'path' => $path,
            'frame_path' => $framePath,
            'status' => VideoJob::UPLOADED,
        ]);

        return response()->json([
            'id' => $job->id,
            'status' => $job->status,
            'frame_url' => $framePath ? "/api/video/{$job->id}/frame" : null,
        ], 201);
    }

    /** Kullanıcının video işleri (geçmiş sekmesi). */
    public function index(Request $request)
    {
        $jobs = VideoJob::forUser($request->user())->latest()
            ->get(['id', 'title', 'winner', 'loser', 'match_length', 'status', 'progress', 'match_id', 'created_at']);

        return response()->json(['jobs' => $jobs]);
    }

    /** Tek işin durumu (poll). */
    public function show(Request $request, VideoJob $videoJob)
    {
        $this->authorizeOwner($request, $videoJob);

        return response()->json($videoJob->only([
            'id', 'title', 'match_length', 'status', 'progress', 'match_id', 'mat_text', 'turns', 'analysis', 'version', 'error',
        ]));
    }

    /** Geometri oturtma karesi (görsel). */
    public function frame(Request $request, VideoJob $videoJob)
    {
        $this->authorizeOwner($request, $videoJob);
        abort_unless($videoJob->frame_path && Storage::disk('local')->exists($videoJob->frame_path), 404);

        return response()->file(Storage::disk('local')->path($videoJob->frame_path));
    }

    /** Geometriyi kaydet -> işleme kuyruğuna al. */
    public function geometry(Request $request, VideoJob $videoJob)
    {
        $this->authorizeOwner($request, $videoJob);
        // Idempotentlik: yalnız oturtmaya hazır (UPLOADED/FITTED) veya başarısız (yeniden dene) işe
        // geometri gönderilebilir. Zaten kuyrukta/işlenen/biten işe YENİDEN dispatch = ağır python
        // pipeline'ının İKİ KEZ koşması (çift-işleme) -> 409.
        abort_unless(
            in_array($videoJob->status, [VideoJob::UPLOADED, VideoJob::FITTED, VideoJob::FAILED], true),
            409,
        );
        $data = $request->validate(['geometry' => ['required', 'array']]);

        $videoJob->update(['geometry' => $data['geometry'], 'status' => VideoJob::QUEUED, 'error' => null]);
        ProcessVideoJob::dispatch($videoJob->id)->onQueue('video');

        return response()->json(['status' => $videoJob->status]);
    }

    /** .mat'i gnubg ile analiz et -> hint sakla + READY (düzelt-döngüsünün "incele" tarafı). */
    public function analyze(Request $request, VideoJob $videoJob, GnuBgClient $gnubg)
    {
        $this->authorizeOwner($request, $videoJob);
        abort_if(blank($videoJob->mat_text), 422, 'Analiz edilecek .mat yok.');

        // Zaten analiz edilmiş (READY + cached hint) -> gnubg'yi BOŞA koşturma, cache'i döndür.
        if ($videoJob->status === VideoJob::READY && ! blank($videoJob->analysis)) {
            return response()->json(['status' => $videoJob->status, 'analysis' => $videoJob->analysis]);
        }

        return $this->analyzeNow($videoJob, $gnubg);
    }

    /** İnceleme düzeltmesi: düzeltilmiş turlar -> .mat yeniden üret -> sürüm +1 -> yeniden analiz. */
    public function correct(Request $request, VideoJob $videoJob, GnuBgClient $gnubg)
    {
        $this->authorizeOwner($request, $videoJob);
        $data = $request->validate([
            'turns' => ['required', 'array', 'min:1'],
            'turns.*.p' => ['required', 'string'],
            'turns.*.d' => ['sometimes', 'nullable', 'string'],
            'turns.*.m' => ['sometimes', 'nullable', 'string'],
            'turns.*.t' => ['sometimes', 'nullable', 'numeric'],
            'turns.*.k' => ['sometimes', 'nullable', 'string'],
            'turns.*.s' => ['sometimes', 'nullable', 'integer'],
        ]);

        $mat = MatFromLog::build($data['turns'], [
            'matchLength' => (int) $videoJob->match_length,
            'whiteName' => $videoJob->winner ?: 'Beyaz',
            'blackName' => $videoJob->loser ?: 'Siyah',
        ]);

        // Düzenlenen turlar KAYNAK -> sakla ki reload'da edit + video-senkron (t) korunsun.
        // Admin düzeltmesi = insan-onaylı EĞİTİM ETİKETİ -> review_status='labeled' (trainReady kapsamı).
        // trained_at'ı SIFIRLA: yeni düzeltme eski crop'ları geçersiz kılar -> yeniden aktarılsın.
        $videoJob->update([
            'turns' => $data['turns'],
            'mat_text' => $mat,
            'analysis' => null,
            'status' => VideoJob::REVIEW,
            'version' => (int) $videoJob->version + 1,
            'review_status' => 'labeled',
            'trained_at' => null,
        ]);

        return $this->analyzeNow($videoJob, $gnubg);
    }

    /** gnubg reviewMatch -> başarılıysa hint sakla + READY; degrade ise SAHTE yazmadan 503 (geçici). */
    private function analyzeNow(VideoJob $videoJob, GnuBgClient $gnubg)
    {
        $review = $gnubg->reviewMatch((string) $videoJob->mat_text, 2);

        // gnubg düşük/erişilemez -> sahte 0.0 YAZMA (backend kuralı); REVIEW kalsın, çağıran sonra dener.
        if (! is_array($review) || ($review['ok'] ?? true) === false || empty($review)) {
            return response()->json(['error' => 'analysis-unavailable'], 503);
        }

        $videoJob->update(['analysis' => $review, 'status' => VideoJob::READY]);

        // NOT: ham video budama artık burada DEĞİL -> ProcessVideoJob transkript sonrası 720p optimize
        // kopyayı üretip orijinali budar; optimize kopya inceleme oynatıcısı için TUTULUR.

        return response()->json(['status' => $videoJob->status, 'analysis' => $review]);
    }

    /** Optimize videonun imzalı geçici URL'i (inceleme oynatıcısı). <video> Bearer taşıyamaz -> imza. */
    public function mediaUrl(Request $request, VideoJob $videoJob)
    {
        $this->authorizeOwner($request, $videoJob);
        abort_if(blank($videoJob->optimized_path), 404, 'Video hazır değil.');

        return response()->json([
            'url' => URL::temporarySignedRoute('video.media', now()->addHours(2), ['videoJob' => $videoJob->id]),
        ]);
    }

    /** Optimize videoyu Range (seek) destekli servis et; yetki imzadadır ('signed' middleware). */
    public function media(VideoJob $videoJob)
    {
        abort_if(blank($videoJob->optimized_path) || ! Storage::disk('local')->exists($videoJob->optimized_path), 404);

        // BinaryFileResponse Range'i otomatik işler (faststart kopya -> akıcı seek).
        return response()->file(Storage::disk('local')->path($videoJob->optimized_path));
    }

    /** Sadece kendi kaydına erişim (başka hesabın işine 403). */
    private function authorizeOwner(Request $request, VideoJob $videoJob): void
    {
        abort_unless($request->user()->id === $videoJob->user_id, 403);
    }
}
