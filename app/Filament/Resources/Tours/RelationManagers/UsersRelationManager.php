<?php

namespace App\Filament\Resources\Tours\RelationManagers;

use App\Models\User;
use App\Services\AssignmentImport;
use Filament\Actions\Action;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class UsersRelationManager extends RelationManager
{
    protected static string $relationship = 'users';

    protected static ?string $title = 'Площадки тура';

    public function table(Table $table): Table
    {
        $tour = $this->getOwnerRecord();
        $completed = fn (Builder $query): Builder => $query->where('tour_id', $tour->id)->whereNotNull('uploaded_at');

        return $table->recordTitleAttribute('login')
            ->modelLabel('площадку')->pluralModelLabel('площадки')
            ->emptyStateHeading('Площадки ещё не назначены')
            ->emptyStateDescription('Выберите площадки из списка или загрузите файл с логинами.')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount(['videos as complete_count' => $completed]))
            ->defaultSort('login')
            ->columns([
                TextColumn::make('login')->label('Логин')->searchable()->sortable(),
                TextColumn::make('name')->label('Площадка')->searchable()->wrap()->sortable(),
                TextColumn::make('complete_count')->label('Видео')->sortable()->alignCenter(),
                TextColumn::make('status')->label('Загрузка')->badge()
                    ->state(fn (User $record): string => $record->complete_count ? 'Загружено' : 'Нет видео')
                    ->color(fn (User $record): string => $record->complete_count ? 'success' : 'warning'),
            ])
            ->filters([
                SelectFilter::make('progress')->label('Загрузка')->options(['missing' => 'Без загруженного видео', 'done' => 'Есть загруженные видео'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'missing' => $query->whereDoesntHave('videos', $completed),
                        'done' => $query->whereHas('videos', $completed),
                        default => $query,
                    }),
            ])
            ->headerActions([
                Action::make('distribution')->label('Импорт распределения')->color('gray')
                    ->modalHeading('Добавить площадки из файла')
                    ->modalDescription('Один логин в строке. Уже назначенные площадки сохранятся. Неизвестные логины и отключённые площадки остановят импорт.')
                    ->schema([
                        FileUpload::make('file')->label('Логины площадок')->required()->storeFiles(false)->maxSize(2048)
                            ->rules(['extensions:xlsx,csv,txt'])->helperText('Первый лист XLSX, CSV или TXT до 2 МБ. Столбец «Логин».')
                            ->hintAction(Action::make('template')->label('Скачать образец Excel')->url(route('excel', 'distribution'))),
                    ])->modalSubmitActionLabel('Добавить площадки')
                    ->action(function (array $data, AssignmentImport $import, Action $action): void {
                        try {
                            $counts = $import->assign($data['file'], $this->getOwnerRecord());
                        } catch (ValidationException $error) {
                            Notification::make()->danger()->title('Распределение не изменено')->body($error->getMessage())->persistent()->send();
                            $action->halt();
                        }
                        Notification::make()->success()->title("Добавлено — {$counts['added']}. Уже назначено — {$counts['existing']}.")->send();
                    }),
                AttachAction::make()->label('Привязать площадки')->modalHeading('Привязать площадки')->modalSubmitActionLabel('Привязать')
                    ->multiple()->attachAnother(false)->preloadRecordSelect()->recordSelectSearchColumns(['login', 'name'])
                    ->recordTitle(fn (User $record): string => $record->login.' · '.$record->name)
                    ->recordSelectOptionsQuery(fn (Builder $query): Builder => $query->where('is_admin', false)->where('active', true)->orderBy('login')),
            ])
            ->recordActions([
                DetachAction::make()->label('Отвязать')->requiresConfirmation()->modalHeading('Отвязать площадку от тура?')
                    ->modalDescription('Тур исчезнет из кабинета площадки. Видеозаписи сохранятся у администратора.')->modalSubmitActionLabel('Отвязать'),
            ]);
    }
}
