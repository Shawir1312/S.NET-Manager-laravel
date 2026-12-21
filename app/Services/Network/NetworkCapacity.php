<?php

namespace App\Services\Network;

use App\Models\Odc;
use App\Models\Odp;
use App\Models\PppoeCustomer;
use App\Models\Splitter;
use Illuminate\Database\Eloquent\Model;

/**
 * Kapasitas port jaringan: keluaran splitter (rasio), port ODC (ke ODP / ODC berikutnya), port ODP (ke pelanggan).
 * Setiap metode mengembalikan pesan bila penuh / tidak boleh, atau null bila aman.
 */
class NetworkCapacity
{
    public function used(Model $node): int
    {
        return match (true) {
            $node instanceof Splitter => Odc::where('splitter_id', $node->id)->count() + Odp::where('splitter_id', $node->id)->count(),
            $node instanceof Odc => Odp::where('odc_id', $node->id)->count() + Odc::where('parent_odc_id', $node->id)->count(),
            $node instanceof Odp => PppoeCustomer::where('odp_id', $node->id)->count(),
            default => 0,
        };
    }

    public function total(Model $node): ?int
    {
        return $node instanceof Splitter ? $node->ratio : $node->capacity;
    }

    public function splitterFull(Splitter $s): ?string
    {
        return $this->used($s) >= $s->ratio ? "Splitter {$s->name} (1:{$s->ratio}) sudah penuh: {$s->ratio}/{$s->ratio} keluaran terpakai." : null;
    }

    public function odcFull(Odc $odc): ?string
    {
        return $odc->capacity && $this->used($odc) >= $odc->capacity ? "{$odc->name} sudah penuh: {$odc->capacity}/{$odc->capacity} port terpakai." : null;
    }

    public function odpFull(Odp $odp): ?string
    {
        return $odp->capacity && $this->used($odp) >= $odp->capacity ? "{$odp->name} sudah penuh: {$odp->capacity}/{$odp->capacity} port terpakai." : null;
    }

    /** Port/rasio tidak boleh dikecilkan di bawah jumlah yang sudah terpakai. */
    public function shrinkBlocked(Model $node, int $newTotal): ?string
    {
        $used = $this->used($node);

        return $used > $newTotal ? "Sudah terpakai {$used}, tidak bisa dikurangi jadi {$newTotal}. Pindahkan dulu sambungannya." : null;
    }
}
