<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Video eğitim döngüsü: İncele düzeltmesi = eğitim etiketi. review_status (labeled/..), trained_at
// (crop'a aktarıldı), reported_at (son-kullanıcı "hatalı tarama bildir", ileriye hazır). Foto ikizi.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('video_jobs', function (Blueprint $table) {
            $table->string('review_status')->nullable()->after('version');
            $table->timestamp('trained_at')->nullable()->after('review_status');
            $table->timestamp('reported_at')->nullable()->after('trained_at');
        });
    }

    public function down(): void
    {
        Schema::table('video_jobs', function (Blueprint $table) {
            $table->dropColumn(['review_status', 'trained_at', 'reported_at']);
        });
    }
};
