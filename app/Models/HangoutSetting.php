<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The hangout's registration switches, set by admins (one row): whether new
 * people can register, and whether members can add children when they
 * update their registration. Both start on.
 */
class HangoutSetting extends Model
{
    protected $fillable = [
        'new_registrations_open',
        'children_can_be_added',
    ];

    protected $attributes = [
        'new_registrations_open' => true,
        'children_can_be_added'  => true,
    ];

    protected $casts = [
        'new_registrations_open' => 'boolean',
        'children_can_be_added'  => 'boolean',
    ];

    /** The switches, read fresh each time (made, both on, if the row is missing). */
    public static function current(): self
    {
        return static::query()->orderBy('id')->first() ?? static::query()->create();
    }
}
