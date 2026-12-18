<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\VideoStorage;
use Illuminate\Console\Command;

class SyncVideos extends Command
{
    protected $signature = 'videos:sync';

    protected $description = 'Отметить в архиве записи, которые забрали из S3 вручную';

    public function handle(VideoStorage $storage): int
    {
        $count = 0;
        Video::whereNotNull('uploaded_at')->whereNull('archived_at')->chunkById(500, function ($videos) use ($storage, &$count): void {
            $count += count($storage->sync($videos));
        });
        $this->info("Обновлено записей — $count");

        return self::SUCCESS;
    }
}
