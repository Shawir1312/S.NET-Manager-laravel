<?php

use App\Http\Controllers\RedundancyController;
use App\Http\Controllers\SettingController;
use Illuminate\Support\Facades\Route;

Route::prefix('settings')->name('settings.')->group(function () {
    Route::get('/general', [SettingController::class, 'general'])->name('general');
    Route::post('/radius/restart', [SettingController::class, 'restartRadius'])->middleware('throttle:5,1')->name('radius.restart');
    Route::post('/announcements', [SettingController::class, 'storeAnnouncement'])->name('announcements.store');
    Route::post('/announcements/{announcement}/toggle', [SettingController::class, 'toggleAnnouncement'])->name('announcements.toggle');
    Route::delete('/announcements/{announcement}', [SettingController::class, 'destroyAnnouncement'])->name('announcements.destroy');
    Route::get('/audit', [SettingController::class, 'audit'])->name('audit');
    Route::get('/server-redundan', [RedundancyController::class, 'edit'])->name('redundant');
    Route::put('/server-redundan', [RedundancyController::class, 'update'])->name('redundant.update');
    Route::post('/server-redundan/sinkron', [RedundancyController::class, 'run'])->middleware('throttle:10,1')->name('redundant.run');
    Route::get('/server-redundan/ping', [RedundancyController::class, 'ping'])->middleware('throttle:30,1')->name('redundant.ping');
    Route::post('/server-redundan/cabang', [RedundancyController::class, 'storeNode'])->name('redundant.nodes.store');
    Route::put('/server-redundan/cabang/{node}', [RedundancyController::class, 'updateNode'])->name('redundant.nodes.update');
    Route::post('/server-redundan/cabang/{node}/kunci', [RedundancyController::class, 'regenerateNodeKey'])->name('redundant.nodes.key');
    Route::delete('/server-redundan/cabang/{node}', [RedundancyController::class, 'destroyNode'])->name('redundant.nodes.destroy');
    Route::delete('/server-redundan/konflik/{log}', [RedundancyController::class, 'resolveConflict'])->name('redundant.conflict');
    Route::get('/backup', [SettingController::class, 'backup'])->name('backup');
    Route::post('/backup', [SettingController::class, 'createBackup'])->middleware('throttle:5,1')->name('backup.create');
    Route::get('/backup/{file}', [SettingController::class, 'downloadBackup'])->where('file', '[A-Za-z0-9.\-]+')->name('backup.download');
});
