<?php

namespace App\Providers;

use App\Jobs\MotorShadowPrJob;
use App\Jobs\WarmMatchAnalysisJob;
use App\Support\Alert;
use App\Support\Brand;
use App\Support\ImageOptimizer;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A-32: panel görsel yüklemeleri yalnız raster türler. FileUpload::image() "image/*" kabul eder
        // (SVG dahil); /uploads aynı kökenden servis edildiği için betik içeren SVG diğer yöneticilerin
        // oturumunda çalışabilirdi. Kural EK'tir (->image() sonrası da geçerli).
        FileUpload::configureUsing(
            fn (FileUpload $c) => $c->rule('mimes:png,jpg,jpeg,webp,gif')
        );
        // Panel görsel yüklemelerini otomatik küçült: alanda ->optimizeOnUpload('dir') çağrılınca
        // yüklenen görsel ≤1920px WebP'ye (~2 MB -> ~150 KB) sıkıştırılıp saklanır (sayfalar hızlanır;
        // og:image JPEG'e SeoMeta::ogVariant çevirir). GD yoksa/hata olursa orijinal (ImageOptimizer
        // fallback) -> yükleme KIRILMAZ. TAHTA (BoardDesign) alanlarına EKLENMEZ: hassas şeffaflık/kırpma.
        FileUpload::macro('optimizeOnUpload', function (string $dir, int $maxW = 1920, int $quality = 82) {
            /** @var FileUpload $this */
            return $this->saveUploadedFileUsing(fn (TemporaryUploadedFile $file) => app(ImageOptimizer::class)
                ->store($file, 'uploads', $dir, $maxW, $quality));
        });
        // SPONSOR LOGOLARI vb.: yüklenen görseli SABİT KARE şeffaf tuvale ortalar (contain, normalize)
        // -> tüm logolar eşit boyutta görünür. Alanda ->padOnUpload('sponsor') çağrılır.
        FileUpload::macro('padOnUpload', function (string $dir, int $size = 400, float $innerPct = 0.9) {
            /** @var FileUpload $this */
            return $this->saveUploadedFileUsing(fn (TemporaryUploadedFile $file) => app(ImageOptimizer::class)
                ->storePadded($file, 'uploads', $dir, $size, $innerPct));
        });
        // Livewire gecici yukleme klasorunu garanti et. Windows'ta klasor yoksa
        // "klasor olustur -> hemen boyut oku" yarisi Flysystem'de
        // "Unable to retrieve the file_size for livewire-tmp/..." hatasi veriyordu.
        // Klasor onceden varsa yaris olmaz; dosya yuklemeleri sorunsuz calisir.
        $lwTmp = storage_path('app/private/livewire-tmp');
        if (! is_dir($lwTmp)) {
            @mkdir($lwTmp, 0775, true);
        }

        // QUEUE WORKER CANLILIK (heartbeat): worker HER döngüde (iş olsun olmasın) cache'e zaman
        // damgası bırakır. ServiceStatus paneli bunu okur -> backfill'de yüzlerce iş birikse bile
        // "en eski iş > 90sn" YANLIŞ-alarmı yerine gerçek süreç canlılığına bakar (worker ölürse
        // heartbeat bayatlar -> kırmızı). looping her worker turunda (~sleep aralığı) tetiklenir.
        Queue::looping(function () {
            try {
                Cache::put('queue:worker:heartbeat', time(), now()->addMinutes(10));
            } catch (\Throwable $e) {
                // best-effort (cache down ise sessiz geç)
            }
        });

        // AKSAMA UYARISI: herhangi bir arka plan job'ı BAŞARISIZ olursa (PR/Şans analizi, ödeme
        // sonrası işler vb.) admin'e e-posta + WhatsApp. Merkezi -> tek yerden tüm job'lar kapsanır.
        // Spam-önleyici: 15 dk'da bir (tekil job hatası yağmuru olmasın). Alert kanalları ayarsızsa
        // yalnız loglar. \App\Support\Alert = 'her aşama' için ortak hook.
        Queue::failing(function ($event) {
            try {
                $job = method_exists($event->job, 'resolveName') ? $event->job->resolveName() : 'job';
                // BEST-EFFORT job'ları ATLA (cache'ten ÖNCE -> gerçek job hatasının 15dk alarm penceresini
                // TÜKETMESİNler). WarmMatchAnalysisJob yalnız gnubg cache'i ısıtır, PR'ı YAZMAZ; gnubg
                // restart/yavaşlamasında WithoutOverlapping kilidi 2dk'yı aşınca retryUntil expire ->
                // MaxAttempts ile düşer (BEKLENEN + zararsız; maç-sonu job telafi eder). deploy.sh gnubg
                // restart'ında toplu düşüp alarm spam'i yapıyordu -> bu job'ın başarısızlığı alarm DEĞİL.
                if ($job === WarmMatchAnalysisJob::class) {
                    return;
                }
                // MotorShadowPrJob: motor down/başarısız -> tries=1, sessiz no-op (best-effort).
                // Motor kapalıyken her admin maçında alarm spam'i yapmasın.
                if ($job === MotorShadowPrJob::class) {
                    return;
                }
                if (Cache::get('alert:jobfail:last')) {
                    return; // 15 dk penceresi -> bastır
                }
                Cache::put('alert:jobfail:last', time(), now()->addMinutes(15));
                $err = $event->exception ? (string) $event->exception->getMessage() : 'bilinmiyor';
                $err = preg_replace(
                    '/(bearer\s+|(?:token|password|secret|authorization|api_key)=)[^\s&]+/i',
                    '$1[REDACTED]',
                    $err
                ) ?: 'redacted-error';
                Alert::send("🔴 Arka plan işi BAŞARISIZ: {$job}\n{$err}", 'TavlaTV — Job Hatası');
            } catch (\Throwable $e) {
                // uyarı mekanizması hiçbir job akışını bozmasın
            }
        });

        // Marka adi .env'den gelir (APP_NAME=TavlaTv). E-posta basligi/altbilgisi
        // config('app.name') kullanir; ayrica e-posta govdeleri asagida Turkcelestirildi.

        // Tum Filament tablolarinda sayfalama: en az 50 (ilk giriste 50), sonra 100/200/300/Tumu
        Table::configureUsing(function (Table $table) {
            $table->paginationPageOptions([50, 100, 200, 300, 'all'])
                ->defaultPaginationPageOption(50);
        });

        // Filament tarih seciciler: Turkce gun.ay.yil formati + takvim (native degil)
        DatePicker::configureUsing(fn (DatePicker $c) => $c->native(false)->displayFormat('d.m.Y')->locale('tr')->firstDayOfWeek(1));
        // SAAT DILIMI: veritabani UTC kalir (app.timezone). Admin paneli Turkiye saatiyle GOSTERIR ve
        // GIRILENI Turkiye saati kabul edip UTC'ye cevirerek kaydeder. Eskiden panel UTC gosteriyordu ->
        // saatler 3 saat geri gorunuyor, "20:00" yazilan turnuva sitede 23:00'te basliyordu.
        DateTimePicker::configureUsing(fn (DateTimePicker $c) => $c->native(false)->displayFormat('d.m.Y H:i')->locale('tr')->firstDayOfWeek(1)->timezone('Europe/Istanbul'));
        TextColumn::configureUsing(fn (TextColumn $c) => $c->timezone('Europe/Istanbul'));
        TextEntry::configureUsing(fn (TextEntry $c) => $c->timezone('Europe/Istanbul'));

        // Çoklu-domain: e-posta linkleri + dili ZİYARET EDİLEN markaya göre (request host).
        // tavlatv.com -> Türkçe/TavlaTV; gammontv.com -> İngilizce/GammonTV. CLI/kuyruk -> varsayılan.
        $brandBase = static function (): string {
            $b = Brand::current();

            return rtrim((string) ($b['origin'] ?? config('app.frontend_url', 'https://www.tavlatv.com')), '/');
        };

        // Sifre sifirlama linki SPA'ya (kok sayfaya) gitsin — marka domaininde.
        ResetPassword::createUrlUsing(function ($notifiable, string $token) use ($brandBase) {
            $email = urlencode($notifiable->getEmailForPasswordReset());

            return "{$brandBase()}/sifre-sifirla?token={$token}&email={$email}";
        });

        // E-posta dogrulama e-postasi: markali HTML sablon (logo + terracotta), marka diliyle.
        VerifyEmail::toMailUsing(function ($notifiable, string $url) {
            $b = Brand::current();
            $en = ($b['locale'] ?? 'tr') === 'en';
            $name = (string) ($b['name'] ?? 'TavlaTV');

            return (new MailMessage)
                ->subject($en ? "{$name} — Verify Your Email" : "{$name} — E-posta Adresini Doğrula")
                ->view('emails.message', ['brand' => $b] + ($en ? [
                    'heading' => 'Hello!',
                    'intro' => "Verify your email address to activate your {$name} account. Click the button below.",
                    'buttonText' => 'Verify Email Address',
                    'url' => $url,
                    'outro' => 'If you did not create an account, you can safely ignore this email.',
                ] : [
                    'heading' => 'Merhaba!',
                    'intro' => "{$name} hesabını etkinleştirmek için e-posta adresini doğrula. Aşağıdaki butona tıkla.",
                    'buttonText' => 'E-posta Adresini Doğrula',
                    'url' => $url,
                    'outro' => 'Bir hesap oluşturmadıysan bu e-postayı yok sayabilirsin.',
                ]));
        });

        // Sifre sifirlama e-postasi: markali HTML sablon, marka diliyle.
        ResetPassword::toMailUsing(function ($notifiable, string $token) use ($brandBase) {
            $b = Brand::current();
            $en = ($b['locale'] ?? 'tr') === 'en';
            $name = (string) ($b['name'] ?? 'TavlaTV');
            $email = urlencode($notifiable->getEmailForPasswordReset());
            $url = "{$brandBase()}/sifre-sifirla?token={$token}&email={$email}";

            return (new MailMessage)
                ->subject($en ? "{$name} — Password Reset" : "{$name} — Şifre Sıfırlama")
                ->view('emails.message', ['brand' => $b] + ($en ? [
                    'heading' => 'Hello!',
                    'intro' => "We received a password reset request for your {$name} account. Click the button below to set a new password.",
                    'buttonText' => 'Reset Password',
                    'url' => $url,
                    'outro' => 'This link expires after a while. If you did not request this, no action is needed.',
                ] : [
                    'heading' => 'Merhaba!',
                    'intro' => "{$name} hesabın için şifre sıfırlama isteği aldık. Aşağıdaki butona tıklayarak yeni şifreni belirle.",
                    'buttonText' => 'Şifreyi Sıfırla',
                    'url' => $url,
                    'outro' => 'Bu bağlantı bir süre sonra geçersiz olur. Bu isteği sen yapmadıysan herhangi bir şey yapmana gerek yok.',
                ]));
        });
    }
}
