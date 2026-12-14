<?php

use App\Http\Controllers\SyncWebhookController;
use App\Http\Controllers\WaInboxWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/wa-inbox', WaInboxWebhookController::class)->middleware('throttle:300,1')->name('webhooks.wa-inbox');

// Sinkron dua arah antar server (VPS ⇄ lokal); isi terenkripsi dengan kunci sinkron, bukan CSRF.
Route::post('/webhooks/sync/pull', [SyncWebhookController::class, 'pull'])->middleware('throttle:240,1')->name('webhooks.sync.pull');
Route::post('/webhooks/sync/push', [SyncWebhookController::class, 'push'])->middleware('throttle:240,1')->name('webhooks.sync.push');
