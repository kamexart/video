<?php

namespace App\Filament\Resources\Videos;

use App\Filament\Resources\Videos\Pages\ManageVideos;
use App\Models\Subject;
use App\Models\User;
use App\Models\Video;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class VideoResource extends Resource
{
    protected static ?string $model = Video::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedVideoCamera;

    protected static ?string $modelLabel = 'видео';

    protected static ?string $pluralModelLabel = 'Видеозаписи';

    protected static ?int $navigationSort = 1;

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('held_on')->label('Олимпиада')->date('d.m.Y')->sortable(),
            TextColumn::make('subject.name')->label('Предмет')->searchable()->wrap(),
            TextColumn::make('round')->label('Тур'),
            TextColumn::make('user.login')->label('Логин')->searchable(),
            TextColumn::make('user.name')->label('Площадка')->searchable()->wrap(),
            TextColumn::make('name')->label('Файл')->searchable()->wrap(),
            TextColumn::make('size')->label('Размер')->sortable()->formatStateUsing(fn (Video $record): string => $record->formattedSize()),
            TextColumn::make('uploaded_at')->label('Загружено, МСК')->dateTime('d.m.Y H:i')->sortable()->placeholder('—'),
            TextColumn::make('status')->label('Статус')->state(fn (Video $record): string => $record->archived_at ? 'В архиве' : ($record->uploaded_at ? 'В S3' : 'Не завершено'))->badge()
                ->color(fn (string $state): string => match ($state) {
                    'В S3' => 'success','В архиве' => 'gray',default => 'warning'
                }),
            TextColumn::make('object_key')->label('Ключ S3')->copyable()->limit(30)->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('held_on')->label('Дата олимпиады')->options(fn (): array => Video::latest('held_on')->distinct()->pluck('held_on')->mapWithKeys(fn ($date) => [$date->format('Y-m-d') => $date->format('d.m.Y')])->all()),
            SelectFilter::make('subject_id')->label('Предмет')->searchable()->options(fn (): array => Subject::orderBy('name')->pluck('name', 'id')->all()),
            SelectFilter::make('round')->label('Тур')->options(fn (): array => Video::orderBy('round')->distinct()->pluck('round', 'round')->all()),
            SelectFilter::make('user_id')->label('Площадка')->searchable()->options(fn (): array => User::where('is_admin', false)->orderBy('login')->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->login.' · '.$user->name])->all()),
        ], layout: FiltersLayout::AboveContent)->filtersFormColumns(4)->deferFilters(false);
    }

    public static function getPages(): array
    {
        return ['index' => ManageVideos::route('/')];
    }
}
