<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MotorShadowMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_motor_pr_columns_exist_after_migration(): void
    {
        $columns = [
            'motor_pr',
            'motor_checker_pr',
            'motor_cube_pr',
            'motor_opponent_pr',
            'motor_opponent_checker_pr',
            'motor_opponent_cube_pr',
            'motor_pr_at',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('match_results', $column),
                "Column match_results.{$column} does not exist"
            );
        }
    }

    public function test_config_defaults(): void
    {
        $this->assertSame('', config('gnubg.motor_url'));
        $this->assertFalse(config('gnubg.motor_shadow'));
        $this->assertTrue(config('gnubg.motor_shadow_admin_only'));
    }
}
