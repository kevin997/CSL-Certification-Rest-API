<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MeasurementDestination extends Model
{
    public const META_EVENTS = ['Lead', 'CompleteRegistration', 'InitiateCheckout', 'Purchase'];

    public const PROVIDER_ID_PATTERNS = [
        'meta' => '/\A[1-9][0-9]{4,24}\z/',
        'ga4' => '/\AG-[A-Z0-9]{4,24}\z/',
        'tiktok' => '/\A[A-Z0-9]{8,32}\z/',
        'google_ads' => '/\A[0-9]{10}:[1-9][0-9]{4,24}\z/',
        'linkedin' => '/\A[1-9][0-9]{4,24}\z/',
    ];

    protected $hidden = ['access_token'];

    protected function casts(): array
    {
        return ['events' => 'array', 'access_token' => 'encrypted'];
    }
}

