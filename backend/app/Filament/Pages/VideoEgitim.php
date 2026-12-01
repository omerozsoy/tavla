<?php

namespace App\Filament\Pages;

use App\Jobs\ExportVideoLabelsJob;
use App\Jobs\RetrainPointReaderJob;
use App\Models\VideoJob;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Video Eğitim — point-reader kendini-geliştiren döngüsü tek ekran (foto EgitimGonderimi ikizi).
 * İncele'de düzeltilen (review_status='labeled') + henüz aktarılmamış video'ları sayar.
 *  - "Crop Üret" -> ExportVideoLabelsJob (düzeltmeler -> nokta-crop eğitim seti).
 *  - "Yeniden Eğit" -> RetrainPointReaderJob (crop -> train_pointreader -> eval -> regresyon kalkanı -> kur).
 * Ağır işler training kuyruğunda (HTTP kilitlenmez). Filament paneli zaten admin-gate'li.
 */
class VideoEgitim extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-film';

    protected static ?string $navigationLabel = 'Video Eğitim';

    protected static ?string $title = 'Video Eğitim — Point-Reader';

    protected static ?string $navigationGroup = 'Oyun';

    protected static ?int $navigationSort = 21;

    protected static string $view = 'filament.pages.video-egitim';

    /** Retrain eşiği (held-out dolu-nokta doğruluğu); aday bunun ALTINDA ise kurulmaz. */
    public float $threshold = 0.90;

    public static function pendingCount(): int
    {
        return VideoJob::query()->trainReady()->count();
    }

    public static function getNavigationBadge(): ?string
    {
        $n = static::pendingCount();

        return $n > 0 ? (string) $n : null;
    }

    public function stats(): array
    {
        return [
            'pending' => static::pendingCount(),
            'trained' => VideoJob::query()->where('review_status', 'labeled')->whereNotNull('trained_at')->count(),
        ];
    }

    /** Eğitime-hazır (bekleyen) düzeltilmiş video'lar. */
    public function rows(): array
    {
        return VideoJob::query()->trainReady()->with('user:id,nickname')
            ->latest('id')->limit(500)
            ->get(['id', 'user_id', 'title', 'match_length', 'version'])
            ->map(fn (VideoJob $j) => [
                'id' => $j->id,
                'user' => $j->user?->nickname ?? '—',
                'title' => $j->title ?: '—',
                'len' => (int) $j->match_length,
                'version' => (int) $j->version,
            ])->all();
    }

    /** Düzeltmeleri nokta-crop eğitim setine dök (kuyrukta). Boşsa NOOP. */
    public function cropUret(): void
    {
        if (static::pendingCount() === 0) {
            Notification::make()->warning()->title('Crop üretilecek düzeltilmiş video yok')->send();

            return;
        }
        ExportVideoLabelsJob::dispatch();
        Notification::make()->success()->title('Crop üretimi kuyruğa alındı')
            ->body('training kuyruğunda çalışır; bitince video\'lar "aktarıldı" olur.')->send();
    }

    /** Point-reader'ı yeniden eğit (kuyrukta). Regresyon kalkanı: aday canlıdan iyi + eşik üstü ise kurulur. */
    public function retrain(): void
    {
        RetrainPointReaderJob::dispatch((float) $this->threshold);
        Notification::make()->success()->title('Yeniden eğitim kuyruğa alındı')
            ->body('Aday onnx canlıdan iyi + eşik üstü ise kurulur (yoksa canlı korunur).')->persistent()->send();
    }
}
