<?php

namespace Tests\Feature;

use App\Filament\Resources\MatchResultResource;
use App\Filament\Resources\MatchResultResource\Pages\ListMatchResults;
use App\Models\MatchResult;
use App\Models\User;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MotorShadowReportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * motor_pr is not in $fillable (written by job via update()) — set it via DB after create.
     */
    private function makeMatchResult(array $attrs = []): MatchResult
    {
        $owner = User::factory()->create(['is_admin' => true]);

        $motorPr = $attrs['motor_pr'] ?? null;
        $gnubgPr = $attrs['gnubg_pr'] ?? null;
        unset($attrs['motor_pr'], $attrs['gnubg_pr']);

        $mr = MatchResult::create(array_merge([
            'user_id' => $owner->id,
            'won' => true,
            'opponent_rating' => 1600,
            'rating_before' => 1800,
            'rating_after' => 1850,
            'delta' => 50,
        ], $attrs));

        // Bypass $fillable — matches how the job writes these columns.
        DB::table('match_results')->where('id', $mr->id)->update(array_filter([
            'motor_pr' => $motorPr,
            'gnubg_pr' => $gnubgPr,
        ], fn ($v) => $v !== null));

        return $mr->fresh();
    }

    public function test_command_exits_zero_with_no_data(): void
    {
        $this->artisan('tavla:motor-shadow-report')
            ->assertExitCode(0);
    }

    public function test_command_reports_rows_and_summary(): void
    {
        $this->makeMatchResult(['gnubg_pr' => 4.0,  'motor_pr' => 3.5]);
        $this->makeMatchResult(['gnubg_pr' => 2.0,  'motor_pr' => 2.8]);
        $this->makeMatchResult(['gnubg_pr' => 6.0,  'motor_pr' => 6.0]);
        // null motor_pr — must be excluded
        $this->makeMatchResult(['gnubg_pr' => 5.0,  'motor_pr' => null]);
        // null gnubg_pr — must be excluded
        $this->makeMatchResult(['gnubg_pr' => null,  'motor_pr' => 3.0]);

        $this->artisan('tavla:motor-shadow-report')
            ->expectsOutputToContain('3 maç')  // row count in summary
            ->expectsOutputToContain('Δ')      // header / summary line
            ->assertExitCode(0);
    }

    public function test_command_output_contains_mean_delta(): void
    {
        $this->makeMatchResult(['gnubg_pr' => 4.0, 'motor_pr' => 2.0]);  // |Δ|=2
        $this->makeMatchResult(['gnubg_pr' => 2.0, 'motor_pr' => 4.0]);  // |Δ|=2

        // mean |Δ| = 2.00
        $this->artisan('tavla:motor-shadow-report')
            ->expectsOutputToContain('2.00')
            ->assertExitCode(0);
    }

    /** Filament resource declares a motor_pr column in its table definition. */
    public function test_filament_resource_has_motor_pr_column(): void
    {
        $columns = collect(MatchResultResource::table(
            Table::make(
                new ListMatchResults
            )
        )->getColumns());

        $names = $columns->keys();

        $this->assertContains('motor_pr', $names->all());
    }
}
