<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TournamentScheduleResource\Pages;
use App\Models\Tournament;
use App\Models\TournamentSchedule;
use App\Support\TournamentPool;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * PERİYODİK TURNUVA: haftanın seçilen günlerinde gece 00:00'da otomatik turnuva kuran şablon.
 * Form alanları TournamentResource ile birebir (katılımcı/ağaç/şampiyon/durum hariç) + haftanın
 * günleri (weekdays) ve başlangıç saati (start_time = register_until saati). Kuran komut:
 * tournaments:create-scheduled (routes/console.php -> dailyAt('00:00')).
 */
class TournamentScheduleResource extends Resource
{
    protected static ?string $model = TournamentSchedule::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationLabel = 'Periyodik Turnuva';

    protected static ?string $modelLabel = 'periyodik turnuva';

    protected static ?string $pluralModelLabel = 'Periyodik Turnuvalar';

    protected static ?string $navigationGroup = 'Oyun';

    protected static ?int $navigationSort = 3;

    public const WEEKDAYS = [
        1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe',
        5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar',
    ];

    private static function lengthOptions(): array
    {
        $out = [];
        foreach (Tournament::LENGTHS as $n) {
            $out[$n] = $n === 1 ? 'Tek oyun (1 puan)' : $n.' puan';
        }

        return $out;
    }

    /** Saat seçenekleri 00:00..23:45 (15 dk adım). Aranabilir Select -> buggy TimePicker yerine. */
    private static function timeOptions(): array
    {
        $out = [];
        for ($h = 0; $h < 24; $h++) {
            foreach ([0, 15, 30, 45] as $m) {
                $v = sprintf('%02d:%02d', $h, $m);
                $out[$v] = $v;
            }
        }

        return $out;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label('Turnuva adı')
                    ->helperText('Kurulan turnuvanın adı. Sonuna otomatik tarih eklenir (ör. "Cuma Akşamı — 24.10.2026").')
                    ->required(),
                Forms\Components\Toggle::make('active')
                    ->label('Aktif (çalışsın)')
                    ->helperText('Kapatınca bu şablondan otomatik turnuva KURULMAZ (silinmez, duraklatılır).')
                    ->default(true),
                Forms\Components\Radio::make('frequency')
                    ->label('Kurulma sıklığı')
                    ->helperText('Günlük: seçili her gün, o gün 00:00\'da kurulur. Haftalık: Pazartesi 00:00\'da o haftanın TÜM seçili günlerinin turnuvaları birden kurulur (hafta başı tüm hafta önceden görünür/kayıt açık).')
                    ->options([
                        'daily' => 'Günlük (her gün saat 00:00\'da o günün turnuvası kurulur)',
                        'weekly' => 'Haftalık (Pazartesi saat 00:00\'da o haftanın hepsi birden kurulur)',
                    ])
                    ->default('daily')
                    ->required(),
                Forms\Components\CheckboxList::make('weekdays')
                    ->label('Hangi günler kurulsun')
                    ->helperText('Turnuvanın oynanacağı günler. Günlük modda her gün o gün kurulur; Haftalık modda hepsi Pazartesi kurulur. "Tümünü seç" = her gün.')
                    ->options(self::WEEKDAYS)
                    ->columns(3)
                    ->bulkToggleable() // "Tümünü seç / Tümünü kaldır" = her gün seçeneği
                    ->required(),
                // Buggy TimePicker yerine aranabilir Select (00:00..23:45, 15 dk adım): 24 saatlik,
                // tarih/AM-PM yok, mobilde de sağlam. Değer "HH:MM" string -> kolona birebir yazılır.
                Forms\Components\Select::make('start_time')
                    ->label('Başlangıç saati (son katılım)')
                    ->helperText('Turnuva seçili günlerde bu saatte (Türkiye saati, 24 saatlik) otomatik başlar; o zamana kadar kayıt açık kalır. Yazarak ara (ör. "20").')
                    ->options(self::timeOptions())
                    ->searchable()
                    ->native(false)
                    ->default('20:00')
                    ->required(),
                Forms\Components\Select::make('type')
                    ->label('Turnuva tipi')
                    ->options(Tournament::TYPES)
                    ->required()
                    ->live()
                    // Tür değişince havuz payları o türün modeline + sabit şampiyon ödülü standarda geçer.
                    ->afterStateUpdated(function ($state, Forms\Set $set) {
                        $set('pool_pcts', array_map(fn ($p) => ['pct' => $p], TournamentPool::defaultPcts($state)));
                        $set('prize_coins', $state === 'swiss_outdoor' ? 0 : 1000); // Dışarda Swiss hariç standart 1000
                    })
                    ->default('bracket'),
                // 3 Haklı Swiss "hak sayısı" (1/2/3). Zorunlu; yalnız Swiss tipinde gösterilir
                // (bracket bu değeri yok sayar). Kurulan turnuvaya CreateScheduledTournaments aktarır.
                Forms\Components\Select::make('swiss_lives')
                    ->label('Hak sayısı')
                    ->helperText('3 Haklı Swiss: oyuncu kaç yenilgide elenir.')
                    ->options([1 => '1 hak', 2 => '2 hak', 3 => '3 hak'])
                    ->default(3)
                    ->required()
                    ->visible(fn (Forms\Get $get) => Tournament::isSwissType($get('type'))),
                Forms\Components\TextInput::make('venue')
                    ->label('Düzenlenme yeri / Otel')
                    ->maxLength(160),
                Forms\Components\Select::make('organizer_id')
                    ->label('Düzenleyen kurum')
                    ->relationship('organizer', 'title', fn (Builder $query) => $query->where('type', 'kurum')->orderBy('title'))
                    ->searchable()
                    ->preload()
                    ->nullable(),
                Forms\Components\Select::make('size')
                    ->label('Kapasite (kişi)')
                    ->options([0 => 'Sınırsız (katılana göre)', 4 => '4', 8 => '8', 16 => '16', 32 => '32', 64 => '64', 128 => '128', 256 => '256'])
                    ->required()
                    ->default(8),
                Forms\Components\Select::make('match_length')
                    ->label('Maçlar kaç puanlık')
                    ->options(self::lengthOptions())
                    ->required()
                    ->default(1),
                Forms\Components\Select::make('semi_length')
                    ->label('Yarı final kaç puanlık')
                    ->options(self::lengthOptions())
                    ->placeholder('Normal turlarla aynı')
                    ->nullable(),
                Forms\Components\Select::make('final_length')
                    ->label('Final kaç puanlık')
                    ->options(self::lengthOptions())
                    ->placeholder('Normal turlarla aynı')
                    ->nullable(),
                Forms\Components\TextInput::make('round_minutes')
                    ->label('Maç süresi (dk)')
                    ->numeric()->integer()->minValue(1)->maxValue(180)
                    ->suffix('dk')
                    ->nullable(),
                Forms\Components\TextInput::make('semi_minutes')
                    ->label('Yarı final süresi (dk)')
                    ->placeholder('Normal turlarla aynı')
                    ->numeric()->integer()->minValue(1)->maxValue(180)
                    ->suffix('dk')
                    ->nullable(),
                Forms\Components\TextInput::make('final_minutes')
                    ->label('Final süresi (dk)')
                    ->placeholder('Normal turlarla aynı')
                    ->numeric()->integer()->minValue(1)->maxValue(180)
                    ->suffix('dk')
                    ->nullable(),
                // ---- Otomatik Ödül Havuzu (Evet/Hayır). Evet: toplanan giriş ücretlerinin %10'u komisyon,
                // kalanı tür modeline göre sıralara oranla dağıtılır (bkz App\Support\TournamentPool). Hayır: ücret yakılır.
                Forms\Components\Radio::make('pool_enabled')
                    ->label('Otomatik Ödül Havuzu')
                    ->helperText('Evet: oyuncuların ödediği giriş ücretleri havuzda toplanır; %10 komisyon düşülür, kalanı aşağıdaki sıra paylarına göre otomatik dağıtılır (varsayılan türe göre gelir, elle değiştirebilirsin). Hayır: giriş ücreti havuza girmez.')
                    ->boolean(trueLabel: 'Evet', falseLabel: 'Hayır')
                    ->inline()
                    ->default(true) // standart: Otomatik Ödül Havuzu varsayılan AÇIK (ücret 0 ise zaten etkisiz)
                    ->live(),
                Forms\Components\Repeater::make('pool_pcts')
                    ->label('Havuz dağılımı (düzenlenebilir sıra payları %)')
                    ->helperText('Her satır bir sıralamanın payıdır (sırayla 1., 2., …). Paylar net havuza (komisyon sonrası) ORANLA uygulanır; varsayılanlar toplam %90 + %10 komisyon = %100. Eşit paylı ardışık sıralar aynı dereceyi paylaşır.')
                    ->visible(fn (Forms\Get $get) => (bool) $get('pool_enabled'))
                    ->schema([
                        Forms\Components\TextInput::make('pct')->label('Pay')
                            ->numeric()->integer()->minValue(0)->maxValue(100)->suffix('%')->required(),
                    ])
                    ->afterStateHydrated(function ($component, $state, Forms\Get $get) {
                        if (empty($state)) {
                            $def = TournamentPool::defaultPcts($get('type'));
                            $component->state(array_map(fn ($p) => ['pct' => $p], $def));
                        }
                    })
                    ->reorderable()
                    ->grid(4) // kutuları yan yana diz (8 sıralı Swiss alt alta çok uzundu)
                    ->addActionLabel('Sıra ekle')
                    ->itemLabel(fn (array $state): ?string => isset($state['pct']) ? ('%'.$state['pct']) : null)
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('prize_coins')
                    ->label('Sabit şampiyon ödülü (coin, opsiyonel)')
                    ->helperText('Elle yazılan ek coin; turnuva bitince 1.’liğe eklenir. Standart 1000 (Dışarda Swiss hariç); 0 = yok.')
                    ->required()->numeric()->minValue(0)->default(1000),
                Forms\Components\Repeater::make('prizes')
                    ->label('Ödül tablosu (sıraya göre)')
                    ->helperText('Her satır bir sıralamadır: 1. satır = 1.’lik … Turnuva bitince coin otomatik dağıtılır.')
                    ->schema([
                        Forms\Components\TextInput::make('coins')
                            ->label('Coin')->numeric()->minValue(0)->default(0)->required(),
                        Forms\Components\TextInput::make('desc')
                            ->label('Açıklama (opsiyonel)')
                            ->placeholder('ör. Premium üyelik 1 ay')
                            ->maxLength(120),
                    ])
                    ->columns(2)
                    ->reorderable()
                    ->cloneable()
                    ->defaultItems(0)
                    ->addActionLabel('Sıra ekle')
                    ->itemLabel(fn (array $state): ?string => isset($state['coins']) ? ($state['coins'].' coin') : null)
                    ->columnSpanFull(),
                Forms\Components\TextInput::make('prize_desc')
                    ->label('Genel ödül notu (opsiyonel)')
                    ->maxLength(120)
                    ->columnSpanFull(),
                Forms\Components\Toggle::make('premium_only')
                    ->label('Sadece Premium üyeler katılabilir')
                    ->default(true),
                Forms\Components\Toggle::make('third_place_match')
                    ->label('Üçüncülük (3-4) maçı oynansın')
                    ->helperText('Açık: yarı final kaybedenleri 3.’lük maçı oynar. Kapalı (varsayılan): finale direkt geçilir; 3./4. rating’e göre belirlenir. Yalnızca Bracket tipinde geçerli.')
                    ->default(false),
                Forms\Components\TextInput::make('entry_fee')
                    ->label('Giriş ücreti (coin)')
                    ->helperText('0 = ücretsiz. Ödül havuzu “Evet” ise ücretler havuzda toplanır (−%10 komisyon), “Hayır” ise yakılır.')
                    ->required()->numeric()->minValue(0)->default(0),
                Forms\Components\Select::make('creator_id')
                    ->label('Oluşturan')
                    ->relationship('creator', 'nickname')
                    ->searchable()
                    ->preload()
                    ->default(fn () => auth()->id()),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\IconColumn::make('active')
                    ->label('Aktif')
                    ->boolean(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Ad')
                    ->searchable(),
                Tables\Columns\TextColumn::make('frequency')
                    ->label('Sıklık')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state === 'weekly' ? 'Haftalık' : 'Günlük'),
                Tables\Columns\TextColumn::make('weekdays')
                    ->label('Günler')
                    ->formatStateUsing(fn ($state) => collect(is_array($state) ? $state : [])
                        ->map(fn ($d) => self::WEEKDAYS[(int) $d] ?? $d)
                        ->implode(', ')),
                Tables\Columns\TextColumn::make('start_time')
                    ->label('Saat')
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')
                    ->label('Tip')
                    ->formatStateUsing(fn ($state) => Tournament::TYPES[$state] ?? $state),
                Tables\Columns\TextColumn::make('entry_fee')
                    ->label('Giriş')
                    ->suffix(' coin'),
                Tables\Columns\TextColumn::make('last_created_on')
                    ->label('Son kurulum')
                    ->date('d.m.Y')
                    ->placeholder('—'),
            ])
            ->defaultSort('start_time') // saate göre (HH:MM metni = kronolojik)
            ->actions([
                Tables\Actions\EditAction::make(),
                // Şablonu çoğalt: tüm ayarları yeni bir periyodik turnuva şablonuna kopyalar; kopya
                // pasif başlar ve "son kurulum" damgası sıfırlanır (hemen kurmasın, admin düzenlesin).
                Tables\Actions\ReplicateAction::make()
                    ->label('Çoğalt')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('gray')
                    ->beforeReplicaSaved(function (TournamentSchedule $replica, TournamentSchedule $record): void {
                        $replica->name = $record->name.' (kopya)';
                        $replica->active = false;
                        $replica->last_created_on = null;
                    })
                    ->successRedirectUrl(fn (TournamentSchedule $replica): string => Pages\EditTournamentSchedule::getUrl(['record' => $replica])),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTournamentSchedules::route('/'),
            'create' => Pages\CreateTournamentSchedule::route('/create'),
            'edit' => Pages\EditTournamentSchedule::route('/{record}/edit'),
        ];
    }
}
