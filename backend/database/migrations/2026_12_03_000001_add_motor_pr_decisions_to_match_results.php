<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Faz-5a Task 1: MotorShadowPrJob'un prFromReviewLog'dan okuduğu havuzlanmış karar sayısını
 * saklar. Kariyer PR backfill (Faz-5b) bu kolonu tüketecek; bu fazda yalnız yazılır.
 * Nullable — henüz motor analizi yapılmamış eski satırlar boş kalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->unsignedInteger('motor_pr_decisions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->dropColumn('motor_pr_decisions');
        });
    }
};
