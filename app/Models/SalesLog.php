<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

class SalesLog extends Model
{
    use Syncable;

    protected $table = 'sales_log';

    /** @var list<string> */
    protected $fillable = ['voucher_id', 'voucher_username', 'profile_id', 'profile_name', 'router_id', 'sold_by', 'price', 'sold_at', 'synced_to_master'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'sold_at' => 'datetime', 'synced_to_master' => 'boolean'];
    }
}
