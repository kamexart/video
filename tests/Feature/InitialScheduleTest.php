<?php

namespace Tests\Feature;

use App\Models\Tour;
use App\Models\User;
use App\Services\VideoPath;
use Database\Seeders\InitialSchedule2026;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class InitialScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_exports_require_explicit_mode_and_are_applied_atomically(): void
    {
        $this->seed(InitialSchedule2026::class);
        $files = [];
        $sites = User::orderBy('id')->limit(2)->get();
        $password = bin2hex(random_bytes(12));
        try {
            foreach ($sites as $site) {
                $path = tempnam(sys_get_temp_dir(), 'test');
                rename($path, $path.'.xlsx');
                $path .= '.xlsx';
                $files[] = $path;
                $writer = new Writer;
                $writer->openToFile($path);
                $writer->addRow(Row::fromValues(['Логин', 'Пароль от mail (запись видео)', 'ФИО директора', 'Телефон директора']));
                $writer->addRow(Row::fromValues([$site->login.'@example.org', $password, 'test', 123]));
                $writer->close();
            }
            $args = ['file' => $files[0], '--also' => [$files[1]], '--mail-export' => true];
            $this->artisan('sites:passwords', ['file' => $files[0]])->assertFailed();
            $this->artisan('sites:passwords', ['--also' => [$files[0]]] + $args)->assertFailed();
            $this->artisan('sites:passwords', ['--check' => true] + $args)->assertSuccessful();
            $this->assertSame(0, User::where('active', true)->count());
            $this->artisan('sites:passwords', $args)->assertSuccessful();
            $this->assertSame(2, User::where('active', true)->count());
            $this->post('/login', ['login' => $sites->last()->login, 'password' => $password])->assertRedirect('/');
            $this->assertAuthenticatedAs($sites->last());
        } finally {
            gc_collect_cycles();
            foreach ($files as $file) {
                unlink($file);
            }
        }
    }

    public function test_password_file_opens_only_matching_sites_and_login_works(): void
    {
        $this->seed(InitialSchedule2026::class);
        $site = User::firstOrFail();
        $file = tempnam(sys_get_temp_dir(), 'sites');
        rename($file, $file.'.xlsx');
        $file .= '.xlsx';
        try {
            $password = bin2hex(random_bytes(12));
            $writer = new Writer;
            $writer->openToFile($file);
            $writer->addRow(Row::fromValues(['Логин', 'Пароль']));
            $writer->addRow(Row::fromValues([$site->login, $password]));
            $writer->close();
            $this->artisan('sites:passwords', ['file' => $file])->assertSuccessful();
            $this->assertTrue(Hash::check($password, $site->refresh()->password));
            $this->assertSame(1, User::where('active', true)->count());
            $this->post('/login', ['login' => $site->login, 'password' => $password])->assertRedirect('/');
            $this->assertAuthenticatedAs($site);
            $this->artisan('sites:passwords', ['file' => $file])->assertFailed();
        } finally {
            unlink($file);
        }
    }

    public function test_starting_schedule_matches_all_sites_and_profiles_and_is_repeatable(): void
    {
        $this->seed(InitialSchedule2026::class);
        $this->seed(InitialSchedule2026::class);
        $this->assertDatabaseCount('users', 166);
        $this->assertDatabaseCount('subjects', 31);
        $this->assertDatabaseCount('tours', 60);
        $this->assertDatabaseCount('tour_user', 529);
        $this->assertSame(0, User::where('active', true)->count());
        $this->assertSame(0, Tour::doesntHave('users')->count());
        foreach (['Ол. Эйлера' => 'Математика', 'Ол. Максвелла' => 'Физика', 'Ол. Струве' => 'Астрономия'] as $name => $base) {
            $links = fn (string $subject): array => DB::table('tour_user')->join('tours', 'tours.id', '=', 'tour_user.tour_id')->join('subjects', 'subjects.id', '=', 'tours.subject_id')->where('subjects.name', $subject)->orderBy('held_on')->orderBy('user_id')->get(['user_id', 'held_on', 'round'])->all();
            $this->assertNotEmpty($links($base));
            $this->assertEquals($links($base), $links($name));
        }
        foreach (User::all() as $site) {
            $this->assertMatchesRegularExpression(VideoPath::SITE_LOGIN, $site->login);
        }
        $site = User::whereLogin('test_site_1')->firstOrFail();
        $this->assertSame(5, $site->tours()->count());
        $this->assertStringContainsString('/'.$site->login.'/', VideoPath::key($site->tours()->first(), $site, 'test.mp4'));
    }
}
