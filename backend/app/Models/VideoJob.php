<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'user_id', 'title', 'winner', 'loser', 'match_length', 'path', 'frame_path',
        'geometry', 'status', 'progress', 'mat_text', 'analysis', 'version', 'match_id', 'error',
    ];

    protected $casts = [
        'geometry' => 'array',
        'analysis' => 'array',
        'match_length' => 'integer',
        'progress' => 'integer',
        'version' => 'integer',
    ];

    protected $attributes = [
        'status' => self::UPLOADED,
        'progress' => 0,
    ];

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
