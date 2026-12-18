<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tour extends Model
{
    use HasFactory;

    protected $fillable = ['subject_id', 'held_on'];

    protected $casts = ['held_on' => 'date'];

    public function setHeldOnAttribute(string $date): void
    {
        $this->attributes['held_on'] = substr($date, 0, 10);
    }

    protected static function booted(): void
    {
        static::saved(function (Tour $tour): void {
            if ($tour->wasRecentlyCreated || $tour->wasChanged(['subject_id', 'held_on'])) {
                $old = $tour->getOriginal('subject_id');
                if ($old && $old != $tour->subject_id) {
                    self::renumber((int) $old);
                }
                self::renumber($tour->subject_id);
                $tour->refresh();
            }
        });
        static::deleted(fn (Tour $tour) => self::renumber($tour->subject_id));
    }

    private static function renumber(int $subjectId): void
    {
        $dates = self::where('subject_id', $subjectId)->orderBy('held_on')->lockForUpdate()->get(['id', 'round']);
        foreach ($dates as $index => $date) {
            if ($date->round !== $index + 1) {
                self::whereKey($date->id)->update(['round' => $index + 1]);
            }
        }
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function videos(): HasMany
    {
        return $this->hasMany(Video::class);
    }

    public function assignedTo(int $userId): bool
    {
        return $this->users()->whereKey($userId)->exists();
    }
}
