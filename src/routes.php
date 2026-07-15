<?php

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\ReportAdminController;
use Vctrs\Plugins\VbLookerStudio\Http\Controllers\ReportController;

// ── Session-authed /api/v1/looker-studio/* (extracted-plugin browser surface) ───
// Served through the host `session-api` group (Sanctum SPA cookie + tenant context
// + the RLS tenant GUC). The ESM module UI consumes these enveloped endpoints via
// the vendored @vctrs/plugin-ui client kit. No Inertia surface remains.
Route::middleware(['web', 'session-api'])->prefix('api/v1/looker-studio')->name('looker-studio.api.')->group(function () {
    Route::get('/reports', [ReportController::class, 'list'])
        ->middleware('can:looker-studio.view.rooftop')->name('reports.list');

    Route::post('/reports/reorder', [ReportController::class, 'reorder'])
        ->middleware('can:looker-studio.manage.rooftop')->name('reports.reorder');

    Route::post('/reports', [ReportController::class, 'store'])
        ->middleware('can:looker-studio.manage.rooftop')->name('reports.store');
    Route::put('/reports/{id}', [ReportController::class, 'update'])
        ->middleware('can:looker-studio.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.update');
    Route::delete('/reports/{id}', [ReportController::class, 'destroy'])
        ->middleware('can:looker-studio.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.destroy');

    Route::put('/reports/{id}/admin', [ReportAdminController::class, 'update'])
        ->middleware('can:looker-studio.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.admin.update');
    Route::delete('/reports/{id}/admin', [ReportAdminController::class, 'softDelete'])
        ->middleware('can:looker-studio.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.admin.softDelete');
    Route::post('/reports/{id}/admin/restore', [ReportAdminController::class, 'restore'])
        ->middleware('can:looker-studio.admin.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('reports.admin.restore');
});
