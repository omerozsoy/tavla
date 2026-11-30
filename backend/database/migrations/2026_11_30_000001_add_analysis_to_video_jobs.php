<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('video_jobs', function (Blueprint $table) {
            $table->longText('analysis')->nullable()->after('mat_text'); // gnubg review (hint) cache
            $table->unsignedInteger('version')->default(1)->after('analysis'); // düzeltme sürümü
        });
    }

    public function down(): void
    {
        Schema::table('video_jobs', function (Blueprint $table) {
            $table->dropColumn(['analysis', 'version']);
        });
    }
};
