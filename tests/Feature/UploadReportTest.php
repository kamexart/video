<?php

namespace Tests\Feature;

use App\Filament\Pages\UploadedVideos;
use App\Filament\Resources\Tours\Pages\ListTours;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UploadReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_and_report_are_scoped_to_assigned_sites_and_completed_videos(): void
    {
        $tour = Tour::factory()->create(['held_on' => '2027-01-23']);
        $other = Tour::factory()->create(['held_on' => '2027-01-24']);
        $done = User::factory()->create(['login' => 'DONE01']);
        $pending = User::factory()->create(['login' => 'PENDING02']);
        $missing = User::factory()->create(['login' => 'NONE03']);
        $detached = User::factory()->create(['login' => 'REMOVED04']);
        $tour->users()->attach([$done->id, $pending->id, $missing->id]);
        $other->users()->attach($missing);
        foreach ([[$tour, $done, true], [$tour, $done, true], [$tour, $pending, false], [$tour, $detached, true], [$other, $missing, true]] as $i => [$event,$user,$complete]) {
            $event->videos()->create(['user_id' => $user->id, 'size' => 10, 'name' => "video$i.mp4", 'object_key' => "key$i", 'uploaded_at' => $complete ? now() : null, 'archived_at' => $complete ? now() : null]);
        }
        $this->actingAs($done)->get('/admin/uploaded-videos')->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $list = Livewire::test(ListTours::class)->assertSee('1 из 3')->assertSee('1 из 1')->assertSee('Кто не загрузил?');
        $row = $list->instance()->getTableRecords()->firstWhere('id', $tour->id);
        $link = UploadedVideos::forTour($row);
        $this->get($link)->assertOk()->assertSee('PENDING02')->assertSee('NONE03')->assertDontSee('DONE01')->assertDontSee('REMOVED04');
        $page = Livewire::test(UploadedVideos::class)->assertSee('DONE01')->assertDontSee('REMOVED04');
        $this->assertSame(4, $page->instance()->getTableRecords()->total());
        $page->filterTable('tour', (string) $tour->id)->filterTable('progress', 'done');
        $records = $page->instance()->getTableRecords();
        $this->assertSame(1, $records->total());
        $this->assertSame(2, $records->first()->video_count);
        $page->filterTable('progress', 'missing')->searchTable('NONE03');
        $this->assertSame(1, $page->instance()->getTableRecords()->total());
        $page->sortTable('held_on')->assertSee('NONE03');
        $report = Livewire::test(UploadedVideos::class)->assertSee('Фильтры')
            ->filterTable('site', (string) $missing->id)
            ->filterTable('subject', (string) $tour->subject_id);
        $this->assertSame(2, $report->instance()->getTableRecords()->total());
        $report->filterTable('round', '2')->filterTable('date', '2027-01-24')->filterTable('progress', 'done');
        $this->assertSame($other->id, $report->instance()->getTableRecords()->sole()->tour_id);
        $report->filterTable('date', '2027-01-23');
        $this->assertSame(0, $report->instance()->getTableRecords()->total());
        $report->resetTableFilters();
        $this->assertSame(4, $report->instance()->getTableRecords()->total());
    }
}
