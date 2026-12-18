<?php

namespace Tests\Feature;

use App\Filament\Resources\Videos\Pages\ManageVideos;
use App\Models\Subject;
use App\Models\Tour;
use App\Models\User;
use App\Models\Video;
use App\Services\VideoStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    private function tour(User $user): Tour
    {
        $tour = Tour::firstOrCreate(['held_on' => '2026-11-04', 'subject_id' => Subject::firstOrFail()->id]);
        $tour->users()->syncWithoutDetaching([$user->id]);

        return $tour;
    }

    private function video(User $user): Video
    {
        return $this->tour($user)->videos()->create(['user_id' => $user->id, 'name' => 'A.mp4', 'size' => 5, 'object_key' => 'private/key.mp4', 'uploaded_at' => now()->subDays(5)]);
    }

    public function test_site_cannot_create_its_own_tour(): void
    {
        $user = User::factory()->create(['login' => 'Point01']);
        $tour = $this->tour($user);

        $this->actingAs($user)->post('/tours', ['held_on' => '2026-11-04', 'subject_id' => $tour->subject_id])->assertNotFound();

        $this->assertDatabaseCount('tours', 1);
        $this->assertDatabaseHas('tours', ['held_on' => '2026-11-04']);
    }

    public function test_site_cannot_use_admin_pages_or_download_video(): void
    {
        $user = User::factory()->create();
        $video = $this->video($user);

        $this->actingAs($user)->get('/admin/videos')->assertForbidden();
        $this->get('/import')->assertForbidden();
        $this->post('/import')->assertForbidden();
        $this->get('/')->assertOk()->assertSee('A.mp4')->assertDontSee('private/key.mp4');
        $this->get("/videos/$video->id/download")->assertNotFound();
    }

    public function test_other_sites_cannot_read_change_sign_complete_or_delete_video(): void
    {
        $video = $this->video(User::factory()->create());
        $this->mock(VideoStorage::class)->shouldNotReceive('remove', 'complete', 'start', 'sign');

        $this->actingAs(User::factory()->create())->get("/tours/$video->tour_id")->assertForbidden();
        $this->postJson("/tours/$video->tour_id/videos")->assertForbidden();
        $this->patchJson("/videos/$video->id", ['name' => 'B.mp4'])->assertForbidden();
        $this->postJson("/videos/$video->id/parts/1")->assertForbidden();
        $this->postJson("/videos/$video->id/complete")->assertForbidden();
        $this->deleteJson("/videos/$video->id")->assertForbidden();

        $this->assertDatabaseHas('videos', ['id' => $video->id, 'name' => 'A.mp4']);
    }

    public function test_issuer_and_expiration_are_checked_at_login(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $url = $user->loginUrl($admin);

        $this->get($url.'&extra=1')->assertForbidden();
        $admin->forceFill(['active' => false])->save();
        $this->get($url)->assertForbidden();
        $admin->forceFill(['active' => true])->save();
        $this->travel(121)->minutes();
        $this->get($url)->assertForbidden();
        $this->assertGuest();
    }

    public function test_signed_link_authenticates_site_but_not_an_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create();
        $forbidden = URL::temporarySignedRoute('impersonate', now()->addHour(), ['user' => $admin->id, 'issued_by' => $admin->id]);

        $this->get($forbidden)->assertForbidden();
        $this->get($user->loginUrl($admin))->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_csv_creates_only_sites_and_hashes_passwords(): void
    {
        $file = UploadedFile::fake()->createWithContent('import.csv', "\xEF\xBB\xBFЛогин;Пароль;Площадка;is_admin\r\nnorth;abcde12345;Север;1\r\nsouth;abcde56789;Юг;1");

        $this->actingAs(User::factory()->create(['is_admin' => true]))->post('/import', ['file' => $file])->assertSessionHasNoErrors()->assertRedirect('/import');

        $this->assertDatabaseHas('users', ['name' => 'Север', 'login' => 'north', 'is_admin' => false]);
        $this->assertDatabaseHas('users', ['name' => 'Юг', 'login' => 'south', 'is_admin' => false]);
        $this->assertTrue(Hash::check('abcde12345', User::whereLogin('north')->firstOrFail()->password));
    }

    public function test_xlsx_import_uses_column_names(): void
    {
        $file = UploadedFile::fake()->create('sites.xlsx');
        $writer = new Writer;
        $writer->openToFile($file->getRealPath());
        $writer->addRow(Row::fromValues(['name', 'login', 'password']));
        $writer->addRow(Row::fromValues(['West', 'west', 'west123456']));
        $writer->close();

        $this->actingAs(User::factory()->create(['is_admin' => true]))->post('/import', ['file' => $file])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['name' => 'West', 'login' => 'west', 'is_admin' => false]);
    }

    public function test_existing_login_rejects_whole_file(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'login' => 'boss']);
        $file = UploadedFile::fake()->createWithContent('sites.csv', "login,password,name\nsite,012345678,Site\nboss,876543210,Other");

        $this->actingAs($admin)->post('/import', ['file' => $file])->assertSessionHasErrors('file');

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['login' => 'boss', 'name' => $admin->name]);
    }

    public function test_ten_gibibyte_file_resumes_and_only_valid_part_numbers_can_be_signed(): void
    {
        config(['filesystems.disks.s3.key' => 'test', 'filesystems.disks.s3.secret' => 'test', 'filesystems.disks.s3.bucket' => 'unit-test', 'filesystems.disks.s3.endpoint' => 'http://127.0.0.1:9999', 'filesystems.disks.s3.region' => 'us-east-1']);
        $user = User::factory()->create(['login' => 'Point01']);
        $tour = $this->tour($user);
        $data = ['name' => 'video.mp4', 'size' => 10737418240, 'fingerprint' => str_repeat('f', 64)];
        $mock = $this->partialMock(VideoStorage::class);
        $mock->shouldReceive('start')->once()->andReturn('upload-1');
        $mock->shouldReceive('parts')->once()->andReturn([1 => ['PartNumber' => 1, 'ETag' => 'abc']]);

        $response = $this->actingAs($user)->postJson("/tours/$tour->id/videos", $data);
        $id = $response->assertOk()->assertJsonPath('partSize', 33554432)->json('id');
        $this->postJson("/tours/$tour->id/videos", $data)->assertJsonPath('parts', [1])->assertJsonPath('id', $id);
        $this->postJson("/videos/$id/parts/320")->assertOk()->assertJsonStructure(['url']);
        $this->postJson("/videos/$id/parts/321")->assertUnprocessable();

        $this->assertDatabaseCount('videos', 1);
        $this->assertDatabaseHas('videos', ['size' => 10737418240, 'uploaded_at' => null]);
    }

    public function test_rename_preserves_key_and_deletion_calls_storage(): void
    {
        $user = User::factory()->create();
        $video = $this->video($user);
        $storage = $this->mock(VideoStorage::class);
        $storage->shouldReceive('exists')->twice()->andReturn(true);
        $storage->shouldReceive('remove')->once()->withArgs(fn (Video $v): bool => $v->object_key === 'private/key.mp4');

        $this->actingAs($user)->patchJson("/videos/$video->id", ['name' => 'Камера 1', 'object_key' => 'different'])->assertOk();
        $this->assertDatabaseHas('videos', ['name' => 'Камера 1', 'object_key' => 'private/key.mp4']);
        $this->deleteJson("/videos/$video->id")->assertOk();
        $this->assertModelMissing($video);
    }

    public function test_archive_keeps_remote_object_if_local_copy_is_truncated(): void
    {
        $video = $this->video(User::factory()->create());
        $root = Storage::fake('archive')->path('');
        $mock = $this->mock(VideoStorage::class);
        $mock->shouldReceive('downloadTo')->once()->andReturnUsing(fn (Video $v, string $path) => file_put_contents($path, 'abc'));
        $mock->shouldNotReceive('remove');

        $this->artisan('videos:archive', ['directory' => $root])->assertFailed();

        $this->assertDatabaseHas('videos', ['id' => $video->id, 'archived_at' => null, 'archive_path' => null]);
    }

    public function test_copy_command_keeps_completed_video_on_s3(): void
    {
        $video = $this->video(User::factory()->create());
        $root = Storage::fake('copy')->path('');
        $storage = $this->mock(VideoStorage::class);
        $storage->shouldReceive('downloadTo')->once()->andReturnUsing(fn (Video $v, string $path) => file_put_contents($path, 'abcde'));
        $storage->shouldNotReceive('remove', 'abortUpload');

        $this->artisan('videos:archive', ['directory' => $root])->assertSuccessful();

        $this->assertNull($video->refresh()->archived_at);
        $this->assertFileExists($video->archive_path);
        $this->assertSame(hash('sha256', 'abcde'), $video->sha256);
    }

    public function test_scheduled_sync_only_checks_availability(): void
    {
        $video = $this->video(User::factory()->create());
        $storage = $this->mock(VideoStorage::class);
        $storage->shouldReceive('sync')->once()->withArgs(fn ($videos) => $videos->first()->id === $video->id)->andReturn([]);
        $storage->shouldNotReceive('remove', 'abortUpload', 'downloadTo');

        $this->artisan('videos:sync')->assertSuccessful();

        $this->assertNull($video->refresh()->archived_at);
    }

    public function test_admin_filters_by_date_subject_and_site(): void
    {
        $site = User::factory()->create();
        $match = $this->video($site);
        $other = User::factory()->create();
        $otherSite = $this->tour($other)->videos()->create(['user_id' => $other->id, 'name' => 'B.mp4', 'size' => 1, 'object_key' => 'other-site']);
        $otherSubject = $site->tours()->create(['subject_id' => Subject::latest('id')->firstOrFail()->id, 'held_on' => '2026-11-04'])->videos()->create(['user_id' => $site->id, 'name' => 'C.mp4', 'size' => 1, 'object_key' => 'other-subject']);
        $otherDay = $site->tours()->create(['subject_id' => $match->tour->subject_id, 'held_on' => '2026-11-05'])->videos()->create(['user_id' => $site->id, 'name' => 'D.mp4', 'size' => 1, 'object_key' => 'other-day']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(ManageVideos::class)
            ->assertCanSeeTableRecords([$match, $otherSite, $otherDay, $otherSubject])
            ->filterTable('held_on', '2026-11-04')
            ->assertCanNotSeeTableRecords([$otherDay])
            ->filterTable('subject_id', $match->tour->subject_id)
            ->assertCanNotSeeTableRecords([$otherSubject])
            ->assertCanSeeTableRecords([$match, $otherSite])
            ->filterTable('user_id', $site->id)
            ->assertCanNotSeeTableRecords([$otherSite])
            ->assertCanSeeTableRecords([$match]);
    }
}
