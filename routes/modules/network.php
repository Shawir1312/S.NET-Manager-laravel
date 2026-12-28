<?php

use App\Http\Controllers\RouterController;
use Illuminate\Support\Facades\Route;

Route::post('/routers/sync-radius', [RouterController::class, 'syncRadius'])->name('routers.sync-radius');
Route::post('/routers/test', [RouterController::class, 'test'])->name('routers.test-new');
Route::resource('routers', RouterController::class)->except('show');
Route::post('/routers/{router}/test', [RouterController::class, 'test'])->name('routers.test');
Route::get('/routers/{router}/status', [RouterController::class, 'status'])->middleware('throttle:120,1')->name('routers.status');
Route::get('/routers/{router}/interfaces', [RouterController::class, 'interfaces'])->middleware('throttle:60,1,router-interfaces')->name('routers.interfaces');
