<?php

namespace Tests\Feature;

use App\Filament\Resources\Tours\Pages\EditTour;
use App\Filament\Resources\Tours\RelationManagers\UsersRelationManager;
use App\Models\Tour;
use App\Models\User;
use App\Services\AssignmentImport;
use App\Services\VideoStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class AssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_only_access_and_old_pages_are_removed(): void
    {
        $this->actingAs(User::factory()->create())->get('/')->assertOk()->assertSee('Пока нет туров');
        $this->get('/admin/tours')->assertForbidden();
        $this->get('/admin/tours/create')->assertForbidden();
        $this->get('/excel/distribution')->assertForbidden();
        $this->get('/calendar')->assertNotFound();
        $this->get('/assignments')->assertNotFound();
    }

    public function test_csv_deduplicates_and_preserves_leading_zeroes(): void
    {
        $tour = Tour::factory()->create();
        $site = User::factory()->create(['login' => 'X1']);
        User::factory()->create(['login' => '007']);
        $file = UploadedFile::fake()->createWithContent('list.csv', "\xEF\xBB\xBFЛогин\r\nX1\r\n007\r\nx1\r\n");
        $this->assertSame(['added' => 2, 'existing' => 0], app(AssignmentImport::class)->assign($file, $tour));
        $this->assertSame(['added' => 0, 'existing' => 1], app(AssignmentImport::class)->assign(UploadedFile::fake()->createWithContent('repeat.txt', "X1\n"), $tour));
        $this->assertDatabaseCount('tour_user', 2);
        $this->actingAs($site)->get('/')->assertOk()->assertSee('Тур 1');
    }

    public function test_unknown_inactive_and_admin_logins_block_the_entire_import(): void
    {
        User::factory()->create(['is_admin' => true, 'login' => 'boss']);
        User::factory()->create(['login' => 'south']);
        User::factory()->create(['login' => 'old', 'active' => false]);
        $file = UploadedFile::fake()->createWithContent('list.txt', "south\nabsent\nold\nboss");
        try {
            app(AssignmentImport::class)->assign($file, Tour::factory()->create());
            $this->fail('Недопустимые логины приняты');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('absent', $error->getMessage());
            $this->assertDatabaseCount('tour_user', 0);
        }
    }

    public function test_relation_manager_attach_import_filter_and_detach(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $tour = Tour::factory()->create();
        $first = User::factory()->create(['login' => 'MSK001']);
        $second = User::factory()->create(['login' => 'MSK002']);
        $manager = Livewire::test(UsersRelationManager::class, ['ownerRecord' => $tour, 'pageClass' => EditTour::class])
            ->callTableAction('attach', null, ['recordId' => [$first->id]])->assertHasNoTableActionErrors();
        $this->assertDatabaseHas('tour_user', ['tour_id' => $tour->id, 'user_id' => $first->id]);
        $file = UploadedFile::fake()->create('list.xlsx');
        $writer = new Writer;
        $writer->openToFile($file->getRealPath());
        $writer->addRow(Row::fromValues(['Номер', 'Логин']));
        $writer->addRow(Row::fromValues([100, 'MSK002']));
        $writer->close();
        $manager->callTableAction('distribution', null, ['file' => $file])->assertHasNoTableActionErrors();
        $this->assertDatabaseCount('tour_user', 2);
        $tour->videos()->create(['user_id' => $first->id, 'name' => 'done.mp4', 'size' => 1, 'object_key' => 'demo', 'uploaded_at' => now(), 'archived_at' => now()]);
        $tour->videos()->create(['user_id' => $second->id, 'name' => 'pending.mp4', 'size' => 1, 'object_key' => 'pending', 'upload_id' => 'id']);
        $manager->assertCanSeeTableRecords([$first, $second])
            ->filterTable('progress', 'missing')->assertCanSeeTableRecords([$second])->assertCanNotSeeTableRecords([$first])
            ->filterTable('progress', 'done')->assertCanSeeTableRecords([$first])->assertCanNotSeeTableRecords([$second])
            ->callTableAction('detach', $first);
        $this->assertDatabaseCount('tour_user', 1);
        $this->assertDatabaseCount('videos', 2);
        $this->assertModelExists($first);
    }

    public function test_sites_sharing_a_tour_cannot_access_each_others_videos_or_resume_their_uploads(): void
    {
        $tour = Tour::factory()->create();
        $first = User::factory()->create(['login' => 'north']);
        $second = User::factory()->create(['login' => 'south']);
        $tour->users()->attach([$first->id, $second->id]);
        $foreign = $tour->videos()->create(['user_id' => $first->id, 'name' => 'private.mp4', 'size' => 12, 'object_key' => 'private', 'uploaded_at' => now()]);
        $this->actingAs($second)->get("/tours/$tour->id")->assertOk()->assertDontSee('private.mp4');
        $this->deleteJson("/videos/$foreign->id")->assertForbidden();
        $this->patchJson("/videos/$foreign->id", ['name' => 'other'])->assertForbidden();
        $mock = $this->mock(VideoStorage::class);
        $mock->shouldReceive('start')->twice()->andReturn('one', 'two');
        $mock->shouldNotReceive('parts');
        $data = ['name' => 'test.mp4', 'size' => 234, 'fingerprint' => str_repeat('b', 64)];
        $a = $this->actingAs($first)->postJson("/tours/$tour->id/videos", $data)->assertOk()->json('id');
        $b = $this->actingAs($second)->postJson("/tours/$tour->id/videos", $data)->assertOk()->json('id');
        $this->assertNotSame($a, $b);
        $this->postJson("/videos/$a/parts/1")->assertForbidden();
        $this->postJson("/videos/$a/complete")->assertForbidden();
        $tour->users()->detach($second);
        $this->postJson("/videos/$b/parts/1")->assertForbidden();
    }
}
