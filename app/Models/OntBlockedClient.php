<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu perangkat yang pernah diblokir di modem; unblocked_at kosong = masih diblokir. */
class OntBlockedClient extends Model
{
    protected $fillable = ['ont_device_id', 'mac', 'name', 'blocked_at', 'unblocked_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['blocked_at' => 'datetime', 'unblocked_at' => 'datetime'];
    }
}
