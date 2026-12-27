<?php

namespace App\Services\Radius;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Satu sesi hotspot bisa tercatat dua kali di radacct saat RADIUS berpindah VPS <-> server lokal: MikroTik mengirim
 * NAS-IP berbeda ke tiap server, sehingga acctuniqueid-nya berbeda. Tanpa disatukan, waktu pakai voucher terhitung dobel.
 */
class SessionMerger
{
    /** Waktu mulai dihitung tiap server dari jamnya sendiri; nomor sesi baru dipakai ulang setelah router restart. */
    private const SAME_START_SECONDS = 600;

    private const COUNTERS = ['acctsessiontime', 'acctinputoctets', 'acctoutputoctets'];

    /** @return int jumlah baris ganda yang disatukan */
    public function merge(): int
    {
        $since = now()->subDays(3);
        $doubles = DB::table('radacct as r')->join('radacct as o', fn ($j) => $j->on('o.acctsessionid', '=', 'r.acctsessionid')
            ->on('o.username', '=', 'r.username')->on('o.radacctid', '<>', 'r.radacctid'))
            ->where('r.acctsessionid', '<>', '')
            ->where(fn ($q) => $q->where('r.acctstarttime', '>=', $since)->orWhere('r.acctupdatetime', '>=', $since)
                ->orWhere('r.acctstoptime', '>=', $since)->orWhere('r.synced_at', '>=', $since))
            ->distinct()->get(['r.username', 'r.acctsessionid']);

        return $doubles->sum(fn (object $d) => DB::transaction(fn () => $this->mergeSession($d->username, $d->acctsessionid), 3));
    }

    /**
     * Baris sesi yang sama yang dicatat server ini dengan acctuniqueid lain.
     *
     * @param  array<string, mixed>  $session
     */
    public function twinOf(array $session): ?object
    {
        if (blank($session['acctsessionid'] ?? null)) {
            return null;
        }

        return DB::table('radacct')->where('acctsessionid', $session['acctsessionid'])->where('username', $session['username'] ?? '')
            ->orderBy('radacctid')->get()->first(fn (object $r) => $this->isSame($r, (object) ($session + ['callingstationid' => '', 'acctstarttime' => null])));
    }

    private function mergeSession(string $username, string $sessionId): int
    {
        // Baris milik FreeRADIUS server ini (belum pernah diterima dari server lain) dipertahankan, karena baris itu yang terus diperbarui.
        $rows = DB::table('radacct')->where('username', $username)->where('acctsessionid', $sessionId)->lockForUpdate()->get()
            ->sortBy([fn ($a, $b) => ($a->synced_at !== null) <=> ($b->synced_at !== null), fn ($a, $b) => $a->radacctid <=> $b->radacctid])->values();
        $merged = 0;
        while ($keep = $rows->shift()) {
            [$same, $rows] = $rows->partition(fn (object $r) => $this->isSame($keep, $r));
            if ($same->isEmpty()) {
                continue;
            }
            $all = collect([$keep])->concat($same);
            $newest = $all->reduce(fn (object $best, object $r) => $this->changed($r) > $this->changed($best) ? $r : $best, $keep);
            $data = collect((array) $newest)->only(['acctupdatetime', 'acctstoptime', 'acctterminatecause', 'connectinfo_stop', 'framedipaddress', 'synced_at'])->all();
            foreach (self::COUNTERS as $counter) {
                $data[$counter] = $all->max($counter);
            }
            DB::table('radacct')->where('radacctid', $keep->radacctid)->update($data);
            $merged += DB::table('radacct')->whereIn('radacctid', $same->pluck('radacctid'))->delete();
        }

        return $merged;
    }

    private function isSame(object $a, object $b): bool
    {
        return $a->callingstationid === $b->callingstationid && $a->acctstarttime && $b->acctstarttime
            && abs(Carbon::parse($a->acctstarttime)->diffInSeconds(Carbon::parse($b->acctstarttime))) <= self::SAME_START_SECONDS;
    }

    /** @return array{0: int, 1: int} */
    private function changed(object $r): array
    {
        return [Carbon::parse($r->acctstoptime ?? $r->acctupdatetime ?? $r->acctstarttime)->getTimestamp(), (int) $r->acctsessiontime];
    }
}
