<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaraPayout extends Model
{
    protected $fillable = ['request_id', 'destination_id', 'amount', 'status', 'reference', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'destination_id' => 'integer', 'created_by' => 'integer'];
    }
}
