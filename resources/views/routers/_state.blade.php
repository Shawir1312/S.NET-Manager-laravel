{{-- Status koneksi nyata router (hasil cek API tiap menit). Variabel: $router --}}
@php($state = $router->connectionState())
@php($title = match ($state) {
    'online' => 'Terhubung — dicek '.$router->last_checked_at?->diffForHumans(),
    'offline' => 'Tidak bisa dihubungi sejak dicek '.$router->last_checked_at?->diffForHumans().($router->last_error ? ': '.$router->last_error : '').($router->last_seen ? '. Terakhir online '.$router->last_seen->diffForHumans() : ''),
    'unknown' => 'Belum dicek. Pastikan cron "php artisan schedule:run" berjalan tiap menit.',
    default => 'Router dinonaktifkan di setelan',
})
<span class="js-router-state badge {{ ['online' => 'bg-success', 'offline' => 'bg-danger', 'unknown' => 'bg-warning text-dark', 'disabled' => 'bg-secondary'][$state] }}" title="{{ $title }}">
    <span class="status-dot {{ $state === 'online' ? 'online' : 'offline' }}"></span>{{ ['online' => 'Online', 'offline' => 'Offline', 'unknown' => 'Belum dicek', 'disabled' => 'Nonaktif'][$state] }}
</span>
