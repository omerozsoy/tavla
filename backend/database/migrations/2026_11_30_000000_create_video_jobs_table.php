<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->string('winner')->nullable();
            $table->string('loser')->nullable();
            $table->unsignedTinyInteger('match_length');      // tek sayi 1-25 (controller dogrular)
            $table->string('path');                            // yuklenen video (local disk)
            $table->string('frame_path')->nullable();          // geometri oturtma karesi
            $table->json('geometry')->nullable();              // aligner JSON
            $table->string('status')->default('uploaded');     // uploaded|fitted|queued|processing|review|ready|failed
            $table->unsignedTinyInteger('progress')->default(0);
            $table->longText('mat_text')->nullable();          // uretilen .mat
            $table->unsignedBigInteger('match_id')->nullable();// analiz sonucu maci (opsiyonel)
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_jobs');
    }
};
