<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('video_jobs', function (Blueprint $table) {
            // Editörün düzenleyeceği kaynak turlar [{p,d,m,t}] (t=saniye); hamle↔tur eşlemesi + video senkron.
            $table->json('turns')->nullable()->after('mat_text');
        });
    }

    public function down(): void
    {
        Schema::table('video_jobs', function (Blueprint $table) {
            $table->dropColumn('turns');
        });
    }
};
