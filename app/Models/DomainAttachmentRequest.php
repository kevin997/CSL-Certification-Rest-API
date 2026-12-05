<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class DomainAttachmentRequest extends Model
{
    protected $fillable = ['environment_id', 'hostname'];

    protected $attributes = ['status' => 'pending'];

    protected $casts = ['dns_records' => 'array', 'next_attempt_at' => 'datetime', 'lease_until' => 'datetime'];
}
