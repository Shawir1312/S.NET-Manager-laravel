<?php

use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::get('/reports/sales', [ReportController::class, 'sales'])->name('reports.sales');
Route::get('/reports/sales/export', [ReportController::class, 'salesExport'])->name('reports.sales.export');
Route::delete('/reports/sales/{sale}', [ReportController::class, 'salesDestroy'])->name('reports.sales.destroy');
Route::post('/reports/sales/mulai-nol', [ReportController::class, 'startFromZero'])->name('reports.sales.start-zero');
Route::get('/reports/usage', [ReportController::class, 'usage'])->name('reports.usage');
Route::get('/reports/usage/export', [ReportController::class, 'usageExport'])->name('reports.usage.export');
Route::delete('/reports/usage', [ReportController::class, 'usageDestroy'])->name('reports.usage.destroy');
Route::get('/reports/penagihan', [ReportController::class, 'penagihan'])->name('reports.penagihan');
Route::post('/reports/penagihan', [ReportController::class, 'penagihanStore'])->name('reports.penagihan.store');
Route::post('/reports/penagihan/tutup-buku', [ReportController::class, 'penagihanClose'])->name('reports.penagihan.close');
Route::get('/reports/penagihan/export', [ReportController::class, 'penagihanExport'])->name('reports.penagihan.export');
Route::delete('/reports/penagihan/{penagihan}', [ReportController::class, 'penagihanDestroy'])->name('reports.penagihan.destroy');
