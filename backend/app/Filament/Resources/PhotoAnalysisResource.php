<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PhotoAnalysisResource\Pages;
use App\Models\PhotoAnalysis;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;

/**
 * "Foto Analizleri": kullanicilarin yukledigi tahta fotograflarinin tanima + gnubg hint kayitlari.
 * Kalibrasyon/kalite incelemesi: board_conf, tespit sayisi, oz-denetim (valid), yapisal konum ve
 * hint burada gorulur. SALT inceleme (panelden olusturma yok).
 */
class PhotoAnalysisResource extends Resource
{
    protected static ?string $model = PhotoAnalysis::class;

    protected static ?string $navigationIcon = 'heroicon-o-camera';

    protected static ?string $navigationLabel = 'Foto Analizleri';

    protected static ?string $modelLabel = 'foto analizi';

    protected static ?string $pluralModelLabel = 'Foto Analizleri';

    protected static ?string $navigationGroup = 'Oyun';

    public static function canCreate(): bool
    {
        return false;
    }

    // Varsayilan gorunum "Bildirilen (incelenmemis)" ama artik TUM analizler erisilebilir: ustteki
    // "Gorunum" filtresi (bildirilen / basarili / duzeltilmis / hepsi) ile daraltilir. Kisit query'de
    // SABIT degil, filtrede (default='reported') -> eski davranis korunur, gerekince genisletilir.
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery();
    }

    public static function form(Form $form): Form
    {
        // Düzenleme/inceleme sayfası YOK (ham JSON dökümleri admin işine yaramıyordu). Düzeltme React
        // SPA'da: liste "Düzelt" -> /foto-duzelt/<id>. form() yalnız soyut sözleşme için boş.
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('reported_at', 'desc')
            ->columns([
                Tables\Columns\ImageColumn::make('image')->label('Foto')->height(48)->square()
                    ->getStateUsing(fn (PhotoAnalysis $r) => $r->image_path
                        ? URL::temporarySignedRoute('admin.photo-analysis.image', now()->addMinutes(30), ['photoAnalysis' => $r->id])
                        : null),
                Tables\Columns\TextColumn::make('id')->label('#')->sortable(),
                Tables\Columns\TextColumn::make('user.nickname')->label('Kullanıcı')->default('—'),
                Tables\Columns\TextColumn::make('status')->label('Durum')->badge()
                    ->color(fn (string $state) => match ($state) {
                        'done' => 'success', 'invalid' => 'warning', 'failed' => 'danger', default => 'gray',
                    }),
                Tables\Columns\IconColumn::make('valid')->label('Geçerli')->boolean(),
                Tables\Columns\TextColumn::make('reported_at')->label('Bildirildi')->dateTime('d.m.Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('review_status')->label('İnceleme')->badge()
                    ->placeholder('—')->color(fn (?string $state) => $state === 'labeled' ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('debug.board_conf')->label('Board'),
            ])
            ->filters([
                // "Gorunum" = kayit kumesi secici. Varsayilan 'reported' eski davranisi birebir korur
                // (bildirilen + incelenmemis). 'all' hic gizleme yapmaz.
                Tables\Filters\SelectFilter::make('gorunum')->label('Görünüm')
                    ->options([
                        'reported' => 'Bildirilen (incelenmemiş)',
                        'done' => 'Başarılı analiz',
                        'labeled' => 'Düzeltilmiş',
                        'all' => 'Hepsi',
                    ])
                    ->default('reported')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? 'reported') {
                        'reported' => $query->whereNotNull('reported_at')->whereNull('review_status'),
                        'done' => $query->where('status', 'done'),
                        'labeled' => $query->whereNotNull('review_status'),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('status')->label('Durum')
                    ->options(['pending' => 'pending', 'done' => 'done', 'invalid' => 'invalid', 'failed' => 'failed']),
            ])
            ->actions([
                // Panel İÇİNDE native Board düzeltme sayfası (DuzeltPhotoAnalysis) — admin Filament'ten ÇIKMAZ.
                Tables\Actions\Action::make('duzelt')->label('Düzelt')->icon('heroicon-o-pencil-square')
                    ->color('primary')->url(fn (PhotoAnalysis $r) => PhotoAnalysisResource::getUrl('duzelt', ['record' => $r])),
                Tables\Actions\DeleteAction::make()->label('Sil'),
            ])
            ->bulkActions([
                Tables\Actions\DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPhotoAnalyses::route('/'),
            'duzelt' => Pages\DuzeltPhotoAnalysis::route('/{record}/duzelt'),
        ];
    }
}
