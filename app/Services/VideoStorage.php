<?php

namespace App\Services;

use App\Models\Video;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class VideoStorage
{
    public const PART_SIZE = 32 * 1024 * 1024;

    protected function client(): S3Client
    {
        return Storage::disk('s3')->getClient();
    }

    private function object(Video $video): array
    {
        return ['Bucket' => config('filesystems.disks.s3.bucket'), 'Key' => $video->object_key];
    }

    private function upload(Video $video): array
    {
        return $this->object($video) + ['UploadId' => $video->upload_id];
    }

    public function start(Video $video): string
    {
        return $this->client()->createMultipartUpload($this->object($video) + [
            'ContentType' => 'application/octet-stream',
        ])['UploadId'];
    }

    public function sign(Video $video, int $number): string
    {
        abort_unless($number >= 1 && $number <= ceil($video->size / self::PART_SIZE), 422);
        $client = $this->client();
        $command = $client->getCommand('UploadPart', $this->upload($video) + ['PartNumber' => $number]);

        return (string) $client->createPresignedRequest($command, '+2 hours')->getUri();
    }

    /** @return array<int, array{PartNumber:int,ETag:string}> */
    public function parts(Video $video): array
    {
        $parts = [];
        $response = $this->client()->listParts($this->upload($video));
        foreach ($response['Parts'] ?? [] as $part) {
            $number = $part['PartNumber'];
            $expected = min(self::PART_SIZE, $video->size - ($number - 1) * self::PART_SIZE);
            if ((int) $part['Size'] === $expected) {
                $parts[$number] = ['PartNumber' => $number, 'ETag' => $part['ETag']];
            }
        }
        ksort($parts);

        return $parts;
    }

    public function complete(Video $video): void
    {
        try {
            $parts = $this->parts($video);
            if (count($parts) !== (int) ceil($video->size / self::PART_SIZE)) {
                throw ValidationException::withMessages(['file' => 'Получены не все части видео. Выберите этот файл повторно.']);
            }
            $this->client()->completeMultipartUpload($this->upload($video) + [
                'MultipartUpload' => ['Parts' => array_values($parts)],
            ]);
        } catch (S3Exception $e) {
            /** A retry after a lost completion response must verify the finished object. */
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $e;
            }
        }
        $head = $this->client()->headObject($this->object($video));
        abort_unless((int) $head['ContentLength'] === $video->size, 409, 'Размер файла в хранилище не совпадает.');
        $video->update(['uploaded_at' => now(), 'upload_id' => null, 'fingerprint' => null]);
    }

    /** A successful S3 DELETE alone cannot establish that the object was present. */
    public function exists(Video $video): bool
    {
        try {
            $this->client()->headObject($this->object($video));

            return true;
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404 && $e->getAwsErrorCode() !== 'NoSuchBucket') {
                return false;
            }
            throw $e;
        }
    }

    /** @return list<int> */
    public function sync(Collection $videos): array
    {
        $archived = [];
        foreach ($videos->groupBy(fn (Video $video): string => dirname($video->object_key).'/') as $prefix => $group) {
            $keys = [];
            $pages = $this->client()->getPaginator('ListObjectsV2', [
                'Bucket' => config('filesystems.disks.s3.bucket'), 'Prefix' => $prefix,
            ]);
            foreach ($pages as $page) {
                foreach ($page['Contents'] ?? [] as $object) {
                    $keys[$object['Key']] = true;
                }
            }
            foreach ($group as $video) {
                if (isset($keys[$video->object_key])) {
                    continue;
                }
                $changed = Cache::lock("video:$video->id", 120)->get(function () use ($video): bool {
                    $current = Video::whereNull('archived_at')->find($video->id);
                    if (! $current || $this->exists($current)) {
                        return false;
                    }

                    return $current->update(['archived_at' => now()]);
                });
                if ($changed) {
                    $archived[] = $video->id;
                }
            }
        }

        return $archived;
    }

    public function abortUpload(Video $video): void
    {
        if ($video->upload_id) {
            try {
                $this->client()->abortMultipartUpload($this->upload($video));
            } catch (S3Exception $e) {
                if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                    throw $e;
                }
            }
        }
    }

    public function remove(Video $video): void
    {
        if ($video->upload_id) {
            $this->abortUpload($video);

            return;
        }

        $this->client()->deleteObject($this->object($video));
    }

    public function downloadTo(Video $video, string $file): void
    {
        $this->client()->getObject($this->object($video) + ['SaveAs' => $file]);
    }
}
