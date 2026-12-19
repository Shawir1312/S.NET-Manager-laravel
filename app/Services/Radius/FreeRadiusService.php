<?php

namespace App\Services\Radius;

use Illuminate\Support\Facades\Process;

/** Service FreeRADIUS di server ini. */
class FreeRadiusService
{
    /** Daftar NAS (router) hanya dibaca FreeRADIUS saat start. Dilewati saat tes agar service asli tidak tersentuh. */
    public function restart(): void
    {
        if (PHP_OS_FAMILY === 'Linux' && ! app()->runningUnitTests()) {
            rescue(fn () => Process::timeout(30)->run(['sudo', '-n', 'systemctl', 'restart', 'freeradius']), report: false);
        }
    }
}
