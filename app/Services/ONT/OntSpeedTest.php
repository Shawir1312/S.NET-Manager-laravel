<?php

namespace App\Services\ONT;

use App\Enums\JobStatus;
use App\Models\OntDevice;
use App\Services\GenieACS\GenieACSService;
use App\Services\GenieACS\ParameterTree;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Tes kecepatan download yang dijalankan modem sendiri (TR-143 DownloadDiagnostics), jadi tidak terpengaruh WiFi.
 * Modem mengunduh file dari Cloudflare; VPS S.NET tidak ikut terbebani.
 */
class OntSpeedTest
{
    private const PATH = 'InternetGatewayDevice.DownloadDiagnostics';

    /** http, bukan https: modem umumnya hanya mendukung HTTP untuk tes ini. */
    private const URL = 'http://speed.cloudflare.com/__down?bytes=';

    private const FIRST_BYTES = 10_000_000;

    /** Cloudflare menolak file 100 MB. */
    private const MAX_BYTES = 50_000_000;

    /** Batas satu unduhan (detik); dua kali unduh harus tetap di bawah batas waktu job asisten (180 detik). */
    private const RUN_SECONDS = 60;

    private const TASK_SECONDS = 10;

    /** @return float kecepatan download dalam Mbps */
    public function download(OntDevice $device): float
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

            [$bytes, $seconds] = $this->run($acs, $device, self::FIRST_BYTES);
            // Sebagian modem mencatat waktu hanya sampai detik: unduhan yang terlalu singkat diulang dengan file ±8 detik.
            if ($seconds < 5) {
                [$bytes, $seconds] = $this->run($acs, $device, $seconds > 0 ? (int) min(self::MAX_BYTES, max(self::FIRST_BYTES, $bytes / $seconds * 8)) : self::MAX_BYTES);
            }
            if ($seconds <= 0) {
                throw new RuntimeException('Modem tidak melaporkan waktu tes dengan benar.');
            }

            return round($bytes * 8 / $seconds / 1_000_000, 1);
        } finally {
            $lock->release();
        }
    }

    /** @return array{0: int, 1: float} jumlah byte dan lamanya (detik) */
    private function run(GenieACSService $acs, OntDevice $device, int $size): array
    {
        $started = $acs->setParameterValues($device->genieacs_id, [
            [self::PATH.'.DownloadURL', self::URL.$size, 'xsd:string'],
            [self::PATH.'.DiagnosticsState', 'Requested', 'xsd:string'],
        ], self::TASK_SECONDS);
        if ($started['state'] !== 'done') {
            throw new RuntimeException($started['state'] === 'fault' ? 'Modem menolak menjalankan tes kecepatan.' : 'Modem tidak menjawab saat tes dimulai.');
        }

        $deadline = now()->addSeconds(self::RUN_SECONDS);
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

        throw new RuntimeException('Tes belum selesai dalam '.self::RUN_SECONDS.' detik: internet sangat lambat, atau modem tidak melaporkan hasilnya.');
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
