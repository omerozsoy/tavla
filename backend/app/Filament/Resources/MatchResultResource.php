<?php

namespace App\Filament\Resources;

use App\Filament\Resources\MatchResultResource\Pages;
use App\Models\MatchResult;
use App\Models\User;
use App\Services\CareerPrService;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MatchResultResource extends Resource
{
    protected static ?string $model = MatchResult::class;

    protected static ?string $navigationIcon = 'heroicon-o-trophy';

    protected static ?string $navigationLabel = 'Maç Geçmişi';

    protected static ?string $modelLabel = 'maç';

    protected static ?string $pluralModelLabel = 'Maç Geçmişi';

    protected static ?string $navigationGroup = 'Oyun';

    protected static ?int $navigationSort = 1;

    // Sonuclar oyun motorunca yazilir; elle eklenmez/duzenlenmez.
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    /**
     * ONLINE MAÇ TEK SATIR: bir online maç iki match_results satırı üretir (her
     * oyuncunun kendi PR'ı ayrı kaydedilir). Aynı room_code'un iki satırından
     * yalnız kanonik olanı (en küçük id) göster; satır zaten Oyuncu+Rakip'i,
     * iki tarafın PR'ını ve skoru taşıdığı için bilgi kaybı yok. Oda kodsuz
     * (pvb / yerel / eski) satırlar olduğu gibi kalır. Filament'in ekleyeceği
     * filtre where'leri ile doğru AND önceliği için tek where grubuna sarılır.
     */
    public static function dedupeOnlineRows(Builder $query): Builder
    {
        return $query->where(function (Builder $outer) {
            $outer->where(function (Builder $q) {
                $q->whereNull('room_code')->orWhere('room_code', '=', '');
            })->orWhereIn('id', function ($sub) {
                $sub->selectRaw('MIN(id)')
                    ->from('match_results')
                    ->whereNotNull('room_code')
                    ->where('room_code', '!=', '')
                    ->groupBy('room_code');
            });
        });
    }

    // Oyun turu etiketi: 'coin' = Jeton/para maci (bahis > 0), aksi = N-puanlik mac.
    public static function matchTypeLabel(?string $type, $matchLength = null): string
    {
        if ($type === 'coin') {
            return 'Jeton (para)';
        }
        if ($type === 'ai') {
            return 'Yapay Zeka';
        }

        return ((int) $matchLength) > 1 ? ((int) $matchLength).' puanlık maç' : 'Tek oyun';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            // ⚠ 500 OOM KÖK NEDEN (2026-11-29): varsayılan sayfalama 'all' seçeneği içeriyordu; admin
            // bir kez 'all' seçince (session'da kalıcı) Filament 32.000+ satırı TEK sayfada render edip
            // PHP 512MB'ı patlatıyordu (sorgu 52MB ama Livewire render 10×). 'all' KALDIRILDI -> en çok 50.
            ->paginationPageOptions([10, 25, 50])
            // PERFORMANS (admin "çok yavaş buluyor"): canlı-arama her tuşta Livewire turu + sorgu +
            // render yapıyordu (DB ~100ms hızlı; asıl gecikme tur-gidiş-geliş). searchOnBlur: arama
            // yazmayı bitirince (odak kaybı / Enter) TEK sefer çalışır -> kod yapıştırıp bulmak hızlanır,
            // gereksiz istekler gider.
            ->searchOnBlur()
            ->modifyQueryUsing(function (Builder $query) {
                // N+1 onle: oyuncu + oda (yalniz bahis icin) tek sorguda.
                // ⚠ room YALNIZ 'code,stake' (500 OOM kök azaltma 2026-11-29): rooms tablosu DEVASA JSON/
                // longText kolonlar taşır (state/server_state/dice_rolls/live + p1_avatar/p2_avatar base64).
                // Eskiden tüm oda satırı çekilip Livewire tüm bu blob'ları serileştiriyordu -> bellek şişiyordu.
                // 'stake' kolonu (satır ~187 $r->room?->stake yedeği) için yalnız code(owner key)+stake yeter.
                $query->with(['user', 'room:code,stake']);
                // PERFORMANS: listede GOSTERILMEYEN dev blob kolonlarini (log ~80KB, gnubg_review
                // ~400KB ort / 3MB maks) SECME -> eskiden SELECT * sayfa basi ~5MB cekip hidrate
                // ediyordu (sayfa "cok cok yavas"). Yalniz kolonlarda/eylemlerde kullanilan alanlar +
                // .mat butonu icin hafif has_log bayragi. Tam log indirme aninda ayri cekilir (asagi).
                $query->select([
                    'id', 'created_at', 'user_id', 'opponent_name', 'opponent_rating', 'won',
                    'score_self', 'score_opp', 'match_type', 'match_length', 'classic', 'pr', 'gnubg_pr',
                    'stake', 'opponent_pr', 'gnubg_checker_pr', 'gnubg_cube_pr', 'motor_pr', 'luck_emg',
                    'rating_after', 'delta', 'room_code',
                ])->selectRaw("(log IS NOT NULL AND log <> '') AS has_log");
                // COIN KAZANÇ/KAYIP: match_results.stake GÜVENİLMEZ (potluda bile 0). Gerçek ödeme
                // wallet_transactions'ta (reference_id = rooms.id, match_settlement_debit/credit).
                // Satırın oyuncusunun (user_id) ve rakibinin (opponent_user_id) o odadaki NET coin'i.
                // user_id indeksli -> subquery önce onunla daralır (reference_id indekssiz ama kullanıcı
                // başı ~40 satır); sayfa başına ~25 satır = ucuz. coin maçı değilse satır yok -> NULL -> '—'.
                $settle = function ($q, string $userCol) {
                    $q->selectRaw('SUM(wt.amount)')
                        ->from('wallet_transactions as wt')
                        ->whereColumn('wt.user_id', $userCol)
                        ->whereIn('wt.type', ['match_settlement_debit', 'match_settlement_credit'])
                        ->whereIn('wt.reference_id', function ($r) {
                            $r->select('id')->from('rooms')->whereColumn('rooms.code', 'match_results.room_code');
                        });
                };
                $query->selectSub(fn ($q) => $settle($q, 'match_results.user_id'), 'coin_change');
                $query->selectSub(fn ($q) => $settle($q, 'match_results.opponent_user_id'), 'coin_change_opp');
                static::dedupeOnlineRows($query);
            })
            ->columns([
                // '#' ARAMASI: bir online maç İKİ satır/İKİ id üretir ama liste yalnız kanonik
                // (min id) satırı gösterir (dedupeOnlineRows). Oyuncunun Maç Analizleri kartı ise
                // HER oyuncuya KENDİ satır id'sini gösterir -> aranan id kanonik-olmayan taraf
                // olabilir (örn. kart #14977 der ama listede yalnız kardeş #14976 vardır) ve düz
                // "id LIKE" dedup'a takılıp "Maç yok" döner. Çözüm: aranan id'nin AİT OLDUĞU odanın
                // kanonik satırını da getir -> iki id'den hangisini yazarsan yaz maç bulunur.
                Tables\Columns\TextColumn::make('id')->label('#')->sortable()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $n = trim($search);
                        if ($n === '' || ! ctype_digit($n)) {
                            return $query->whereRaw('1=0'); // sayı değil -> bu kolon eşleşmesin
                        }

                        return $query->where('id', (int) $n)
                            ->orWhereIn('room_code', function ($sub) use ($n) {
                                $sub->select('room_code')->from('match_results')
                                    ->where('id', (int) $n)
                                    ->whereNotNull('room_code')->where('room_code', '!=', '');
                            });
                    }),
                // Maçın ne zaman oynandığı EN BAŞTA görünsün (eskiden en sağda, ~20 kolon ardında kaçıyordu).
                // DB UTC yazar; panelde Türkiye saati (UTC+3). Alt satırda "x önce" göreli zaman.
                Tables\Columns\TextColumn::make('created_at')->label('Tarih / Saat')
                    ->dateTime('d.m.Y H:i', 'Europe/Istanbul')
                    ->description(fn ($record) => $record->created_at
                        ? $record->created_at->timezone('Europe/Istanbul')->diffForHumans()
                        : '')
                    ->sortable(),
                Tables\Columns\TextColumn::make('user.nickname')->label('Oyuncu')
                    ->searchable()->sortable()->default('—')
                    ->description(fn (MatchResult $r) => $r->user_id ? 'ID '.$r->user_id : null),
                Tables\Columns\TextColumn::make('user.email')->label('E-posta')
                    ->searchable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('opponent_name')->label('Rakip')
                    ->searchable()->default('—')
                    ->description(fn (MatchResult $r) => $r->opponent_rating ? 'Puan '.$r->opponent_rating : null),
                Tables\Columns\TextColumn::make('won')->label('Sonuç')->badge()
                    ->formatStateUsing(fn ($state) => $state ? 'Galibiyet' : 'Mağlubiyet')
                    ->color(fn ($state) => $state ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('score')->label('Skor')
                    ->state(fn (MatchResult $r) => ($r->score_self === null && $r->score_opp === null)
                        ? '—'
                        : ((int) $r->score_self).' - '.((int) $r->score_opp)),
                Tables\Columns\TextColumn::make('match_type')->label('Tür')->badge()
                    ->formatStateUsing(fn ($state, MatchResult $r) => static::matchTypeLabel($state, $r->match_length))
                    ->color(fn ($state) => $state === 'coin' ? 'warning' : 'info'),
                // KLASIK TAVLA (küp yok + mars=2): modern maçtan ayırt edilebilsin. Klasikte gnubg PR
                // analizi atlanır -> pr/gnubg_pr NULL kalır (eksiklik değil). Boş = Modern.
                Tables\Columns\TextColumn::make('classic')->label('Mod')
                    ->state(fn (MatchResult $r) => $r->classic ? 'Klasik' : null)
                    ->badge()->color('indigo')->icon('heroicon-o-sparkles')
                    ->tooltip('Klasik Tavla: küp yok, mars 2 puan. Bu modda gnubg analiz yapamadığı için PR/şans boş (—) kalır.'),
                // TERK / YEDEK KAYIT: oyuncu raporlamadan ayrildiginda (terk/kopma) sunucu yalniz
                // sonuc+puani "yedek satir" (MatchBackstop) olarak yazar; PR/sans/skor/log HESAPLANMAZ
                // -> o kolonlar bos (—) kalir. PR asla-bos-olmasin direktifi geregi gercek raporlanan
                // macta pr HER ZAMAN dolu; dolayisiyla pr === null = raporlanmamis (terk) kayit.
                Tables\Columns\TextColumn::make('forfeit_flag')->label('Kayıt')
                    // KLASIK maçta pr HER ZAMAN null (analiz atlanır) -> terk sanma; yalnız modernde flag.
                    ->state(fn (MatchResult $r) => ($r->pr === null && ! $r->classic) ? 'Terk / Yedek' : null)
                    ->badge()->color('warning')->icon('heroicon-o-exclamation-triangle')
                    ->tooltip('Terk/kopma ile bitti: oyuncu raporlamadan ayrıldı. Sunucu sonucu + puanı sakladı; PR / şans / skor hesaplanmadığı için boş (—) görünür. Veri kaybı değildir.'),
                Tables\Columns\TextColumn::make('stake')->label('Bahis (coin)')
                    ->state(fn (MatchResult $r) => (int) ($r->stake ?? ($r->room?->stake ?? 0)))
                    ->formatStateUsing(fn ($state) => $state ? number_format((int) $state).' coin' : '—')
                    ->color(fn ($state) => $state ? 'warning' : 'gray')
                    ->alignEnd(),
                // Gerçek coin sonucu (wallet_transactions'tan; bkz modifyQueryUsing). Üst satır = bu
                // satırın oyuncusunun net coin'i, alt satır = rakibinin. Rake nedeniyle kazanan+ ile
                // kaybeden− birebir ters DEĞİLDİR. Para maçı değilse '—'.
                Tables\Columns\TextColumn::make('coin_change')->label('Coin (kazanç/kayıp)')
                    ->formatStateUsing(fn ($state) => $state === null
                        ? '—' : (($state > 0 ? '+' : '').number_format((int) $state).' coin'))
                    ->color(fn ($state) => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->description(fn (MatchResult $r) => $r->coin_change_opp === null ? null
                        : 'Rakip: '.(($r->coin_change_opp > 0 ? '+' : '').number_format((int) $r->coin_change_opp)))
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('opponent_pr')->label('Rakip PR')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : number_format((float) $state, 2))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('pr_diff')->label('Δ (client−TavlaTV)')
                    ->state(fn (MatchResult $r) => ($r->pr === null || $r->gnubg_pr === null)
                        ? '—' : number_format((float) $r->pr - (float) $r->gnubg_pr, 2))
                    ->color(fn ($state, MatchResult $r) => ($r->pr === null || $r->gnubg_pr === null)
                        ? 'gray' : (abs((float) $r->pr - (float) $r->gnubg_pr) > 10 ? 'danger' : 'gray'))
                    ->toggleable(),
                Tables\Columns\TextColumn::make('gnubg_checker_pr')->label('TavlaTV checker')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : number_format((float) $state, 2))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('gnubg_cube_pr')->label('TavlaTV cube')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : number_format((float) $state, 2))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('motor_pr')->label('Motor PR')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : number_format((float) $state, 2))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                // Şans (equity) — gnubg luck_emg (tek yetkili; istemci HAM 'luck' kolonu kaldırıldı).
                Tables\Columns\TextColumn::make('luck_emg')->label('Şans')
                    ->formatStateUsing(fn ($state) => $state === null ? '—' : number_format((float) $state, 2))
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('rating_after')->label('Puan')->sortable(),
                Tables\Columns\TextColumn::make('delta')->label('Δ')
                    ->formatStateUsing(fn ($state) => ($state > 0 ? '+' : '').(int) $state)
                    ->color(fn ($state) => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray')),
                Tables\Columns\TextColumn::make('room_code')->label('Oda (maç kodu)')
                    // İNDEKSLİ ARAMA: Filament default'u `LIKE '%kod%'` (baş-wildcard -> room_code indeksi
                    // KULLANILAMAZ, full scan). Maç kodu küçük/büyük fark etmez ve kod BAŞTAN girilir ->
                    // prefix `LIKE 'KOD%'` yap: indeks kullanılır, tablo büyüdükçe (24k->100k+) yavaşlamaz.
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where('room_code', 'like', strtoupper(trim($search)).'%');
                    })
                    ->copyable()->default('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('won')->label('Sonuç')
                    ->trueLabel('Galibiyet')->falseLabel('Mağlubiyet'),
                Tables\Filters\SelectFilter::make('match_type')->label('Tür')->options([
                    'coin' => 'Jeton (para maçı)',
                    'match' => 'Puanlık maç',
                    'ai' => 'Yapay Zeka',
                ]),
                Tables\Filters\TernaryFilter::make('classic')->label('Mod')
                    ->trueLabel('Klasik Tavla')->falseLabel('Modern Tavla'),
                Tables\Filters\Filter::make('created_at')
                    ->form([
                        DatePicker::make('from')->label('Başlangıç'),
                        DatePicker::make('until')->label('Bitiş'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()->label('Detay'),
                // Satır başına .mat indir (XG uyumlu; online'da iki oyuncunun logu birleşir).
                // pvb/log'suz maçta matText boş -> buton gizlenir.
                Tables\Actions\Action::make('downloadMat')
                    ->label('.mat')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    // has_log: liste sorgusundaki hafif bayrak (dev 'log' blob'u listede CEKILMEZ).
                    ->visible(fn (MatchResult $record) => (bool) ($record->has_log ?? false))
                    // Tam log/satir indirme aninda ayri cekilir (matText/matFilename blob'a ihtiyac duyar).
                    ->action(function (MatchResult $record) {
                        $full = MatchResult::find($record->id);

                        return response()->streamDownload(
                            fn () => print ($full->matText()),
                            $full->matFilename(),
                            ['Content-Type' => 'text/plain; charset=utf-8'],
                        );
                    }),
                // Maçı sil + etkilenen oyuncuların kariyer PR'ını yeniden hesapla (yönetici talebi).
                // Online maç iki satırdır (room_code eşli) -> İKİSİNİ de sil ki tek tarafta "hayalet"
                // maç kalmasın; sonra her iki oyuncuyu da recalc et. pvb/kodsuz maçta tek satır.
                // KAPSAM: yalnız PR/rütbe yeniden hesaplanır — rating ve jetonlar DEĞİŞMEZ.
                Tables\Actions\Action::make('deleteMatch')
                    ->label('Sil')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Maçı sil')
                    ->modalDescription('Bu maç (her iki oyuncunun kaydı) silinecek ve etkilenen oyuncuların kariyer PR\'ı kalan maçlara göre yeniden hesaplanacak. Rating ve jetonlar DEĞİŞMEZ.')
                    ->action(function (MatchResult $record) {
                        $rows = $record->room_code
                            ? MatchResult::where('room_code', $record->room_code)->get()
                            : collect([$record]);
                        $userIds = $rows->pluck('user_id')->filter()->unique()->values();
                        MatchResult::whereIn('id', $rows->pluck('id'))->delete();
                        $svc = app(CareerPrService::class);
                        foreach ($userIds as $uid) {
                            if ($u = User::find($uid)) {
                                $svc->recalc($u); // career_pr + rank_key (RankService::refresh) tazelenir
                            }
                        }
                        Notification::make()
                            ->title('Maç silindi — PR yeniden hesaplandı')
                            ->body($userIds->count().' oyuncunun kariyer PR\'ı güncellendi.')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMatchResults::route('/'),
            'view' => Pages\ViewMatchResult::route('/{record}'),
        ];
    }
}
