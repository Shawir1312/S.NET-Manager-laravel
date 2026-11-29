<?php

use App\Http\Controllers\NetworkMapController;
use Illuminate\Support\Facades\Route;

// Peta jaringan: server/OLT (PON) → splitter → ODC/ODP → pelanggan.
Route::get('/peta-jaringan', [NetworkMapController::class, 'index'])->name('map.index');
Route::get('/peta-jaringan/{router}/data', [NetworkMapController::class, 'data'])->whereNumber('router')->name('map.data');
Route::put('/peta-jaringan/pelanggan/{customer}', [NetworkMapController::class, 'updateCustomer'])->name('map.customer.update');
Route::put('/peta-jaringan/server/{router}', [NetworkMapController::class, 'updateServer'])->name('map.server.update');
Route::put('/peta-jaringan/jalur/{type}/{id}', [NetworkMapController::class, 'updatePath'])->whereIn('type', ['customer', 'splitter', 'odc', 'odp'])->whereNumber('id')->name('map.path.update');
Route::post('/peta-jaringan/sumber-peta', [NetworkMapController::class, 'saveSources'])->name('map.sources');
Route::post('/peta-jaringan/link-publik', [NetworkMapController::class, 'regenerateToken'])->name('map.token');
Route::post('/peta-jaringan/{type}', [NetworkMapController::class, 'storeNode'])->whereIn('type', ['splitter', 'odc', 'odp'])->name('map.node.store');
Route::put('/peta-jaringan/{type}/{id}', [NetworkMapController::class, 'updateNode'])->whereIn('type', ['splitter', 'odc', 'odp'])->whereNumber('id')->name('map.node.update');
Route::delete('/peta-jaringan/{type}/{id}', [NetworkMapController::class, 'destroyNode'])->whereIn('type', ['splitter', 'odc', 'odp'])->whereNumber('id')->name('map.node.destroy');
