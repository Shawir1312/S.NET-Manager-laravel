<?php

namespace App\Models;

use App\Models\Concerns\Syncable;
use Database\Factories\RouterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Router extends Model
{
    /** @use HasFactory<RouterFactory> */
    use HasFactory;

    use Syncable;

    protected $table = 'routers';

    /** @var list<string> */
    protected $fillable = ['name', 'ip_address', 'nas_id', 'nas_ip', 'api_user', 'api_password', 'api_port', 'radius_secret', 'location', 'status', 'genie_acs_setting_id', 'default_vlan', 'pppoe_template_id', 'hotspot_template_id', 'last_seen', 'latitude', 'longitude', 'olt_pon_ports'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['api_password' => 'encrypted', 'last_seen' => 'datetime', 'latitude' => 'float', 'longitude' => 'float', 'olt_pon_ports' => 'integer', 'is_online' => 'boolean', 'last_checked_at' => 'datetime'];
    }

    /** @var list<string> */
    protected $hidden = ['api_password', 'radius_secret'];

    public function odps(): HasMany
    {
        return $this->hasMany(Odp::class);
    }

    public function genieAcsSetting(): BelongsTo
    {
        return $this->belongsTo(GenieAcsSetting::class);
    }

    public function pppoeTemplate(): BelongsTo
    {
        return $this->belongsTo(ConfigurationTemplate::class, 'pppoe_template_id');
    }

    public function hotspotTemplate(): BelongsTo
    {
        return $this->belongsTo(ConfigurationTemplate::class, 'hotspot_template_id');
    }

    public function customers(): HasMany
    {
        return $this->hasMany(PppoeCustomer::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Baru saja (≤ 2 menit) dicek dan tidak terjangkau: daftar langsung tidak perlu menunggu 3 detik untuk router ini. */
    public function knownOffline(): bool
    {
        return $this->is_online === false && $this->last_checked_at?->gt(now()->subMinutes(2));
    }

    /**
     * Status tampilan: disabled (Nonaktif di setelan), online, offline, unknown (belum pernah dicek / hasil cek basi).
     * Hasil cek dianggap basi setelah 5 menit (penjadwal tidak jalan).
     */
    public function connectionState(): string
    {
        return match (true) {
            ! $this->isActive() => 'disabled',
            $this->is_online === null || ! $this->last_checked_at || $this->last_checked_at->lt(now()->subMinutes(5)) => 'unknown',
            default => $this->is_online ? 'online' : 'offline',
        };
    }

    /**
     * FreeRADIUS hanya menerima request dari NAS yang terdaftar di tabel `nas`.
     *
     * @return bool true bila data yang dibaca FreeRADIUS berubah (perlu restart); kolom description tidak dibaca
     */
    public function syncNas(): bool
    {
        $row = ['nasname' => $this->nas_ip, 'shortname' => mb_substr($this->name, 0, 32), 'type' => 'mikrotik', 'secret' => $this->radius_secret, 'description' => 'S.NET: '.$this->name];
        $current = $this->nas_id ? DB::table('nas')->where('id', $this->nas_id)->first() : null;
        if (! $current) {
            $this->forceFill(['nas_id' => DB::table('nas')->insertGetId($row)])->saveQuietly();

            return true;
        }
        DB::table('nas')->where('id', $this->nas_id)->update($row);

        return collect($row)->except('description')->contains(fn ($value, $column) => (string) $value !== (string) $current->{$column});
    }
}
