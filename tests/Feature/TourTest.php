<?php

namespace Tests\Feature;

use App\Filament\Resources\Tours\Pages\CreateTour;
use App\Filament\Resources\Tours\Pages\EditTour;
use App\Filament\Resources\Tours\Pages\ListTours;
use App\Filament\Resources\Tours\RelationManagers\UsersRelationManager;
use App\Models\Subject;
use App\Models\Tour;
use App\Models\User;
use App\Services\TourSchedule;
use Database\Seeders\InitialSchedule2026;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class TourTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    private function sheet(array $rows): UploadedFile
    {
        $file = UploadedFile::fake()->create('schedule.xlsx');
        $writer = new Writer;
        $writer->openToFile($file->getRealPath());
        $writer->addRow(Row::fromValues(['Предмет', 'Дата проведения']));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return $file;
    }

    public function test_filament_crud_renumbers_and_deletes_only_the_chosen_distribution(): void
    {
        $subject = Subject::firstOrFail();
        $this->get('/admin/tours')->assertOk()->assertSee('Добавить тур')->assertSee('Импорт расписания');
        Livewire::test(CreateTour::class)->fillForm(['held_on' => '2027-01-23', 'subject_id' => $subject->id])->call('create')->assertHasNoFormErrors();
        $first = Tour::sole();
        Livewire::test(CreateTour::class)->fillForm(['held_on' => '2027-01-23', 'subject_id' => $subject->id])->call('create')->assertHasFormErrors(['held_on']);
        $next = Tour::factory()->create(['held_on' => '2027-01-24']);
        $user = User::factory()->create();
        $user->tours()->attach([$first->id, $next->id]);
        $video = $first->videos()->create(['user_id' => $user->id, 'name' => 'demo.mp4', 'object_key' => 'test', 'size' => 20, 'uploaded_at' => now()]);
        $this->get("/admin/tours/$first->id/edit")->assertOk();
        Livewire::test(EditTour::class, ['record' => $first->id])->fillForm(['held_on' => '2027-01-25'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(1, $next->refresh()->round);
        $this->assertSame(2, $first->refresh()->round);
        Livewire::test(ListTours::class)->assertCanSeeTableRecords([$next, $first])->mountTableAction('delete', $next)->assertMountedActionModalSee('Удалить тур и его распределение?')->callMountedTableAction();
        $this->assertModelMissing($next);
        $this->assertSame(1, $first->refresh()->round);
        $this->assertDatabaseCount('tour_user', 1);
        Livewire::test(EditTour::class, ['record' => $first->id])->callAction('delete');
        $this->assertDatabaseCount('tours', 0);
        $this->assertDatabaseCount('tour_user', 0);
        $this->assertNull($video->refresh()->tour_id);
        $this->assertSame('2027-01-23', $video->held_on->toDateString());
        $this->assertSame($user->id, $video->user_id);
        $this->get('/admin/videos')->assertOk()->assertSee('demo.mp4');
    }

    public function test_import_action_requires_consent_and_replaces_the_only_schedule(): void
    {
        $tour = Tour::factory()->create();
        $tour->users()->attach(User::factory()->create());
        $rows = [['Биология', '30 января, 1 февраля'], ['Информатика (ИИ, ИБ, РТ, ПРОГ)', '23, 24, 25 января'], ['Технология', '09.02.2027'], ['Труд (технология)', '8 февраля'], ['История', '1 декабря 2026 г.']];
        Livewire::test(ListTours::class)->callAction('import', ['season' => 2026, 'file' => $this->sheet($rows), 'confirm' => false])->assertHasActionErrors(['confirm']);
        $this->assertDatabaseCount('tour_user', 1);
        Livewire::test(ListTours::class)->callAction('import', ['season' => 2026, 'file' => $this->sheet([['История', '32 января']]), 'confirm' => true]);
        $this->assertModelExists($tour);
        $this->assertDatabaseCount('tour_user', 1);
        Livewire::test(ListTours::class)->callAction('import', ['season' => 2026, 'file' => $this->sheet($rows), 'confirm' => true])->assertHasNoActionErrors();
        $this->assertDatabaseCount('tours', 19);
        $this->assertDatabaseCount('tour_user', 0);
        $this->assertDatabaseHas('tours', ['held_on' => '2027-02-01', 'round' => 2]);
        $this->assertDatabaseHas('tours', ['held_on' => '2026-12-01', 'round' => 1]);
    }

    public function test_sample_and_export_round_trip_all_profiles(): void
    {
        $this->seed(InitialSchedule2026::class);
        $schedule = app(TourSchedule::class);
        $file = new UploadedFile(public_path('calendar-2026-2027.xlsx'), 'sample.xlsx', null, null, true);
        $this->assertSame(60, $schedule->replace($file, 2026));
        $this->assertSame(31, Tour::distinct()->count('subject_id'));
        $this->assertSame(4, Tour::where('held_on', '2027-01-25')->where('round', 3)->count());
        $this->assertSame(2, Tour::where('held_on', '2027-02-09')->where('round', 2)->count());
        $download = $this->get('/excel/tours')->assertDownload('tours.xlsx');
        $export = UploadedFile::fake()->createWithContent('export.xlsx', $download->streamedContent());
        $this->assertSame(60, $schedule->replace($export, 2026));
    }

    public function test_invalid_dates_and_unknown_subjects_keep_schedule(): void
    {
        $tour = Tour::factory()->create();
        foreach (['29 февраля', '01.01.2028', '20, 20 января', '12', 'не указано', '30 января'] as $date) {
            try {
                app(TourSchedule::class)->replace($this->sheet([[$date === '30 января' ? 'Неизвестно' : 'Биология', $date]]), 2026);
                $this->fail('Некорректный файл принят');
            } catch (ValidationException) {
                $this->assertModelExists($tour);
            }
        }
    }

    public function test_downloadable_workbooks_have_importable_headers(): void
    {
        $this->get('/import')->assertOk()->assertSee(route('excel', 'sites'));
        Livewire::test(ListTours::class)->mountAction('import')
            ->assertMountedActionModalSee('Скачать образец Excel')
            ->assertMountedActionModalSee('Все действующие туры и их распределения будут удалены');
        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => Tour::factory()->create(), 'pageClass' => EditTour::class,
        ])->mountTableAction('distribution')->assertMountedActionModalSee('Скачать образец Excel');
        foreach (['schedule' => ['Предмет', 'Дата проведения'], 'distribution' => ['Логин'], 'sites' => ['Логин', 'Пароль', 'Площадка']] as $type => $header) {
            $response = $this->get("/excel/$type")->assertDownload("$type.xlsx");
            $file = UploadedFile::fake()->createWithContent('sample.xlsx', $response->streamedContent());
            $reader = new Reader;
            $reader->open($file->getRealPath());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $this->assertSame($header, $row->toArray());
                    break 2;
                }
            }
            $reader->close();
        }
    }
}
