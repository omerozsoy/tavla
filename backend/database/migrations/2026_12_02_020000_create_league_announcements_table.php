<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lig (Süper Lig) duyurulari: admin lig sayfasindan girilir, lig detay sayfasinda oyunculara
// gosterilir. Turnuva duyurulariyla (tournament_announcements) BIREBIR ayni model; sezona bagli.
// Yeni duyuru gelince istemci zil sesi calar.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('league_announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained('league_seasons')->cascadeOnDelete();
            $table->text('message');
            $table->timestamps();
            $table->index('season_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('league_announcements');
    }
};
