<?php

use App\Enums\Module;
use App\Enums\Role;
use App\Http\Controllers\Commercial\ControlVisitController;
use App\Http\Controllers\Commercial\TourController;
use App\Http\Middleware\EnsureModuleIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

// Espace du commercial (téléphone, hors ligne) : tournée, visites de contrôle, fiches des hôtesses
Route::middleware(['auth', 'verified', EnsureUserHasRole::using(Role::Commercial), EnsureModuleIsActive::using(Module::Terrain)])
    ->prefix('commercial')->name('commercial.')->group(function () {
        Route::get('/', [TourController::class, 'index'])->name('home');
        Route::get('visites', [TourController::class, 'history'])->name('history');
        Route::post('visites', [ControlVisitController::class, 'store'])->name('visits.store');
        Route::post('visites/{visit}/fiches', [ControlVisitController::class, 'sheet'])->name('visits.sheet');
        Route::post('visites/{visit}/inventaire', [ControlVisitController::class, 'inventory'])->middleware(EnsureModuleIsActive::using(Module::Stocks))->name('visits.inventory');
        Route::patch('visites/{visit}/quitter', [ControlVisitController::class, 'checkout'])->name('visits.checkout');
    });
