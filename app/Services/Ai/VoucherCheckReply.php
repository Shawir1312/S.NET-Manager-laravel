<?php

namespace App\Services\Ai;

use App\Models\Voucher;
use App\Services\Hotspot\VoucherService;
use App\Services\Mikrotik\MikrotikException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Perintah "cek KODE" dan "keluarkan KODE" (atau "putuskan" / "kick") di grup reseller: dijawab langsung tanpa AI (cepat & tidak memakai kuota Groq). */
class VoucherCheckReply
{
    public const MAX_CODES = 10;

    /**
     * Balasan untuk pesan ini, atau null bila bukan perintah cek voucher (obrolan biasa seperti "cek dulu ya" dibiarkan).
     *
     * @param  string  $help  balasan bila kodenya belum disebut
     * @param  bool  $toAi  pesan diawali kata pemicu: bila tidak ada voucher yang cocok, serahkan ke AI
     */
    public function for(string $text, string $help, bool $toAi = false): ?string
    {
        if (preg_match('/^cek\s+(semua\s+)?(ont|onu|modem|wi-?fi|sn)(?=\s|$)/iu', trim($text))) {
            return null;
        }
        if (! preg_match('/^cek\b(\s+(?:kode\s+)?(?:voucher|vocher|vcr|vc)\b)?[\s:]*(.*)$/isu', trim($text), $m)) {
            return null;
        }
        preg_match_all('/[A-Za-z0-9_\-]{2,64}/', $m[2], $found);
        $codes = collect($found[0])->unique(fn (string $c) => strtolower($c))->values();
        if ($codes->isEmpty()) {
            return trim($m[2]) === '' ? $help : null;
        }
        $vouchers = Voucher::with(['profile', 'router:id,name'])->whereIn('username', $codes->take(100))->where('status', '!=', 'deleted')->limit(self::MAX_CODES)->get();
        $known = $vouchers->map(fn (Voucher $v) => strtolower($v->username));
        // Kata biasa di sekitar kode ("dong", "kak") tidak dilaporkan; yang mirip kode memuat angka.
        $missing = $codes->reject(fn (string $c) => $known->contains(strtolower($c)));
        $likely = $missing->filter(fn (string $c) => strlen($c) >= 4 && preg_match('/\d/', $c));
        if ($vouchers->isEmpty() && ($likely->isEmpty() || $toAi)) {
            if ($m[1] === '') {
                return null;
            }
            if ($likely->isEmpty() && $missing->count() > 1) {
                return $help; // mis. "cek voucher dong min"
            }
            $likely = $likely->isEmpty() ? $missing : $likely;
        }
        $reply = $vouchers->map(fn (Voucher $v) => $this->describe($v));
        if ($codes->count() > self::MAX_CODES) {
            $reply->push('Maksimal '.self::MAX_CODES.' kode sekali cek. Kirim sisanya di pesan berikutnya.');
        } elseif ($likely->isNotEmpty()) {
            $reply->push('❓ Tidak ditemukan atau sudah dihapus: *'.$likely->implode('*, *').'*. Periksa lagi penulisan kodenya.');
        }

        return $reply->implode("\n\n");
    }

    public function __construct(private readonly VoucherService $service) {}

    /**
     * Pesan ini perintah kick voucher? Hanya memeriksa, tidak mengeluarkan siapa pun.
     *
     * @return array{code: string, voucher: ?Voucher}|null null untuk obrolan biasa seperti "kick saja dia"
     */
    public function kickRequest(string $text): ?array
    {
        if (! preg_match('/^(?:keluarkan|keluarin|putuskan|putusin|putus|kick|kik)\s+((?:kode\s+)?(?:voucher|vocher|vcr|vc)\s+)?([A-Za-z0-9_\-]{2,64})(?=[\s.,!]|$)/iu', trim($text), $m)) {
            return null;
        }
        $voucher = Voucher::with('profile')->where('username', $m[2])->where('status', '!=', 'deleted')->first();

        return $voucher || $m[1] !== '' || (strlen($m[2]) >= 4 && preg_match('/\d/', $m[2])) ? ['code' => $m[2], 'voucher' => $voucher] : null;
    }

    /** @param  array{code: string, voucher: ?Voucher}  $request  hasil kickRequest() */
    public function kick(array $request): string
    {
        $v = $request['voucher'];
        if (! $v) {
            return "❓ Voucher *{$request['code']}* tidak ditemukan atau sudah dihapus. Periksa lagi penulisan kodenya.";
        }
        if (self::expired($v)) {
            return "❌ Voucher *{$v->username}* sudah habis masa berlakunya, tidak ada yang perlu dikeluarkan.";
        }
        try {
            $kicked = $this->service->kick($v);
        } catch (MikrotikException $e) {
            report($e);

            return "⚠️ Voucher *{$v->username}* belum bisa dikeluarkan karena router cabang tidak dapat dihubungi. Coba lagi sebentar lagi atau hubungi admin.";
        }
        if (! $kicked) {
            return "ℹ️ Voucher *{$v->username}* sedang tidak dipakai siapa pun. Pembeli bisa langsung login.";
        }

        return "✅ Perangkat yang memakai voucher *{$v->username}* sudah dikeluarkan. Pembeli silakan login sekarang."
            .($v->expired_at ? "\nMasa berlaku tidak diulang, tetap sampai ".self::date($v->expired_at).'.' : '')
            ."\nBila dipakai orang lain lagi, berarti kodenya sudah diketahui orang: minta admin mengganti vouchernya.";
    }

    private static function expired(Voucher $v): bool
    {
        return $v->status === 'expired' || (bool) $v->expired_at?->isPast();
    }

    private function describe(Voucher $v): string
    {
        $p = $v->profile;
        $online = DB::table('radacct')->where('username', $v->username)->whereNull('acctstoptime')
            // Voucher yang dipulihkan: sesi lama tidak dihitung.
            ->when($v->used_at, fn ($q) => $q->where('acctstarttime', '>=', $v->used_at->copy()->subMinutes(10)))->exists();
        $lines = ["🎫 *{$v->username}*", 'Paket: '.($p->display_name ?: $p->name).((float) $p->price > 0 ? ' ('.format_price((float) $p->price).')' : '')];

        if (self::expired($v)) {
            $lines[] = 'Status: ❌ *Habis*';
            if ($v->used_at) {
                $lines[] = 'Mulai dipakai: '.self::date($v->used_at);
            }
            if ($v->expired_at) {
                $lines[] = 'Berakhir: '.self::date($v->expired_at);
            }
        } elseif (! $v->used_at) {
            // Masa berlaku baru dicatat oleh jadwal beberapa menit setelah login pertama.
            $lines[] = $online ? 'Status: ✅ *Baru dipakai*, sedang online' : 'Status: 🆕 *Belum dipakai*';
            $lines[] = "Masa berlaku: {$p->validity_value} ".self::unit($p->validity_unit).' sejak login pertama';
        } else {
            $lines[] = 'Status: ✅ *Aktif*, '.($online ? 'sedang online' : 'sedang tidak online');
            $lines[] = 'Mulai dipakai: '.self::date($v->used_at);
            if ($v->expired_at) {
                $lines[] = 'Berlaku sampai: '.self::date($v->expired_at).' (sisa '.self::span($v->expired_at).')';
            }
            if ($p->duration_value > 0) {
                $used = (int) DB::table('radacct')->where('username', $v->username)->where('acctstarttime', '>=', $v->used_at->copy()->subMinutes(10))->sum('acctsessiontime');
                $left = VoucherService::seconds((int) $p->duration_value, $p->duration_unit) - $used;
                $lines[] = 'Sisa waktu pakai: '.($left > 0 ? self::span(now()->addSeconds($left)) : 'habis');
            }
        }
        if ($v->router) {
            $lines[] = "Cabang: {$v->router->name}";
        }
        if ($online && ! self::expired($v)) {
            $lines[] = "_Pembeli merasa belum memakai? Ketik:_ *keluarkan {$v->username}*";
        }

        return implode("\n", $lines);
    }

    private static function date(Carbon $at): string
    {
        return $at->copy()->locale('id')->translatedFormat('d M Y H:i');
    }

    private static function span(Carbon $until): string
    {
        return now()->locale('id')->diffForHumans($until, ['syntax' => Carbon::DIFF_ABSOLUTE, 'parts' => 2]);
    }

    private static function unit(?string $unit): string
    {
        return match (VoucherService::seconds(1, (string) $unit)) {
            60 => 'menit',
            86400 => 'hari',
            default => 'jam',
        };
    }
}
