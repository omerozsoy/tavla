<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Tek lig (Süper Lig) duyurusu. Admin lig sayfasindan girilir, lig detayinda gosterilir.
// TournamentAnnouncement ile BIREBIR ayni sozlesme; sezona (league_seasons) bagli.
class LeagueAnnouncement extends Model
{
    protected $fillable = ['season_id', 'message'];

    public function season(): BelongsTo
    {
        return $this->belongsTo(LeagueSeason::class, 'season_id');
    }
}
