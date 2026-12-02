<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Video Analiz menü öğesi: pages.ts kataloğuna sonradan eklendi ama menu_items (DB-driven sol menü)
// tablosuna sync EDİLMEMİŞTİ -> "Analiz" grubunda görünmüyordu (kardeşleri photoAnalysis/analyzer/
// matAnalyzer/blunders/matchHistory'nin satırı vardı). Idempotent satır ekle (visible=1, group=tools,
// sort=10 -> Foto Analiz'in hemen ardı). Admin-only görünürlük FRONTEND aksiyon-gate'iyle korunur
// (misafire çıkmaz). Mevcut 09_18/09_24 "sync menu catalog" migration'larının aynı deseni.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menu_items')) {
            return;
        }
        // Zaten varsa DOKUNMA (canlıda elle eklenmişti) -> yalnız yoksa ekle.
        if (DB::table('menu_items')->where('key', 'videoAnaliz')->exists()) {
            return;
        }
        DB::table('menu_items')->insert([
            'key' => 'videoAnaliz',
            'group' => 'tools',
            'visible' => 1,
            'sort' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('menu_items')) {
            // Yalnız bu migration'ın eklediği katalog öğesini kaldır (admin-custom öğelere dokunma).
            DB::table('menu_items')->where('key', 'videoAnaliz')->where('custom', 0)->delete();
        }
    }
};
