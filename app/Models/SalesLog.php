<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SalesLog extends Model
{
    use Syncable;

    protected $table = 'sales_log';

    /** @var list<string> */
    protected $fillable = ['voucher_id', 'voucher_username', 'profile_id', 'profile_name', 'router_id', 'sold_by', 'price', 'sold_at', 'synced_to_master'];

    /** Penjualan voucher ini yang tiba lewat sinkron sebelum vouchernya, jadi voucher_id-nya masih kosong. */
    public static function withoutVoucher(string $username, CarbonInterface $soldAt): Builder
    {
        return static::whereNull('voucher_id')->where('voucher_username', $username)
            ->whereBetween('sold_at', [$soldAt->copy()->subDay(), $soldAt->copy()->addDay()]);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'sold_at' => 'datetime', 'synced_to_master' => 'boolean'];
    }
}
