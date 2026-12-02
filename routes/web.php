<?php

use Illuminate\Support\Facades\Route;
use Modules\MachineCosts\Http\Controllers\MachineCostController;

/*
 * Core's admin stack. TabAccessMiddleware keeps a path that no access tab
 * covers Admin-only, which is what these settings are.
 */
Route::middleware(['web', 'auth', 'tab.access'])
    ->prefix('admin')
    ->as('admin.')
    ->group(function () {
        Route::get('/machine-costs', [MachineCostController::class, 'index'])->name('machine-costs.index');
        Route::put('/machine-costs', [MachineCostController::class, 'update'])->name('machine-costs.update');
        Route::post('/machine-costs/recalculate', [MachineCostController::class, 'recalculate'])->name('machine-costs.recalculate');
    });
