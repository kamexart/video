<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

final class InitialSchedule2026 extends Seeder
{
    /** @return array{dates:array<string,list<string>>,sites:array<string,array{name:string,subjects:list<string>,password?:string}>} */
    public static function data(): array
    {
        if (app()->runningUnitTests()) {
            return json_decode(file_get_contents(base_path('tests/initial-2026-2027.json')), true, 512, JSON_THROW_ON_ERROR);
        }
        $path = storage_path('app/private/initial-2026-2027.key');
        $key = is_readable($path) ? base64_decode(trim(file_get_contents($path)), true) : false;
        if (! $key || strlen($key) !== 32) {
            throw new RuntimeException('Для начальной миграции нужен ключ storage/app/private/initial-2026-2027.key');
        }
        $encrypted = file_get_contents(__DIR__.'/initial-2026-2027.json.enc');
        $json = (new Encrypter($key, 'AES-256-CBC'))->decryptString($encrypted);
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (count($data['sites']) !== 166 || count($data['dates']) !== 31) {
            throw new RuntimeException('Неполный стартовый набор площадок.');
        }
        foreach ($data['sites'] as $site) {
            if (password_get_info($site['password'] ?? '')['algoName'] !== 'bcrypt') {
                throw new RuntimeException('Некорректный хеш пароля площадки.');
            }
        }

        return $data;
    }

    public function run(): void
    {
        $data = self::data();
        DB::transaction(function () use ($data): void {
            $timestamps = ['created_at' => now(), 'updated_at' => now()];
            $tourIds = [];
            foreach ($data['dates'] as $name => $dates) {
                $subject = DB::table('subjects')->where('name', $name)->value('id') ?? DB::table('subjects')->insertGetId(['name' => $name] + $timestamps);
                foreach ($dates as $index => $date) {
                    $key = ['subject_id' => $subject, 'held_on' => $date];
                    $existing = DB::table('tours')->where($key)->first();
                    if ($existing && $existing->round !== $index + 1) {
                        throw new RuntimeException("Проверьте номер тура — $name, $date.");
                    }
                    $tourIds[$name][] = $existing->id ?? DB::table('tours')->insertGetId($key + ['round' => $index + 1] + $timestamps);
                }
            }
            foreach ($data['sites'] as $login => $site) {
                $user = DB::table('users')->where('login', $login)->first();
                if ($user && ($user->is_admin || $user->login !== $login || $user->name !== $site['name'])) {
                    throw new RuntimeException("Логин $login уже используется другой учётной записью.");
                }
                $id = $user->id ?? DB::table('users')->insertGetId([
                    'login' => $login, 'name' => $site['name'], 'password' => $site['password'] ?? Hash::make(Str::random(56)),
                    'active' => isset($site['password']), 'is_admin' => false,
                ] + $timestamps);
                $attached = DB::table('tour_user')->where('user_id', $id)->pluck('tour_id')->all();
                $rows = [];
                foreach ($site['subjects'] as $name) {
                    foreach ($tourIds[$name] as $tourId) {
                        if (! in_array($tourId, $attached, true)) {
                            $rows[] = ['tour_id' => $tourId, 'user_id' => $id];
                        }
                    }
                }
                if ($rows) {
                    DB::table('tour_user')->insert($rows);
                }
            }
        });
    }
}
