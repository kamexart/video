<?php

namespace App\Filament\Resources\Tours\Pages;

use App\Filament\Resources\Tours\TourResource;
use App\Models\Video;
use App\Services\TourSchedule;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Validation\ValidationException;

class ListTours extends ListRecords
{
    protected static string $resource = TourResource::class;

    protected function getHeaderActions(): array
    {
        $year = now()->subMonthsNoOverflow(8)->year;

        return [
            Action::make('export')->label('Скачать Excel')->color('gray')->url(route('excel', 'tours')),
            Action::make('import')->label('Импорт расписания')->color('gray')->icon('heroicon-o-arrow-up-tray')
                ->modalHeading('Заменить расписание?')
                ->modalDescription(fn (): string => 'Все действующие туры и их распределения будут удалены, даже если даты совпадают. Площадки, видеозаписи и файлы в S3 сохранятся. При ошибке в файле расписание не изменится.'
                    .(Video::whereNotNull('tour_id')->whereNull('uploaded_at')->exists() ? ' Есть незавершённые загрузки. Площадки не смогут их продолжить после замены.' : ''))
                ->modalSubmitActionLabel('Заменить расписание')
                ->schema([
                    Select::make('season')->label('Учебный год для определения дат')->required()->default($year)
                        ->options(collect(range($year - 2, $year + 3))->mapWithKeys(fn (int $y): array => [$y => $y.'/'.($y + 1)])->all()),
                    FileUpload::make('file')->label('Расписание Excel')->storeFiles(false)->maxSize(2048)->required()
                        ->rules(['extensions:xlsx'])->hintAction(Action::make('template')->label('Скачать образец Excel')->url(route('excel', 'schedule')))
                        ->helperText('Первый лист XLSX. Столбцы «Предмет» и «Дата проведения». Подойдут дата Excel или «23, 24, 25 января». Укажите профиль в скобках или общий предмет для всех профилей.'),
                    Checkbox::make('confirm')->label('Подтверждаю удаление текущих туров и распределений')->accepted()->validationMessages(['accepted' => 'Подтвердите замену расписания.']),
                ])
                ->action(function (array $data, TourSchedule $schedule, Action $action): void {
                    try {
                        $count = $schedule->replace($data['file'], (int) $data['season']);
                    } catch (ValidationException $error) {
                        Notification::make()->danger()->title('Расписание не изменено')->body($error->getMessage())->persistent()->send();
                        $action->halt();
                    }
                    $this->resetTable();
                    Notification::make()->success()->title("Расписание заменено. Туров — $count.")->send();
                }),
            CreateAction::make()->label('Добавить тур'),
        ];
    }
}
