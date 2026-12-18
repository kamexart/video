<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Models\User;
use App\Models\Video;
use App\Services\VideoStorage;
use Aws\Command;
use Aws\S3\Exception\S3Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchiveProtectionTest extends TestCase
{
    use RefreshDatabase;

    private function uploadedVideo(): Video
    {
        $user = User::factory()->create();
        $tour = $user->tours()->create(['held_on' => '2026-12-10', 'subject_id' => Subject::firstOrFail()->id]);
        $this->actingAs($user);

        return $tour->videos()->create(['user_id' => $user->id, 'name' => 'Зал 1.mp4', 'size' => 4500, 'object_key' => 'test/key.mp4', 'uploaded_at' => now()]);
    }

    public function test_archived_video_cannot_be_removed_even_from_an_old_tab(): void
    {
        $video = $this->uploadedVideo();
        $video->update(['archived_at' => now()]);
        $this->mock(VideoStorage::class)->shouldNotReceive('exists', 'remove');

        $this->deleteJson("/videos/$video->id")->assertConflict();
        $this->patchJson("/videos/$video->id", ['name' => 'Новое имя'])->assertConflict();

        $this->get('/')->assertOk()->assertSee('Зал 1.mp4')->assertSee('В архиве');
        $this->assertModelExists($video);
    }

    public function test_manual_removal_in_s3_keeps_the_row_and_blocks_deletion(): void
    {
        $video = $this->uploadedVideo();
        $storage = $this->mock(VideoStorage::class);
        $storage->shouldReceive('exists')->once()->andReturn(false);
        $storage->shouldNotReceive('remove');

        $this->deleteJson("/videos/$video->id")->assertConflict();

        $this->assertNotNull($video->refresh()->archived_at);
        $this->assertSame('Зал 1.mp4', $video->name);
        $this->assertSame(4500, $video->size);
    }

    public function test_storage_outage_does_not_mark_archived_or_remove_video(): void
    {
        $video = $this->uploadedVideo();
        $storage = $this->mock(VideoStorage::class);
        $storage->shouldReceive('exists')->once()->andThrow(new S3Exception('Unavailable', new Command('HeadObject')));
        $storage->shouldNotReceive('remove');

        $this->deleteJson("/videos/$video->id")->assertServiceUnavailable();

        $this->assertDatabaseHas('videos', ['id' => $video->id, 'archived_at' => null]);
    }

    public function test_user_cannot_sync_another_site(): void
    {
        $video = $this->uploadedVideo();
        $this->mock(VideoStorage::class)->shouldNotReceive('sync');

        $this->actingAs(User::factory()->create())->postJson("/tours/$video->tour_id/sync")->assertForbidden();

        $this->assertDatabaseHas('videos', ['id' => $video->id, 'archived_at' => null]);
    }
}
