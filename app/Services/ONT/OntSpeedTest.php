<?php

namespace App\Services\ONT;

use App\Enums\JobStatus;
use App\Models\OntDevice;
use App\Services\GenieACS\GenieACSService;
use App\Services\GenieACS\ParameterTree;
use App\Services\Provisioning\ProvisioningService;
use App\Services\Settings\SnetSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Tes kecepatan download yang dijalankan modem sendiri (TR-143 DownloadDiagnostics), jadi tidak terpengaruh WiFi.
 * Modem mengunduh dari server Ookla (Speedtest) pilihan admin. Server Ookla hanya melayani HTTPS, yang tidak didukung
 * semua modem; bila gagal, dipakai Cloudflare lewat HTTP. VPS S.NET tidak ikut terbebani.
 */
class OntSpeedTest
{
    private const PATH = 'InternetGatewayDevice.DownloadDiagnostics';

    /** Telkomsel Makassar. ID server lain: https://www.speedtest.net/api/js/servers?engine=js&search=Makassar */
    public const DEFAULT_OOKLA_SERVER = '71064';

    private const FALLBACK_URL = 'http://speed.cloudflare.com/__down?bytes=';

    private const FIRST_BYTES = 10_000_000;

    /** Cloudflare menolak file 100 MB. */
    private const MAX_BYTES = 50_000_000;

    /** Batas satu unduhan (detik). */
    private const RUN_SECONDS = 60;

    /** Batas semua unduhan (detik), harus di bawah batas waktu job asisten (180 detik). */
    private const TOTAL_SECONDS = 120;

    private const TASK_SECONDS = 10;

    public function __construct(private readonly SnetSettings $settings) {}

    /** @return array{mbps: float, server: string} kecepatan download dan server yang dipakai */
    public function download(OntDevice $device): array
    {
        if (! ProvisioningService::isProduction()) {
            throw new RuntimeException('Mode SIMULASI: tes tidak dikirim ke modem.');
        }
        if ($device->configurationJobs()->whereIn('status', [JobStatus::Pending, JobStatus::Processing, JobStatus::Verifying])->exists()) {
            throw new RuntimeException('Modem ini sedang dikonfigurasi. Coba lagi setelah selesai.');
        }
        $lock = Cache::lock("ont-speedtest:{$device->id}", 180);
        if (! $lock->get()) {
            throw new RuntimeException('Tes kecepatan di modem ini sedang berjalan. Tunggu sebentar.');
        }
        try {
            $acs = GenieACSService::forDevice($device);
            if (! $this->refresh($acs, $device)) {
                throw new RuntimeException('Modem tidak menjawab. Pastikan modem menyala.');
            }
            if ($acs->getDeviceDetails($device->genieacs_id)->parameter(self::PATH.'.DownloadURL') === null) {
                throw new RuntimeException('Modem ini tidak mendukung tes kecepatan dari server.');
            }

            $deadline = now()->addSeconds(self::TOTAL_SECONDS);
            $ookla = $this->settings->get('pppoe', 'ai_ookla_server', self::DEFAULT_OOKLA_SERVER);
            try {
                return ['mbps' => $this->measure($acs, $device, "https://server-{$ookla}.prod.hosts.ooklaserver.net:8080/download?size=", $deadline), 'server' => 'Ookla'];
            } catch (RuntimeException $e) {
                Log::info('Tes kecepatan lewat Ookla gagal, pindah ke Cloudflare', ['device' => $device->id, 'server' => $ookla, 'error' => $e->getMessage()]);

                return ['mbps' => $this->measure($acs, $device, self::FALLBACK_URL, $deadline), 'server' => 'Cloudflare'];
            }
        } finally {
            $lock->release();
        }
    }

    private function measure(GenieACSService $acs, OntDevice $device, string $url, Carbon $deadline): float
    {
        [$bytes, $seconds] = $this->run($acs, $device, $url, self::FIRST_BYTES, $deadline);
        // Sebagian modem mencatat waktu hanya sampai detik: unduhan yang terlalu singkat diulang dengan file ±8 detik.
        if ($seconds < 5) {
            [$bytes, $seconds] = $this->run($acs, $device, $url, $seconds > 0 ? (int) min(self::MAX_BYTES, max(self::FIRST_BYTES, $bytes / $seconds * 8)) : self::MAX_BYTES, $deadline);
        }
        if ($seconds <= 0) {
            throw new RuntimeException('Modem tidak melaporkan waktu tes dengan benar.');
        }

        return round($bytes * 8 / $seconds / 1_000_000, 1);
    }

    /** @return array{0: int, 1: float} jumlah byte dan lamanya (detik) */
    private function run(GenieACSService $acs, OntDevice $device, string $url, int $size, Carbon $total): array
    {
        $started = $acs->setParameterValues($device->genieacs_id, [
            [self::PATH.'.DownloadURL', $url.$size, 'xsd:string'],
            [self::PATH.'.DiagnosticsState', 'Requested', 'xsd:string'],
        ], self::TASK_SECONDS);
        if ($started['state'] !== 'done') {
            throw new RuntimeException($started['state'] === 'fault' ? 'Modem menolak menjalankan tes kecepatan.' : 'Modem tidak menjawab saat tes dimulai.');
        }

        $deadline = now()->addSeconds(self::RUN_SECONDS)->min($total);
        do {
            Sleep::for(3)->seconds();
            // Selama mengunduh, modem boleh tidak menjawab; hanya hasil yang baru dibaca yang dipakai.
            if (! $this->refresh($acs, $device)) {
                continue;
            }
            $tree = $acs->getDeviceDetails($device->genieacs_id);
            $state = (string) $tree->stringValue(self::PATH.'.DiagnosticsState');
            if (str_starts_with($state, 'Complete')) {
                return [
                    (int) $tree->value(self::PATH.'.TestBytesReceived') ?: $size,
                    ($this->time($tree, 'EOMTime') - $this->time($tree, 'BOMTime')) / 1000,
                ];
            }
            if (str_starts_with($state, 'Error')) {
                throw new RuntimeException("Modem gagal mengunduh file tes ({$state}).");
            }
        } while (now()->lt($deadline));

        throw new RuntimeException('Tes tidak selesai pada waktunya: internet sangat lambat, atau modem tidak melaporkan hasilnya.');
    }

    private function refresh(GenieACSService $acs, OntDevice $device): bool
    {
        return $acs->createProvisioningTask($device->genieacs_id, ['name' => 'refreshObject', 'objectName' => self::PATH], self::TASK_SECONDS)['state'] === 'done';
    }

    /** Waktu dalam milidetik; GenieACS menyimpannya sebagai angka (ms) atau teks ISO. */
    private function time(ParameterTree $tree, string $name): float
    {
        $value = $tree->value(self::PATH.".{$name}");

        return is_numeric($value) ? (float) $value : (float) rescue(fn () => Carbon::parse((string) $value)->getPreciseTimestamp(3), 0, report: false);
    }
}
