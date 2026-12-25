<?php

namespace Tests\Feature;

use App\Enums\Vendor;
use App\Models\OntDevice;
use App\Services\ONT\OntSpeedTest;
use App\Services\Settings\SnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\Support\FakesGenieAcs;
use Tests\TestCase;

class OntSpeedTestTest extends TestCase
{
    use FakesGenieAcs, RefreshDatabase;

    /** @var array<string, mixed> parameter DownloadDiagnostics di modem */
    private array $diag = ['DownloadURL' => '', 'DiagnosticsState' => 'None', 'BOMTime' => '0000-00-00T00:00:00', 'EOMTime' => '0000-00-00T00:00:00', 'TestBytesReceived' => 0];

    /** @var list<int> ukuran file yang diminta */
    private array $sizes = [];

    private string $finalState = 'Completed';

    /** Modem tidak sanggup HTTPS: server Ookla gagal. */
    private bool $https = true;

    /** Modem baru selesai setelah sekian kali dibaca. */
    private int $busyReads = 1;

    private int $reads = 0;

    private OntDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeAcsSetting();
        config(['ontconfig.provisioning_mode' => 'production', 'ontconfig.task_poll_interval_ms' => 0]);
        Sleep::fake(syncWithCarbon: true);
        $this->device = OntDevice::create(['genieacs_id' => 'X-1', 'serial_number' => 'FHTT00000001', 'vendor' => Vendor::FiberHome]);
    }

    /** Modem tiruan berkecepatan $mbps; $precise = false: waktu hanya sampai detik. */
    private function modem(float $mbps, bool $precise = true): void
    {
        Http::fake(function (Request $r) use ($mbps, $precise) {
            if ($r->method() === 'GET') {
                return Http::response([['_id' => 'X-1', 'InternetGatewayDevice' => ['DownloadDiagnostics' => array_map(fn ($v) => ['_value' => $v], $this->diag)]]]);
            }
            if ($r['name'] === 'setParameterValues') {
                foreach ($r['parameterValues'] as [$path, $value]) {
                    $this->diag[class_basename(str_replace('.', '\\', $path))] = $value;
                }
                $this->sizes[] = (int) substr(strrchr($this->diag['DownloadURL'], '='), 1);
                $this->reads = 0;
            } elseif ($this->diag['DiagnosticsState'] === 'Requested' && ++$this->reads > $this->busyReads) {
                $size = end($this->sizes);
                $ms = $size * 8 / ($mbps * 1000);
                $this->diag = ['DiagnosticsState' => ! $this->https && str_starts_with($this->diag['DownloadURL'], 'https') ? 'Error_InitConnectionFailed' : $this->finalState, 'BOMTime' => '2026-12-25T10:00:00.000Z', 'TestBytesReceived' => $size,
                    'EOMTime' => now()->parse('2026-12-25T10:00:00Z')->addMilliseconds($precise ? (int) $ms : intdiv((int) $ms, 1000) * 1000)->toISOString()] + $this->diag;
            }

            return Http::response(['_id' => 'task1']);
        });
    }

    public function test_slow_line_is_measured_in_one_run(): void
    {
        $this->modem(8);
        $this->assertSame(['mbps' => 8.0, 'server' => 'Ookla'], app(OntSpeedTest::class)->download($this->device));
        $this->assertStringStartsWith('https://server-71064.prod.hosts.ooklaserver.net:8080/', $this->diag['DownloadURL']);
        $this->assertSame([10_000_000], $this->sizes);
    }

    public function test_fast_line_is_measured_again_with_a_bigger_file(): void
    {
        $this->modem(40);
        $this->assertSame(40.0, app(OntSpeedTest::class)->download($this->device)['mbps']);
        $this->assertSame([10_000_000, 40_000_000], $this->sizes);
    }

    public function test_modem_that_only_reports_whole_seconds_still_gives_a_usable_result(): void
    {
        $this->modem(100, precise: false); // unduhan pertama tercatat 0 detik
        $this->assertSame(100.0, app(OntSpeedTest::class)->download($this->device)['mbps']);
        $this->assertSame([10_000_000, 50_000_000], $this->sizes);
    }

    public function test_modem_without_https_falls_back_to_cloudflare(): void
    {
        app(SnetSettings::class)->put('pppoe', ['ai_ookla_server' => '23158']);
        $this->https = false;
        $this->modem(8);
        $this->assertSame(['mbps' => 8.0, 'server' => 'Cloudflare'], app(OntSpeedTest::class)->download($this->device));
        Http::assertSent(fn (Request $r) => str_contains($r->body(), 'server-23158.'));
    }

    public function test_failures_are_explained(): void
    {
        $this->modem(8);
        $fails = function (string $message): void {
            try {
                app(OntSpeedTest::class)->download($this->device);
                $this->fail('Seharusnya gagal: '.$message);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        };
        $this->busyReads = 1000;
        $start = now();
        $fails('tidak selesai pada waktunya');
        $this->assertLessThan(150, $start->diffInSeconds(now()), 'di bawah batas waktu job');
        $this->busyReads = 0;
        $this->finalState = 'Error_TransferFailed';
        $fails('Error_TransferFailed');
        $this->diag = ['DiagnosticsState' => 'None'];
        $fails('tidak mendukung');
        config(['ontconfig.provisioning_mode' => 'simulation']);
        $fails('SIMULASI');
    }
}
