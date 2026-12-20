<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TunnelHttpsTest extends TestCase
{
    /** Halaman lewat Cloudflare Tunnel harus memuat alamat https; alamat http diblokir browser (mis. cek status VPS "Gagal cek"). */
    #[DataProvider('visits')]
    public function test_urls_follow_the_scheme_seen_by_the_browser(string $proxyIp, array $headers, string $expectedUrl): void
    {
        Route::get('/uji-skema', fn () => ['url' => route('settings.redundant.ping'), 'ip' => request()->ip()]);

        $this->withServerVariables(['REMOTE_ADDR' => $proxyIp])->withHeaders($headers)->get('http://hs.shawir.id/uji-skema')
            ->assertOk()->assertExactJson(['url' => $expectedUrl, 'ip' => $proxyIp]);
    }

    /** @return array<string, array{string, array<string, string>, string}> */
    public static function visits(): array
    {
        $https = 'https://hs.shawir.id/settings/server-redundan/ping';
        $http = 'http://hs.shawir.id/settings/server-redundan/ping';
        $forwarded = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '8.8.8.8'];

        return [
            'tunnel di server yang sama' => ['127.0.0.1', $forwarded, $https],
            'tunnel di LAN' => ['192.168.9.10', $forwarded, $https],
            'langsung dari LAN' => ['192.168.9.20', [], $http],
            'header palsu dari internet' => ['203.0.113.5', $forwarded, $http],
        ];
    }
}
