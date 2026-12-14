<?php

namespace App\Models\Concerns;

use App\Models\SyncTombstone;
use Illuminate\Support\Str;

/**
 * Model yang disinkronkan dua arah antar server: punya UUID global (sync_uuid) dan
 * mencatat penghapusan (tombstone) agar ikut terhapus di server pasangan.
 */
trait Syncable
{
    public static function bootSyncable(): void
    {
        static::creating(function ($model) {
            $model->sync_uuid ??= (string) Str::uuid();
        });
        static::deleted(function ($model) {
            if ($model->sync_uuid) {
                SyncTombstone::record($model->getTable(), $model->sync_uuid);
            }
        });
    }
}
