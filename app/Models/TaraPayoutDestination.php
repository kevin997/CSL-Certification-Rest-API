<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaraPayoutDestination extends Model
{
    protected $fillable = ['name', 'type', 'identifier', 'phone_number', 'created_by'];

    protected $hidden = ['identifier', 'phone_number', 'created_by'];

    protected function casts(): array
    {
        return ['identifier' => 'encrypted', 'phone_number' => 'encrypted'];
    }

    /** @return array{id: int, name: string, type: string, identifier: string, phoneNumber: string} */
    public function destinationData(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'identifier' => $this->identifier,
            'phoneNumber' => $this->phone_number,
        ];
    }
}
