<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A mat at the hangout ("Mat 7"). The people on it are the adults and
 * children whose `mat_id` is this mat's (see App\Services\MatService).
 */
class HangoutMat extends Model
{
    protected $fillable = [
        'number',
    ];

    protected $casts = [
        'number' => 'integer',
    ];

    public function registrations(): HasMany
    {
        return $this->hasMany(HangoutRegistration::class, 'mat_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(HangoutRegistrationChild::class, 'mat_id');
    }
}
