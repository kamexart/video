<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PROFILES = [
        'Информатика' => [
            'Информатика (Программирование)',
            'Информатика (Искусственный интеллект)',
            'Информатика (Информационная безопасность)',
            'Информатика (Робототехника)',
        ],
        'Труд (технология)' => [
            'Технология (Культура дома, дизайн и технологии)',
            'Технология (Техника, технологии и техническое творчество)',
        ],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (self::PROFILES as $original => $profiles) {
                $id = DB::table('subjects')->where('name', $original)->lockForUpdate()->value('id');
                if (! $id || DB::table('slots')->where('subject_id', $id)->exists()) {
                    throw new RuntimeException("Проверьте предмет и распределите прежние назначения вручную — $original.");
                }
                $entries = DB::table('calendar_entries')->where('subject_id', $id)->get(['season', 'held_on', 'round']);
                DB::table('subjects')->where('id', $id)->update(['name' => array_shift($profiles), 'updated_at' => now()]);
                foreach ($profiles as $name) {
                    $fields = ['created_at' => now(), 'updated_at' => now()];
                    $profileId = DB::table('subjects')->insertGetId(['name' => $name] + $fields);
                    foreach ($entries as $entry) {
                        DB::table('calendar_entries')->insert(['subject_id' => $profileId] + (array) $entry + $fields);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            foreach (self::PROFILES as $original => $profiles) {
                $ids = DB::table('subjects')->whereIn('name', $profiles)->lockForUpdate()->pluck('id', 'name');
                if ($ids->count() !== count($profiles) || DB::table('slots')->whereIn('subject_id', $ids->values())->exists()) {
                    throw new RuntimeException("Проверьте профили и назначения — $original.");
                }
                $base = $ids[array_shift($profiles)];
                $dates = fn (int $id): array => DB::table('calendar_entries')->where('subject_id', $id)->orderBy('held_on')->pluck('round', 'held_on')->all();
                foreach ($profiles as $name) {
                    if ($dates($base) !== $dates($ids[$name])) {
                        throw new RuntimeException("Даты профилей различаются — $original.");
                    }
                    DB::table('calendar_entries')->where('subject_id', $ids[$name])->delete();
                    DB::table('subjects')->where('id', $ids[$name])->delete();
                }
                DB::table('subjects')->where('id', $base)->update(['name' => $original, 'updated_at' => now()]);
            }
        });
    }
};
