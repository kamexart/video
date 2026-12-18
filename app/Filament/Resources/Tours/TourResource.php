<?php

namespace App\Filament\Resources\Tours;

use App\Filament\Pages\UploadedVideos;
use App\Filament\Resources\Tours\Pages\CreateTour;
use App\Filament\Resources\Tours\Pages\EditTour;
use App\Filament\Resources\Tours\Pages\ListTours;
use App\Filament\Resources\Tours\RelationManagers\UsersRelationManager;
use App\Models\Tour;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class TourResource extends Resource
{
    protected static ?string $model = Tour::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?string $modelLabel = 'тур';

    protected static ?string $pluralModelLabel = 'Туры';

    protected static ?int $navigationSort = 0;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('subject_id')->label('Предмет')->relationship('subject', 'name')->searchable()->preload()->required(),
            DatePicker::make('held_on')->label('Дата проведения')->required()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('subject_id', $get('subject_id')))
                ->validationMessages(['unique' => 'У этого предмета уже есть тур на выбранную дату.'])
                ->helperText('Номер тура определяется автоматически по порядку дат предмета.'),
        ]);
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()->label('Удалить')->requiresConfirmation()->databaseTransaction()
            ->modalHeading('Удалить тур и его распределение?')
            ->modalDescription(fn (Tour $record): string => $record->subject->name.' · '.$record->held_on->format('d.m.Y').' · Тур '.$record->round.'. Будут сняты все назначения площадок ('.$record->users()->count().'). Следующие туры этого предмета получат новые номера. Видеозаписи и файлы в S3 сохранятся.'
                .($record->videos()->whereNull('uploaded_at')->exists() ? ' В туре есть незавершённые загрузки. Площадки не смогут их продолжить после удаления.' : ''))
            ->modalSubmitActionLabel('Удалить тур');
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('held_on')->emptyStateHeading('Добавьте тур или импортируйте расписание')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount([
                'users as submitted_count' => fn (Builder $users): Builder => $users->whereHas('videos', fn (Builder $videos): Builder => $videos->whereNotNull('uploaded_at')->whereColumn('videos.tour_id', 'tour_user.tour_id')),
            ]))
            ->columns([
                TextColumn::make('held_on')->label('Дата')->date('d.m.Y')->sortable(),
                TextColumn::make('subject.name')->label('Предмет')->sortable()->searchable()->wrap(),
                TextColumn::make('round')->label('Тур')->sortable()->alignCenter(),
                TextColumn::make('users_count')->counts('users')->label('Площадок')->sortable()->alignCenter(),
                TextColumn::make('submitted_count')->label('Загрузили')->alignCenter()->badge()->sortable()
                    ->formatStateUsing(fn (Tour $record): string => "$record->submitted_count из $record->users_count")
                    ->color(fn (Tour $record): string => ! $record->users_count ? 'gray' : ($record->submitted_count === $record->users_count ? 'success' : 'warning'))
                    ->description(fn (Tour $record): ?string => $record->submitted_count < $record->users_count ? 'Кто не загрузил?' : null)
                    ->url(fn (Tour $record): ?string => $record->users_count ? UploadedVideos::forTour($record) : null),
            ])->filters([
                SelectFilter::make('subject_id')->label('Предмет')->relationship('subject', 'name')->searchable()->preload(),
                SelectFilter::make('held_on')->label('Дата проведения')->options(fn (): array => Tour::orderBy('held_on')->distinct()->pluck('held_on')->mapWithKeys(fn ($date): array => [$date->toDateString() => $date->format('d.m.Y')])->all()),
            ])->recordActions([
                EditAction::make()->label('Редактировать'),
                self::deleteAction(),
            ]);
    }

    public static function getRelations(): array
    {
        return [UsersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTours::route('/'),
            'create' => CreateTour::route('/create'),
            'edit' => EditTour::route('/{record}/edit'),
        ];
    }
}
