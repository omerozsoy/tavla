<?php

namespace Tests\Feature;

use App\Filament\Pages\VideoEgitim;
use App\Jobs\ExportVideoLabelsJob;
use App\Jobs\RetrainPointReaderJob;
use App\Models\User;
use App\Models\VideoJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

// Video eğitim döngüsü Faz-4: admin Filament "Video Eğitim" sayfası. Eğitime-hazır (labeled & henüz
// aktarılmamış) sayar; "Crop Üret" ExportVideoLabelsJob, "Yeniden Eğit" RetrainPointReaderJob'u
// training kuyruğuna atar (ağır iş HTTP'yi kilitlemez). Boşken crop üretimi NOOP.
class VideoEgitimPageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function labeled(array $extra = []): VideoJob
    {
        return VideoJob::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'match_length' => 7, 'path' => 'x.mp4', 'mat_text' => ' 7 point match',
            'status' => VideoJob::REVIEW, 'review_status' => 'labeled',
        ], $extra));
    }

    public function test_pending_counts_only_train_ready(): void
    {
        $this->labeled();                              // hazır
        $this->labeled(['trained_at' => now()]);       // aktarılmış -> sayılmaz
        VideoJob::create(['user_id' => User::factory()->create()->id, 'match_length' => 7, 'path' => 'y.mp4', 'status' => VideoJob::REVIEW]); // etiketsiz

        $this->assertSame(1, VideoEgitim::pendingCount());
    }

    public function test_crop_uret_dispatches_export_job(): void
    {
        Queue::fake();
        $this->labeled();

        Livewire::actingAs($this->admin())->test(VideoEgitim::class)->call('cropUret');

        Queue::assertPushed(ExportVideoLabelsJob::class);
    }

    public function test_crop_uret_noop_when_empty(): void
    {
        Queue::fake();

        Livewire::actingAs($this->admin())->test(VideoEgitim::class)->call('cropUret');

        Queue::assertNotPushed(ExportVideoLabelsJob::class);
    }

    public function test_retrain_dispatches_job(): void
    {
        Queue::fake();

        Livewire::actingAs($this->admin())->test(VideoEgitim::class)->set('threshold', 0.9)->call('retrain');

        Queue::assertPushed(RetrainPointReaderJob::class);
    }
}
