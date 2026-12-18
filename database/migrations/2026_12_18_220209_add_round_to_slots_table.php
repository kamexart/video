<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('slots', function (Blueprint $table): void {
            $table->unsignedSmallInteger('round')->default(1);
            $table->unique(['user_id', 'subject_id', 'held_on', 'round'], 'slot_assignment');
        });
        Schema::table('slots', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'subject_id', 'held_on']);
        });
    }

    public function down(): void
    {
        Schema::table('slots', function (Blueprint $table): void {
            $table->unique(['user_id', 'subject_id', 'held_on']);
        });
        Schema::table('slots', function (Blueprint $table): void {
            $table->dropUnique('slot_assignment');
            $table->dropColumn('round');
        });
    }
};
