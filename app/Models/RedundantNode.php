<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Server cabang yang sinkron ke VPS (pusat), masing-masing dengan kunci sendiri. */
class RedundantNode extends Model
{
    /** Cabang dianggap online bila menghubungi VPS dalam rentang ini (sinkron jalan tiap menit). */
    public const ONLINE_MINUTES = 3;

    protected $table = 'redundant_nodes';

    /** @var list<string> */
    protected $fillable = ['node_name', 'node_code', 'router_id', 'node_ip', 'api_key', 'secret', 'router_ids', 'status', 'last_sync_at', 'last_sync_status', 'total_vouchers_synced'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_sync_at' => 'datetime', 'secret' => 'encrypted', 'router_ids' => 'array'];
    }

    /** @var list<string> */
    protected $hidden = ['api_key', 'secret'];

    /** Cabang baru dengan kode unik & kunci acak. */
    public static function register(string $name, array $routerIds): self
    {
        $base = Str::upper(Str::limit(Str::slug($name, ''), 20, '')) ?: 'CABANG';
        $code = $base;
        for ($i = 2; static::where('node_code', $code)->exists(); $i++) {
            $code = $base.$i;
        }

        return static::create(['node_name' => $name, 'node_code' => $code, 'router_ids' => array_values(array_map('intval', $routerIds)), 'status' => 'active']
            + self::freshKey());
    }

    /** @return array{secret: string, api_key: string} */
    public static function freshKey(): array
    {
        $key = Str::random(48);

        return ['secret' => $key, 'api_key' => substr(hash('sha256', $key), 0, 64)];
    }

    public function isOnline(): bool
    {
        return $this->last_sync_at !== null && $this->last_sync_at->gt(now()->subMinutes(self::ONLINE_MINUTES));
    }
}
