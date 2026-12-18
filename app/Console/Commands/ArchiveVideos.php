<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\VideoStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ArchiveVideos extends Command
{
    protected $signature = 'videos:archive {directory : Папка локального архива}
        {--days=3 : Минимальный возраст загрузки в сутках}
        {--id= : Только указанная запись}';

    protected $description = 'Скопировать видео на диск без удаления из S3';

    public function handle(VideoStorage $storage): int
    {
        if (! ctype_digit((string) $this->option('days')) || (int) $this->option('days') > 36500) {
            $this->error('Укажите число суток от 0 до 36500.');

            return self::FAILURE;
        }
        $base = $this->argument('directory');
        File::ensureDirectoryExists($base);
        $root = realpath($base);
        if (! $root || ! is_writable($root) || Str::startsWith(strtolower($root.DIRECTORY_SEPARATOR), strtolower(public_path().DIRECTORY_SEPARATOR))) {
            $this->error('Нужна доступная для записи папка вне public.');

            return self::FAILURE;
        }
        $videos = Video::whereNull('archived_at')->where('uploaded_at', '<=', now()->subDays((int) $this->option('days')));
        if ($this->option('id') !== null) {
            $videos->whereKey($this->option('id'));
        }
        $failed = false;
        foreach ($videos->lazyById() as $video) {
            try {
                Cache::lock("video:$video->id", 86400)->block(2, function () use ($storage, $video, $root): void {
                    $video->refresh();
                    if ($video->archived_at) {
                        return;
                    }
                    $path = $this->copy($storage, $video, $root);
                    if (! is_file($path) || filesize($path) !== $video->size || ! hash_equals($video->sha256, hash_file('sha256', $path))) {
                        throw new RuntimeException('Копия не прошла проверку. Удаление отменено.');
                    }
                    $this->info("Проверено #$video->id — $path");
                });
            } catch (Throwable $e) {
                $failed = true;
                $this->error("Ошибка #$video->id — ".($e::class === RuntimeException::class ? $e->getMessage() : $e::class));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function copy(VideoStorage $storage, Video $video, string $root): string
    {
        if ($video->archive_path) {
            if (! str_starts_with($video->archive_path, $root.DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('Копия уже создана в другом каталоге.');
            }

            return $video->archive_path;
        }
        $dir = implode(DIRECTORY_SEPARATOR, [
            $root, $video->held_on->format('Y-m-d'),
            $video->subject_id.'-'.$this->clean($video->subject->name),
            $video->user_id.'-'.$this->clean($video->user->name),
        ]);
        File::ensureDirectoryExists($dir);
        $extension = pathinfo($video->object_key, PATHINFO_EXTENSION);
        $name = preg_replace('/\.'.preg_quote($extension, '/').'$/i', '', $video->name);
        $path = $dir.DIRECTORY_SEPARATOR.$video->id.'-'.$this->clean($name).'.'.$extension;
        if (file_exists($path)) {
            throw new RuntimeException('Файл с таким именем уже существует.');
        }
        $temp = $path.'.'.Str::random(8).'.part';
        try {
            $storage->downloadTo($video, $temp);
            clearstatcache(true, $temp);
            if (filesize($temp) !== $video->size) {
                throw new RuntimeException('Загрузка неполная.');
            }
            $hash = hash_file('sha256', $temp);
            if (! $hash || ! rename($temp, $path)) {
                throw new RuntimeException('Не удалось сохранить копию.');
            }
            $video->update(['archive_path' => $path, 'sha256' => $hash]);

            return $path;
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    private function clean(string $value): string
    {
        return rtrim(mb_substr(preg_replace('/[^\pL\pN ._-]/u', '_', $value), 0, 48), ' .');
    }
}
