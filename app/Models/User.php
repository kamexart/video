<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\URL;

class User extends Authenticatable implements FilamentUser
{
    use HasFactory;

    protected $attributes = ['active' => true, 'is_admin' => false];

    protected $fillable = ['name', 'login', 'password'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = ['is_admin' => 'boolean', 'active' => 'boolean', 'password' => 'hashed'];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->active && $this->is_admin;
    }

    public function loginUrl(User $issuer): string
    {
        abort_unless($issuer->active && $issuer->is_admin && $this->active && ! $this->is_admin, 403);

        return URL::temporarySignedRoute('impersonate', now()->addHours(2), [
            'user' => $this->id, 'issued_by' => $issuer->id,
        ]);
    }

    public function tours(): BelongsToMany
    {
        return $this->belongsToMany(Tour::class);
    }

    public function videos(): HasMany
    {
        return $this->hasMany(Video::class);
    }
}
