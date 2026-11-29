<?php

namespace App\Services\Network;

use App\Services\Settings\SnetSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Sumber peta satelit tambahan (pakai API key milik ISP, ada kuota gratis): MapTiler, Mapbox, Google Map Tiles.
 * Key dipakai langsung oleh browser, jadi admin sebaiknya membatasi key ke domain aplikasi di dashboard provider.
 */
class MapTileSources
{
    public const KEYS = ['maptiler' => 'map_key_maptiler', 'mapbox' => 'map_key_mapbox', 'google' => 'map_key_google'];

    public function __construct(private readonly SnetSettings $settings) {}

    /** @return array<string, ?string> provider => key */
    public function keys(): array
    {
        return array_map(fn (string $k) => $this->settings->get('pppoe', $k), self::KEYS);
    }

    /** @param  array<string, ?string>  $keys */
    public function saveKeys(array $keys): void
    {
        $this->settings->put('pppoe', collect(self::KEYS)->mapWithKeys(fn ($setting, $p) => [$setting => trim((string) ($keys[$p] ?? ''))])->all());
        Cache::forget('snet.map.google_session');
    }

    /**
     * Lapisan untuk Leaflet: id, nama, URL tile, atribusi, zoom asli maksimum.
     *
     * @return list<array{id: string, name: string, url: string, attribution: string, maxNativeZoom: int}>
     */
    public function layers(): array
    {
        $k = $this->keys();
        $layers = [];
        if (filled($k['maptiler'])) {
            $layers[] = ['id' => 'maptiler', 'name' => 'Satelit MapTiler', 'maxNativeZoom' => 20,
                'url' => 'https://api.maptiler.com/maps/hybrid/256/{z}/{x}/{y}.jpg?key='.rawurlencode($k['maptiler']),
                'attribution' => '&copy; MapTiler &copy; OpenStreetMap contributors'];
        }
        if (filled($k['mapbox'])) {
            $layers[] = ['id' => 'mapbox', 'name' => 'Satelit Mapbox', 'maxNativeZoom' => 21,
                'url' => 'https://api.mapbox.com/styles/v1/mapbox/satellite-streets-v12/tiles/256/{z}/{x}/{y}@2x?access_token='.rawurlencode($k['mapbox']),
                'attribution' => '&copy; Mapbox &copy; OpenStreetMap &copy; Maxar'];
        }
        if (filled($k['google']) && ($session = $this->googleSession($k['google']))) {
            $layers[] = ['id' => 'google', 'name' => 'Satelit Google', 'maxNativeZoom' => 21,
                'url' => 'https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session='.rawurlencode($session).'&key='.rawurlencode($k['google']),
                'attribution' => 'Citra &copy; Google'];
        }

        return $layers;
    }

    /** Google Map Tiles API butuh token sesi (berlaku ±2 minggu); dibuat server-side lalu disimpan sampai hampir kedaluwarsa. */
    private function googleSession(string $key): ?string
    {
        $cached = Cache::get('snet.map.google_session');
        if (is_array($cached) && ($cached['key'] ?? null) === hash('sha256', $key) && ($cached['expiry'] ?? 0) > now()->addHour()->getTimestamp()) {
            return $cached['session'];
        }
        $res = rescue(fn () => Http::timeout(8)->post('https://tile.googleapis.com/v1/createSession?key='.rawurlencode($key), [
            'mapType' => 'satellite', 'language' => 'id-ID', 'region' => 'ID',
        ]), null, report: false);
        if (! $res?->successful() || blank($res->json('session'))) {
            return null;
        }
        $expiry = (int) ($res->json('expiry') ?: now()->addDays(13)->getTimestamp());
        Cache::put('snet.map.google_session', ['key' => hash('sha256', $key), 'session' => $res->json('session'), 'expiry' => $expiry], now()->addDays(13));

        return $res->json('session');
    }
}
