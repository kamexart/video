<?php

namespace App\Http\Controllers;

use App\Models\Tour;
use App\Models\Video;
use App\Services\VideoPath;
use App\Services\VideoStorage;
use Aws\S3\Exception\S3Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class UploadController extends Controller
{
    private const NAME = ['required', 'string', 'max:200', 'not_regex:~[\\\\/\x00-\x1f]~u'];

    public function __construct(private VideoStorage $storage) {}

    public function begin(Request $request, Tour $tour): JsonResponse
    {
        abort_unless($tour->assignedTo(auth()->id()), 403);
        $data = $request->validate([
            'name' => [...self::NAME, 'regex:/\.(mp4|mov|m4v|mkv|avi|webm|mts|m2ts|mpeg|mpg|ts|wmv|3gp|flv)$/i'],
            'size' => ['required', 'integer', 'min:1', 'max:21474836480'],
            'fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/'],
        ], ['name.regex' => 'Выберите видео в поддерживаемом формате.', 'size.max' => 'Размер одного файла ограничен 20 ГБ.', 'size.min' => 'Файл пуст.', 'name.max' => 'Сократите название файла до 200 символов.', 'name.not_regex' => 'Переименуйте файл и уберите из названия слеши.']);

        return Cache::lock("tour:$tour->id:".auth()->id(), 120)->block(5, function () use ($tour, $data): JsonResponse {
            $video = $tour->videos()->whereNull('uploaded_at')->firstOrNew($data + ['user_id' => auth()->id()]);
            if (! $video->exists) {
                $video->object_key = VideoPath::key($tour, auth()->user(), $data['name']);
                $video->upload_id = $this->storage->start($video);
                try {
                    $video->saveOrFail();
                } catch (\Throwable $e) {
                    $this->storage->abortUpload($video);
                    throw $e;
                }
                $parts = [];
            } else {
                try {
                    $parts = array_keys($this->storage->parts($video));
                } catch (S3Exception $e) {
                    if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                        throw $e;
                    }
                    $this->storage->complete($video);
                    $parts = range(1, (int) ceil($video->size / VideoStorage::PART_SIZE));
                }
            }

            return response()->json(['id' => $video->id, 'partSize' => VideoStorage::PART_SIZE, 'parts' => $parts]);
        });
    }

    public function sign(Video $video, int $part): JsonResponse
    {
        $this->authorizeOwner($video);
        abort_if($video->uploaded_at, 409);

        return response()->json(['url' => $this->storage->sign($video, $part)])->header('Cache-Control', 'no-store');
    }

    public function complete(Video $video): JsonResponse
    {
        $this->authorizeOwner($video);

        return Cache::lock("video:$video->id", 300)->block(5, function () use ($video): JsonResponse {
            $video->refresh();
            if (! $video->uploaded_at) {
                $this->storage->complete($video);
            }

            return response()->json(['id' => $video->id, 'name' => $video->name, 'size' => $video->formattedSize(), 'time' => $video->uploaded_at->format('d.m.Y · H:i')]);
        });
    }

    public function rename(Request $request, Video $video): JsonResponse
    {
        $this->authorizeOwner($video);
        $data = $request->validate(['name' => self::NAME], ['name.not_regex' => 'Уберите из названия слеши и управляющие символы.']);

        return Cache::lock("video:$video->id", 60)->block(3, function () use ($video, $data): JsonResponse {
            $video->refresh();
            abort_unless($video->uploaded_at, 409);
            $this->ensureAvailable($video);
            $video->update($data);

            return response()->json($data);
        });
    }

    public function destroy(Video $video): JsonResponse
    {
        $this->authorizeOwner($video);

        return Cache::lock("video:$video->id", 300)->block(3, function () use ($video): JsonResponse {
            $video->refresh();
            $this->ensureAvailable($video);
            $this->storage->remove($video);
            $video->delete();

            return response()->json(['ok' => true]);
        });
    }

    public function sync(Tour $tour): JsonResponse
    {
        abort_unless($tour->assignedTo(auth()->id()), 403);
        $this->storage->sync($tour->videos()->where('user_id', auth()->id())->whereNotNull('uploaded_at')->whereNull('archived_at')->get());

        return response()->json(['archived' => $tour->videos()->where('user_id', auth()->id())->whereNotNull('archived_at')->pluck('id')]);
    }

    private function ensureAvailable(Video $video): void
    {
        if ($video->archived_at) {
            abort(409, 'Видео уже перенесено в архив.');
        }
        if ($video->uploaded_at && ! $this->storage->exists($video)) {
            $video->update(['archived_at' => now()]);
            abort(409, 'Файла больше нет в S3. Запись сохранена в архиве.');
        }
    }

    private function authorizeOwner(Video $video): void
    {
        abort_unless($video->user_id === auth()->id() && $video->tour?->assignedTo(auth()->id()), 403);
    }
}
