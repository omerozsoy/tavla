<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TavlaTV Motor (Faz 3) shadow PR: yeni motorun hesapladığı PR'ı ayrı kolonlarda saklar
 * (gnubg ve client PR'ına DOKUNMADAN). Nullable -> eski/analiz-yok kayıtlar etkilenmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->float('motor_pr')->nullable();
            $table->float('motor_checker_pr')->nullable();
            $table->float('motor_cube_pr')->nullable();
            $table->float('motor_opponent_pr')->nullable();
            $table->float('motor_opponent_checker_pr')->nullable();
            $table->float('motor_opponent_cube_pr')->nullable();
            $table->timestamp('motor_pr_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('match_results', function (Blueprint $table) {
            $table->dropColumn([
                'motor_pr',
                'motor_checker_pr',
                'motor_cube_pr',
                'motor_opponent_pr',
                'motor_opponent_checker_pr',
                'motor_opponent_cube_pr',
                'motor_pr_at',
            ]);
        });
    }
};
