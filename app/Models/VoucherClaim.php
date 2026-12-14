<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Illuminate\Database\Eloquent\Model;

/** Klaim voucher rusak dari reseller (disetujui = dikeluarkan dari tagihan, ditolak = tetap ditagih). */
class VoucherClaim extends Model
{
    use Syncable;

    protected $fillable = ['penagihan_id', 'voucher_id', 'voucher_username', 'router_id', 'profile_id', 'status', 'evidence', 'claimed_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['evidence' => 'array'];
    }
}
