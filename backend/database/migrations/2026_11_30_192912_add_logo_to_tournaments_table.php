<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Turnuvaya özel logo (düzenleyen kurumdan BAĞIMSIZ). Admin panelden yüklenir (uploads diski,
// çıplak yol); frontend /uploads/ ile önekler. Düzenleyen kurum adının yanında gösterilir.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->string('logo')->nullable()->after('organizer_id');
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('logo');
        });
    }
};
