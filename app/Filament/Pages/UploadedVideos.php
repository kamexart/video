<?php

namespace App\Filament\Pages;

use App\Models\Subject;
use App\Models\Tour;
use App\Models\User;
use App\Models\Video;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Livewire\Attributes\Url;

class UploadedVideos extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.uploaded-videos';

    protected static ?string $title = 'Загруженные видео';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?int $navigationSort = 1;

    #[Url(as: 'filters')]
    public ?array $tableFilters = null;

    public static function forTour(Tour $tour): string
    {
        $filters = ['tour' => ['value' => (string) $tour->id]];
        if ($tour->submitted_count < $tour->users_count) {
            $filters['progress'] = ['value' => 'missing'];
        }

        return self::getUrl(['filters' => $filters]);
    }

    public function getSubheading(): string
    {
        return 'По каждой назначенной площадке учитываются завершённые загрузки, включая записи в архиве.';
    }

    public function getTableRecordKey(Model|array $record): string
    {
        return $record->tour_id.'-'.$record->id;
    }

    private function assignments(): Builder
    {
        $totals = Video::query()->whereNotNull('uploaded_at')->whereNotNull('tour_id')
            ->groupBy('tour_id', 'user_id')->selectRaw('tour_id,user_id,count(*) as total,max(uploaded_at) as last_upload');

        return User::query()->join('tour_user as assignment', 'assignment.user_id', '=', 'users.id')
            ->join('tours', 'tours.id', '=', 'assignment.tour_id')
            ->join('subjects', 'subjects.id', '=', 'tours.subject_id')
            ->leftJoinSub($totals, 'uploads', fn (JoinClause $join) => $join->on('uploads.user_id', '=', 'users.id')->on('uploads.tour_id', '=', 'tours.id'))
            ->select('users.id', 'users.login', 'users.name', 'tours.id as tour_id', 'tours.held_on', 'tours.round', 'subjects.name as subject_name', 'uploads.last_upload')
            ->selectRaw('coalesce(uploads.total,0) as video_count');
    }

    public function table(Table $table): Table
    {
        return $table->query($this->assignments())
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tours.held_on')->orderBy('subjects.name')->orderBy('users.login'))
            ->emptyStateHeading('Нет площадок для отображения')
            ->emptyStateDescription('Проверьте фильтры и распределение площадок в турах.')
            ->columns([
                TextColumn::make('held_on')->label('Дата')->date('d.m.Y')->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('tours.held_on', $direction)),
                TextColumn::make('subject_name')->label('Предмет')->wrap()->searchable(query: fn (Builder $query, string $search): Builder => $query->where('subjects.name', 'like', "%$search%")),
                TextColumn::make('round')->label('Тур')->alignCenter(),
                TextColumn::make('login')->label('Логин')->searchable()->sortable(),
                TextColumn::make('name')->label('Площадка')->searchable(query: fn (Builder $query, string $search): Builder => $query->where('users.name', 'like', "%$search%"))->wrap(),
                TextColumn::make('video_count')->label('Видео')->alignCenter()->badge()
                    ->color(fn (int $state): string => $state ? 'success' : 'warning')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('video_count', $direction)),
                TextColumn::make('last_upload')->label('Последняя загрузка, МСК')->dateTime('d.m.Y H:i')->placeholder('—'),
            ])->filters([
                SelectFilter::make('tour')->label('Конкретный тур')->searchable()->columnSpanFull()->options(fn (): array => Tour::with('subject')->orderBy('held_on')->get()->mapWithKeys(fn (Tour $tour): array => [$tour->id => $tour->held_on->format('d.m.Y').' · '.$tour->subject->name.' · Тур '.$tour->round])->all())
                    ->attribute('assignment.tour_id'),
                SelectFilter::make('subject')->label('Предмет')->attribute('tours.subject_id')->searchable()
                    ->options(fn (): array => Subject::whereIn('id', Tour::select('subject_id'))->orderBy('name')->pluck('name', 'id')->all()),
                SelectFilter::make('date')->label('Дата проведения')->attribute('tours.held_on')->searchable()
                    ->options(fn (): array => Tour::orderBy('held_on')->distinct()->pluck('held_on')->mapWithKeys(fn ($date): array => [$date->toDateString() => $date->format('d.m.Y')])->all()),
                SelectFilter::make('round')->label('Номер тура')->attribute('tours.round')
                    ->options(fn (): array => Tour::orderBy('round')->distinct()->pluck('round', 'round')->all()),
                SelectFilter::make('progress')->label('Загрузка')->options(['missing' => 'Не загрузили', 'done' => 'Загрузили'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'missing' => $query->whereNull('uploads.total'),
                        'done' => $query->whereNotNull('uploads.total'),
                        default => $query,
                    }),
                SelectFilter::make('site')->label('Площадка')->attribute('assignment.user_id')->searchable()->columnSpanFull()
                    ->options(fn (): array => User::has('tours')->orderBy('login')->get(['id', 'login', 'name'])->mapWithKeys(fn (User $site): array => [$site->id => $site->login.' · '.$site->name])->all()),
            ], layout: FiltersLayout::Dropdown)
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label('Фильтры'))
            ->filtersFormWidth(Width::TwoExtraLarge)->filtersFormColumns(['sm' => 2])->deferFilters(false);
    }
}
