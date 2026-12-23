<?php

use App\Http\Controllers\MacApiController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\OntMonitorController;
use Illuminate\Support\Facades\Route;

Route::get('/monitoring/active', [MonitoringController::class, 'active'])->name('monitoring.active');
Route::post('/monitoring/active', [MonitoringController::class, 'activeAction'])->name('monitoring.active.action');
Route::post('/monitoring/disconnect', [MonitoringController::class, 'disconnect'])->name('monitoring.disconnect');
Route::get('/monitoring/mac', [MonitoringController::class, 'mac'])->name('monitoring.mac');
Route::match(['get', 'post'], '/monitoring/mac/api', MacApiController::class)->name('monitoring.mac.api');

Route::get('/ont-monitor', [OntMonitorController::class, 'index'])->name('ont-monitor.index');
Route::get('/ont-monitor/status', [OntMonitorController::class, 'status'])->middleware('throttle:30,1')->name('ont-monitor.status');
Route::post('/ont-monitor/{device}/remote', [OntMonitorController::class, 'remote'])->name('ont-monitor.remote');
Route::delete('/ont-monitor/remote-all', [OntMonitorController::class, 'closeAllRemotes'])->name('ont-monitor.remote.close-all');
Route::delete('/ont-monitor/remote/{remote}', [OntMonitorController::class, 'closeRemote'])->name('ont-monitor.remote.close');
Route::get('/ont-monitor/{device}/clients', [OntMonitorController::class, 'clients'])->middleware('throttle:20,1,ont-clients')->name('ont-monitor.clients');
Route::post('/ont-monitor/{device}/clients/block', [OntMonitorController::class, 'blockClient'])->middleware('throttle:10,1,ont-block')->name('ont-monitor.clients.block');
Route::post('/ont-monitor/{device}/reboot', [OntMonitorController::class, 'reboot'])->middleware('throttle:10,1')->name('ont-monitor.reboot');
