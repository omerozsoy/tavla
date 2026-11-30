<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\NicknameFilter;
use App\Support\Referral;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;

/**
 * Site Ayarları (Ekonomi) — yönetim panelinden düzenlenir. Değerler settings tablosunda tutulur;
 * kod Setting::int(...) ile okur (cache'li). Başlangıç rating, hoşgeldin coin, 6 saatlik ödül
 * (normal/premium), komisyon %.
 */
class SiteSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationLabel = 'Site Ayarları';

    protected static ?string $title = 'Site Ayarları (Ekonomi)';

    protected static ?string $navigationGroup = 'Ayarlar';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.site-settings';

    public ?array $data = [];

    /**
     * Sayfa başlığındaki eylemler. "Sitemap Güncelle": public/sitemap.xml'i yayındaki haberlerle
     * senkronlar (seo:sitemap komutu). Yeni haber yayınlayınca arama motorlarının güncel URL
     * listesini görmesi için elle tetiklenir (deploy'da da koşar ama aradaki yayınlar için pratik).
     */
    protected function getHeaderActions(): array
    {
        return [
            // Açık tüm istemcilere "yeni sürüm var, güncelle" banner'ı gösterir (otomatik DEĞİL).
            // update_nonce'u artırır; istemci (autoUpdate) realtime-config'ten görüp banner açar,
            // kullanıcı "Güncelle"ye basınca taze bundle yüklenir. Yeni frontend'i deploy ETTİKTEN
            // SONRA bas (önce dist canlıya çıksın, sonra kullanıcılar yenilesin).
            Action::make('notifyUpdate')
                ->label('Güncelleme Bildir')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Kullanıcılara güncelleme bildirilsin mi?')
                ->modalDescription('Açık olan tüm kullanıcılar birkaç dakika içinde "yeni sürüm var" banner’ı görür ve "Güncelle"ye basınca sayfa yenilenir. Yeni sürümü (dist) ÖNCE yayına almış olmalısın.')
                ->modalSubmitActionLabel('Bildir')
                ->action(function (): void {
                    Setting::put('update_nonce', Setting::int('update_nonce', 0) + 1);
                    Notification::make()
                        ->title('Güncelleme bildirildi')
                        ->body('Açık kullanıcılar birkaç dakika içinde güncelleme istemini görecek.')
                        ->success()
                        ->send();
                }),
            Action::make('regenerateSitemap')
                ->label('Sitemap Güncelle')
                ->icon('heroicon-o-map')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('Sitemap güncellensin mi?')
                ->modalDescription('Yayındaki haberler public/sitemap.xml ile senkronlanır. Statik sayfa URL’leri zaten sitemap’te; bu işlem yalnız haber URL’lerini günceller.')
                ->modalSubmitActionLabel('Güncelle')
                ->action(function (): void {
                    try {
                        $code = Artisan::call('seo:sitemap');
                        $out = trim(Artisan::output());
                        if ($code === 0) {
                            Notification::make()
                                ->title('Sitemap güncellendi')
                                ->body($out !== '' ? $out : 'public/sitemap.xml yayındaki haberlerle senkronlandı.')
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('Sitemap güncellenemedi')
                                ->body($out !== '' ? $out : 'seo:sitemap komutu hata döndürdü.')
                                ->danger()
                                ->send();
                        }
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Sitemap güncellenemedi')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }

    public function mount(): void
    {
        $this->form->fill([
            'starting_rating' => Setting::int('starting_rating', 1400),
            'welcome_coins' => Setting::int('welcome_coins', 100),
            'reward_normal' => Setting::int('reward_normal', 25),
            'reward_premium' => Setting::int('reward_premium', 50),
            'commission_pct' => Setting::int('commission_pct', 5),
            'bot_match_cost' => Setting::int('bot_match_cost', 10),
            'referral_coins' => Setting::int('referral_coins', Referral::DEFAULT_REWARD),
            'referral_daily_limit' => Setting::int('referral_daily_limit', Referral::DEFAULT_DAILY_LIMIT),
            'pr_min_matches' => Setting::int('pr_min_matches', 5),
            'pr_min_decisions' => Setting::int('pr_min_decisions', 100),
            'gtag_enabled' => Setting::bool('gtag_enabled', false),
            'gtag_id' => Setting::get('gtag_id', ''),
            'super_lig_logo' => Setting::get('super_lig_logo', ''),
            'takimlar_ligi_logo' => Setting::get('takimlar_ligi_logo', ''),
            'banned_nicknames' => NicknameFilter::rawList(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('Üyelik')
                    ->schema([
                        TextInput::make('starting_rating')->label('Başlangıç Rating')
                            ->numeric()->required()->minValue(100)->maxValue(4000)
                            ->helperText('Tüm yeni üyeler bu rating ile başlar (varsayılan 1400).'),
                        TextInput::make('welcome_coins')->label('Hoşgeldin Coin')
                            ->numeric()->required()->minValue(0)->suffix('GC')
                            ->helperText('E-posta doğrulayınca / Google ile girince verilir (kayıtta değil).'),
                        Placeholder::make('welcome_premium_note')->label('Hoşgeldin Premium')
                            ->content('Yeni üyeler 2 Ocak 2027 00:00\'a kadar ücretsiz Premium ile başlar. 31 Aralık 2026\'dan sonra kayıt olana hediye YOK (dönem bitti). Tarihler kodda sabit; değiştirmek için geliştirici + yeni sürüm gerekir.'),
                    ])->columns(2),
                Section::make('6 Saatlik Ödül')
                    ->schema([
                        TextInput::make('reward_normal')->label('Normal kullanıcı')
                            ->numeric()->required()->minValue(0)->suffix('GC'),
                        TextInput::make('reward_premium')->label('Premium üye')
                            ->numeric()->required()->minValue(0)->suffix('GC'),
                    ])->columns(2),
                Section::make('Bahis')
                    ->schema([
                        TextInput::make('commission_pct')->label('Komisyon')
                            ->numeric()->required()->minValue(0)->maxValue(90)->suffix('%')
                            ->helperText('Kazanan stake × (1 − oran) alır; fark platforma (Komisyonlar ledger). 0 = kapalı.'),
                        TextInput::make('bot_match_cost')->label('Yapay Zeka Maç Ücreti')
                            ->numeric()->required()->minValue(0)->suffix('GC')
                            ->helperText('Bota karşı maç başlatma ücreti (peşin kesilir, iade yok). Misafir oynayamaz. 0 = bedava.'),
                    ]),
                Section::make('Arkadaş Davet (Referral)')
                    ->description('Davet et, arkadaşın İLK puanlı online maçını yapınca hem davet eden hem davet edilen bu kadar coin kazanır. 0 = ödül yok.')
                    ->schema([
                        TextInput::make('referral_coins')->label('Davet Ödülü (coin)')
                            ->numeric()->required()->minValue(0)->suffix('GC')
                            ->helperText('Her iki tarafa ayrı ayrı verilir. Varsayılan 5000.'),
                        TextInput::make('referral_daily_limit')->label('Günlük davet limiti')
                            ->numeric()->required()->minValue(0)->maxValue(100)->suffix('mail/gün')
                            ->helperText('Kullanıcı başına günde en fazla kaç davet maili. Resend kotasını korur. Varsayılan 5; 0 = davet gönderimi kapalı.'),
                    ])->columns(2),
                Section::make('PR Sıralaması (Career PR)')
                    ->description('Bir oyuncunun PR Sıralaması leaderboard’una girebilmesi için gereken asgari koşullar. İKİ şart da sağlanmalı.')
                    ->schema([
                        TextInput::make('pr_min_matches')->label('Minimum analiz edilmiş maç')
                            ->numeric()->required()->minValue(1)->maxValue(1000)
                            ->helperText('Varsayılan 10. Tek iyi maçla zirveye çıkmayı engeller.'),
                        TextInput::make('pr_min_decisions')->label('Minimum analiz edilmiş karar')
                            ->numeric()->required()->minValue(1)->maxValue(100000)
                            ->helperText('Varsayılan 200. Yeterli karar örneklemi olmadan sıralamaya girilmez.'),
                    ])->columns(2),
                Section::make('Google Etiketi (gtag.js / Reklam Dönüşümü)')
                    ->description('Google Ads / Analytics ölçüm etiketi. Açıkken tüm sayfalarda gtag.js yüklenir. Kapatınca hiçbir Google script’i yüklenmez.')
                    ->schema([
                        Toggle::make('gtag_enabled')->label('Etiket aktif')
                            ->helperText('Kapalıyken (veya ID boşken) site hiçbir Google ölçüm script’i yüklemez.'),
                        TextInput::make('gtag_id')->label('Etiket kimliği (ID)')
                            ->placeholder('AW-XXXXXXXXXX veya G-XXXXXXXXXX')
                            ->maxLength(120)
                            ->helperText('Google Ads için AW-…, GA4 için G-…. Birden fazla etiketi VİRGÜLLE ayır (örn. AW-123,G-XYZ).'),
                    ])->columns(2),
                Section::make('Lig Logoları')
                    ->description('Süper Lig (/tavlatv-super-lig) ve Takımlar Ligi (/takimlar-ligi) sayfalarındaki büyük logo. Boş bırakılırsa gömülü varsayılan logo gösterilir. PNG önerilir (şeffaf arka plan). Kaydettikten sonra açık istemciler birkaç dakika içinde yeni logoyu görür.')
                    ->schema([
                        FileUpload::make('super_lig_logo')->label('Süper Lig logosu')
                            ->image()->disk('uploads')->directory('league')->visibility('public')
                            ->imagePreviewHeight('120')
                            ->helperText('Varsayılan: gömülü super-lig-logo.png.'),
                        FileUpload::make('takimlar_ligi_logo')->label('Takımlar Ligi logosu')
                            ->image()->disk('uploads')->directory('league')->visibility('public')
                            ->imagePreviewHeight('120')
                            ->helperText('Varsayılan: gömülü takimlar-ligi-logo.png.'),
                    ])->columns(2),
                Section::make('Yasaklı Takma Adlar (Küfür Filtresi)')
                    ->description('Kayıt ve profil düzenlemede takma ad bu listedeki kelimeleri içeremez. Her satıra (veya virgülle) bir kelime yaz. Eşleşme küçük/büyük harf, Türkçe karakter ve 4mk/a.m.k gibi kaçışlara dayanıklıdır (kelime, adın herhangi bir yerinde geçerse engellenir). Boş bırakırsan filtre kapanır.')
                    ->schema([
                        Textarea::make('banned_nicknames')->label('Yasaklı kelimeler')
                            ->rows(8)
                            ->helperText('Her satıra bir kelime. Çok kısa kökler (ör. "am") masum adları da engelleyebilir; net kelimeler tercih et.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();
        foreach (['starting_rating', 'welcome_coins', 'reward_normal', 'reward_premium', 'commission_pct', 'bot_match_cost', 'referral_coins', 'referral_daily_limit', 'pr_min_matches', 'pr_min_decisions'] as $k) {
            if (array_key_exists($k, $data)) {
                Setting::put($k, (int) $data[$k]);
            }
        }
        // Google Etiketi (string id + bool aktif) — int değil.
        if (array_key_exists('gtag_id', $data)) {
            Setting::put('gtag_id', trim((string) $data['gtag_id']));
        }
        if (array_key_exists('gtag_enabled', $data)) {
            Setting::put('gtag_enabled', $data['gtag_enabled'] ? '1' : '0');
        }
        // Lig logoları: uploads diskine göre YOL (örn. "league/abc.png"); boş = gömülü varsayılan.
        foreach (['super_lig_logo', 'takimlar_ligi_logo'] as $k) {
            if (array_key_exists($k, $data)) {
                Setting::put($k, trim((string) $data[$k]));
            }
        }
        // Yasaklı takma ad listesi (satır/virgül ayrık ham metin). Boş = filtre kapalı.
        if (array_key_exists('banned_nicknames', $data)) {
            Setting::put('banned_nicknames', trim((string) $data['banned_nicknames']));
        }
        Notification::make()->title('Site ayarları kaydedildi')->success()->send();
    }
}
