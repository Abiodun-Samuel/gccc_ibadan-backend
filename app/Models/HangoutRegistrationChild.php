<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A child an adult brings to the hangout, on the adult's registration.
 */
class HangoutRegistrationChild extends Model
{
    protected $table = 'hangout_registration_children';

    protected $fillable = [
        'full_name',
        'gender',
        'game',
        'menu',
    ];

    // When an admin marked them present on the day, when they played their
    // game and when they collected their meal; not fillable.
    protected $casts = [
        'attended_at' => 'datetime',
        'played_at'   => 'datetime',
        'served_at'   => 'datetime',
    ];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(HangoutRegistration::class, 'hangout_registration_id');
    }
}
