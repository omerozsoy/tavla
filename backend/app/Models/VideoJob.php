<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Video Maç Analizi işi (TrackGammon 1:1): yüklenen fiziksel-tahta videosu -> geometri -> .mat -> analiz.
 * status akışı: uploaded -> fitted -> queued -> processing -> review -> ready (hata: failed).
 */
class VideoJob extends Model
{
    public const UPLOADED = 'uploaded';

    public const FITTED = 'fitted';

    public const QUEUED = 'queued';

    public const PROCESSING = 'processing';

    public const REVIEW = 'review';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected $fillable = [
        'user_id', 'title', 'winner', 'loser', 'match_length', 'path', 'frame_path', 'optimized_path',
        'geometry', 'status', 'progress', 'mat_text', 'turns', 'analysis', 'version', 'match_id', 'error',
        'review_status', 'trained_at', 'reported_at',
    ];

    protected $casts = [
        'geometry' => 'array',
        'turns' => 'array',
        'analysis' => 'array',
        'match_length' => 'integer',
        'progress' => 'integer',
        'version' => 'integer',
        'trained_at' => 'datetime',
        'reported_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => self::UPLOADED,
        'progress' => 0,
    ];

    /** Satır silininde yüklenen video + geometri karesi dosyalarını da temizle (disk sızıntısı önleme). */
    protected static function booted(): void
    {
        static::deleting(function (VideoJob $job) {
            foreach ([$job->path, $job->optimized_path, $job->frame_path] as $rel) {
                if ($rel && Storage::disk('local')->exists($rel)) {
                    Storage::disk('local')->delete($rel);
                }
            }
        });
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * Eğitime hazır: İncele'de admin düzeltti (review_status='labeled') + henüz crop'a aktarılmadı
     * (trained_at null). Etiket kaynağı = mat_text (correct her zaman doldurur) + geometry + video.
     * ExportVideoLabels bunları işler. (Foto PhotoAnalysis::scopeTrainReady ikizi.)
     */
    public function scopeTrainReady(Builder $query): Builder
    {
        return $query->where('review_status', 'labeled')->whereNull('trained_at');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
