<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Process;

abstract class TestCase extends BaseTestCase
{
    /** Perintah baca-saja yang dipanggil halaman status; di tes selalu dijawab "tidak tersedia". */
    private const STATUS_COMMANDS = [
        'sudo -n wg show *',
        "'sudo' '-n' 'wg' 'show'",
        "'which' 'wg'",
        "'systemctl' 'is-active' *",
        "'systemctl' 'show' *",
        "'ss' '-lun'",
        "'freeradius' '-v'",
    ];

    /**
     * Tes tidak boleh menjalankan perintah sistem sungguhan (wg, iptables, systemctl, …): pernah memutus
     * tunnel router produksi. Perintah lain gagal kecuali dipalsukan dengan Process::fake([...]) di tesnya.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Process::fake(array_fill_keys(self::STATUS_COMMANDS, Process::result(exitCode: 1)));
        Process::preventStrayProcesses();
    }
}
