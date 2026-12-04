<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analiz-sonrası başarım değerlendirmesi (StatsUpdater::applyAnalysis) bir maç için TEK kez çalışsın:
 * PR job retry/heal/re-review ile tekrar koşar -> sayaçlar (analysis_count/clean_matches) çift artmasın.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->timestamp('achievements_analyzed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->dropColumn('achievements_analyzed_at');
        });
    }
};
