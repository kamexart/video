<?php

use Database\Seeders\InitialSchedule2026;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (! app()->runningUnitTests()) {
            (new InitialSchedule2026)->run();
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Автоматический откат удалил бы рабочие назначения. Используйте резервную копию.');
    }
};
