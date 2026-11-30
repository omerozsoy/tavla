<?php

namespace Tests\Feature;

use App\Filament\Resources\VideoJobResource\Pages\ListVideoJobs;
use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

// "Video İşleri" logu: bir iş varken liste render edilmeli (status badge color() closure
// $state param adı olmazsa Filament enjekte edemez -> 500). Filtre: status.
class VideoJobResourceTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->forceFill(['is_admin' => true])->save();

        return $u;
    }

    public function test_list_renders_video_jobs(): void
    {
        $admin = $this->admin();
        $owner = User::factory()->create();
        $job = VideoJob::create([
            'user_id' => $owner->id, 'match_length' => 7, 'path' => 'x.mp4',
            'status' => VideoJob::FAILED, 'error' => 'transcribe patladı',
        ]);

        Livewire::actingAs($admin)->test(ListVideoJobs::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$job]);
    }
}
