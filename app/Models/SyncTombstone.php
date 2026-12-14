<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Penanda baris yang dihapus, dikirim ke server pasangan agar ikut dihapus. */
class SyncTombstone extends Model
{
    public $timestamps = false;

    protected $fillable = ['table_name', 'sync_uuid', 'deleted_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['deleted_at' => 'datetime'];
    }

    public static function record(string $table, string $uuid): void
    {
        static::create(['table_name' => $table, 'sync_uuid' => $uuid, 'deleted_at' => now()]);
    }
}
