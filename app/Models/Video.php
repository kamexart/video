<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Video extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['object_key', 'fingerprint', 'upload_id', 'archive_path', 'sha256'];

    protected $casts = ['held_on' => 'date', 'uploaded_at' => 'datetime', 'archived_at' => 'datetime', 'size' => 'integer'];

    public function setHeldOnAttribute(string $date): void
    {
        $this->attributes['held_on'] = substr($date, 0, 10);
    }

    protected static function booted(): void
    {
        static::creating(function (Video $video): void {
            $tour = $video->tour;
            $video->subject_id = $tour->subject_id;
            $video->held_on = $tour->held_on->toDateString();
            $video->round = $tour->round;
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    public function formattedSize(): string
    {
        foreach (['ГБ' => 1073741824, 'МБ' => 1048576, 'КБ' => 1024] as $unit => $bytes) {
            if ($this->size >= $bytes) {
                return number_format($this->size / $bytes, 2, ',', ' ').' '.$unit;
            }
        }

        return $this->size.' Б';
    }
}
