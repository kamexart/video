<?php

namespace Tests\Feature;

use App\Models\Subject;
use App\Models\User;
use App\Services\VideoPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VideoPathTest extends TestCase
{
    use RefreshDatabase;

    public function test_key_contains_the_login_and_round_and_is_unique_for_equal_filenames(): void
    {
        $site = User::factory()->create(['login' => 'MSK001', 'name' => 'Школа']);
        $subject = Subject::whereName('Математика')->firstOrFail();
        $site->tours()->create(['held_on' => '2027-01-11', 'subject_id' => $subject->id]);
        $tour = $site->tours()->create(['held_on' => '2027-01-12', 'subject_id' => $subject->id]);

        $key = VideoPath::key($tour, $site, 'Камера 1.mp4');

        $this->assertMatchesRegularExpression('~^Видео олимпиады/2027-01-12/Математика/Тур 2/MSK001/Камера 1 \[[a-z0-9]{12}\]\.mp4$~u', $key);
        $this->assertNotSame($key, VideoPath::key($tour, $site, 'Камера 1.mp4'));
    }

    public function test_windows_device_login_is_rejected(): void
    {
        $site = User::factory()->create(['login' => 'CON']);
        $tour = $site->tours()->create(['held_on' => '2027-01-12', 'subject_id' => Subject::first()->id]);

        $this->expectException(ValidationException::class);
        VideoPath::key($tour, $site, 'test.mp4');
    }
}
