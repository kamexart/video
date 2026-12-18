<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('subject_id')->constrained();
            $table->date('held_on')->index();
            $table->unsignedSmallInteger('round')->default(1);
            $table->timestamps();
            $table->unique(['subject_id', 'held_on']);
        });
        Schema::create('tour_user', function (Blueprint $table): void {
            $table->foreignId('tour_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['tour_id', 'user_id']);
        });
        $columns = ['subject_id', 'held_on', 'round', 'created_at', 'updated_at'];
        DB::table('tours')->insertUsing($columns, DB::table('calendar_entries')->select($columns)->orderBy('held_on')->orderBy('id'));

        Schema::table('videos', function (Blueprint $table): void {
            $table->foreignId('tour_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->foreignId('subject_id')->nullable()->constrained();
            $table->date('held_on')->nullable()->index();
            $table->unsignedSmallInteger('round')->nullable();
        });
        DB::transaction(function (): void {
            foreach (DB::table('slots')->lazyById() as $old) {
                $date = ['subject_id' => $old->subject_id, 'held_on' => $old->held_on];
                $id = DB::table('tours')->where($date)->value('id');
                $videos = DB::table('videos')->where('slot_id', $old->id);
                if (! $id && (! $videos->exists() || (clone $videos)->whereNull('archived_at')->exists())) {
                    $id = DB::table('tours')->insertGetId($date + ['round' => $old->round, 'created_at' => now(), 'updated_at' => now()]);
                }
                if ($id) {
                    DB::table('tour_user')->updateOrInsert(['tour_id' => $id, 'user_id' => $old->user_id]);
                }
                $videos->update($date + ['tour_id' => $id, 'user_id' => $old->user_id, 'round' => $old->round]);
            }
            if (DB::table('videos')->whereNull('user_id')->exists()) {
                throw new RuntimeException('Не для всех записей найдена площадка.');
            }
            foreach (DB::table('tours')->orderBy('held_on')->get()->groupBy('subject_id') as $dates) {
                foreach ($dates as $index => $tour) {
                    DB::table('tours')->where('id', $tour->id)->update(['round' => $index + 1]);
                }
            }
        });
        Schema::table('videos', function (Blueprint $table): void {
            $table->dropForeign(['slot_id']);
            $table->dropColumn('slot_id');
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->unsignedBigInteger('subject_id')->nullable(false)->change();
            $table->date('held_on')->nullable(false)->change();
            $table->unsignedSmallInteger('round')->nullable(false)->change();
        });
        Schema::drop('slots');
        Schema::drop('calendar_entries');
    }

    public function down(): void
    {
        throw new RuntimeException('Для возврата старой структуры восстановите копию базы до переноса туров.');
    }
};
