<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('calendar_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('season');
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->date('held_on');
            $table->unsignedTinyInteger('round');
            $table->unique(['season', 'subject_id', 'round']);
            $table->unique(['season', 'subject_id', 'held_on']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('calendar_entries');
    }
};
