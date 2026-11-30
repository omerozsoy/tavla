<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VideoJobResource\Pages;
use App\Models\VideoJob;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * "Video İşleri": kullanıcıların yüklediği maç videolarının transkript + analiz iş logu.
 * Aşama (status), süre, hata nedeni burada görülür. SALT inceleme (panelden oluşturma/düzeltme yok;
 * düzeltme React SPA'da /video-analiz).
 */
class VideoJobResource extends Resource
{
    protected static ?string $model = VideoJob::class;

    protected static ?string $navigationIcon = 'heroicon-o-film';

    protected static ?string $navigationLabel = 'Video İşleri';

    protected static ?string $modelLabel = 'video işi';

    protected static ?string $pluralModelLabel = 'Video İşleri';

    protected static ?string $navigationGroup = 'Oyun';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('#')->sortable()->copyable(),
                Tables\Columns\TextColumn::make('user.nickname')->label('Kullanıcı')->default('—')->searchable(),
                Tables\Columns\TextColumn::make('title')->label('Başlık')->default('—')->limit(30),
                Tables\Columns\TextColumn::make('match_length')->label('Uzunluk'),
                Tables\Columns\TextColumn::make('status')->label('Aşama')->badge()
                    ->color(fn (string $state) => match ($state) {
                        'ready' => 'success',
                        'review' => 'info',
                        'processing', 'queued', 'fitted' => 'warning',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('progress')->label('%')->suffix('%'),
                Tables\Columns\TextColumn::make('version')->label('Sürüm'),
                Tables\Columns\TextColumn::make('error')->label('Hata')->default('—')->limit(40)->wrap(),
                Tables\Columns\TextColumn::make('created_at')->label('Oluşturma')->dateTime('d.m.Y H:i')->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Aşama')
                    ->options([
                        'uploaded' => 'uploaded', 'fitted' => 'fitted', 'queued' => 'queued',
                        'processing' => 'processing', 'review' => 'review', 'ready' => 'ready', 'failed' => 'failed',
                    ]),
            ])
            ->actions([
                Tables\Actions\DeleteAction::make()->label('Sil'),
            ])
            ->bulkActions([
                Tables\Actions\DeleteBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVideoJobs::route('/'),
        ];
    }
}
