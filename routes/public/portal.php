<?php

use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\Portal\PortalAuthController;
use App\Http\Controllers\Portal\PortalController;
use App\Http\Controllers\PublicController;
use App\Http\Middleware\PortalAuthenticate;
use Illuminate\Support\Facades\Route;

// Tiap throttle punya awalan sendiri: tanpa itu Laravel menghitung semuanya jadi satu per IP, dan Live Traffic (tiap 3 detik) menghabiskan jatah aksi lain.
Route::prefix('portal')->name('portal.')->group(function () {
    Route::get('/login', [PortalAuthController::class, 'show'])->name('login');
    Route::post('/login', [PortalAuthController::class, 'login'])->middleware('throttle:20,1,portal-login-attempt')->name('login.attempt');
    Route::post('/logout', [PortalAuthController::class, 'logout'])->name('logout');

    Route::middleware(PortalAuthenticate::class)->group(function () {
        Route::get('/', [PortalController::class, 'home'])->name('home');
        Route::post('/wifi', [PortalController::class, 'wifi'])->middleware('throttle:5,1,portal-wifi')->name('wifi');
        Route::post('/reboot', [PortalController::class, 'reboot'])->middleware('throttle:3,10,portal-reboot')->name('reboot');
        Route::get('/clients', [PortalController::class, 'clients'])->middleware('throttle:10,1,portal-clients')->name('clients');
        Route::post('/clients/block', [PortalController::class, 'blockClient'])->middleware('throttle:10,1,portal-block')->name('clients.block');
        Route::post('/password', [PortalController::class, 'password'])->middleware('throttle:5,1,portal-password')->name('password');
        Route::post('/pay', [PortalController::class, 'pay'])->middleware('throttle:10,1,portal-pay')->name('pay');
        Route::get('/pay/status', [PortalController::class, 'paymentStatus'])->middleware('throttle:60,1,portal-pay-status')->name('pay.status');
        Route::get('/traffic', [PortalController::class, 'traffic'])->middleware('throttle:60,1,portal-traffic')->name('traffic');
    });
});

Route::get('/isolir', [PublicController::class, 'isolir'])->name('isolir');
Route::post('/isolir/pay', [PublicController::class, 'isolirPay'])->middleware('throttle:10,1,isolir-pay')->name('isolir.pay');
Route::redirect('/speedtest', 'https://www.speedtest.net')->name('speedtest');
Route::get('/voucher', [PublicController::class, 'voucher'])->middleware('throttle:30,1,voucher-check')->name('voucher.check');
Route::post('/webhooks/payment', PaymentWebhookController::class)->middleware('throttle:120,1,webhooks-payment')->name('webhooks.payment');
