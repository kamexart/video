<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });
        foreach (explode('|', 'Английский язык|Астрономия|Биология|География|Информатика|Искусство|Испанский язык|История|Итальянский язык|Китайский язык|Литература|Математика|Немецкий язык|Обществознание|ОБЗР|Право|Русский язык|Труд (технология)|Физика|Физическая культура|Французский язык|Химия|Экология|Экономика') as $name) {
            DB::table('subjects')->insert(compact('name'));
        }
        Schema::create('slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('subject_id')->constrained();
            $table->date('held_on')->index();
            $table->unique(['user_id', 'subject_id', 'held_on']);
            $table->timestamps();
        });
        Schema::create('videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('slot_id')->constrained();
            $table->string('name');
            $table->unsignedBigInteger('size');
            $table->string('object_key')->unique();
            $table->text('upload_id')->nullable();
            $table->string('fingerprint', 64)->nullable();
            $table->timestamp('uploaded_at')->nullable()->index();
            $table->timestamp('archived_at')->nullable();
            $table->text('archive_path')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('videos');
        Schema::dropIfExists('slots');
        Schema::dropIfExists('subjects');
    }
};
