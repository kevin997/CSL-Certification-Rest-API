<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeasurementDestination extends Model
{
    public const META_EVENTS = ['Lead', 'CompleteRegistration', 'InitiateCheckout', 'Purchase'];

    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return ['events' => 'array', 'access_token' => 'encrypted'];
    }
}
