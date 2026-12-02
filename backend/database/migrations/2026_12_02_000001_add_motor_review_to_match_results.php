<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TavlaTV motor reviewMatch sonucunu önbelleğe alır — gnubg_review'ün motor ikizi.
 * Nullable → eski/henüz işlenmemiş maçlar boş kalır. ADD-ONLY: mevcut kolonlara dokunulmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->longText('motor_review')->nullable();     // reviewMatch sonucu (JSON)
            $table->timestamp('motor_review_at')->nullable(); // ne zaman önbelleklendi
        });
    }

    public function down(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->dropColumn(['motor_review', 'motor_review_at']);
        });
    }
};
