<?php

use App\Enums\Module;
use App\Enums\Role;
use App\Http\Controllers\Commercial\ActionPlanController;
use App\Http\Controllers\Commercial\ControlVisitController;
use App\Http\Controllers\Commercial\DashboardController;
use App\Http\Controllers\Commercial\StockController;
use App\Http\Controllers\Commercial\TourController;
use App\Http\Controllers\Reports\ActivityReportController;
use App\Http\Controllers\Stock\FieldStockController;
use App\Http\Middleware\EnsureModuleIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

// Espace du commercial (téléphone, hors ligne) : tournée, visites de contrôle, fiches des hôtesses
Route::middleware(['auth', 'verified', EnsureUserHasRole::using(Role::Commercial), EnsureModuleIsActive::using(Module::Terrain)])
    ->prefix('commercial')->name('commercial.')->group(function () {
        Route::get('tableau-de-bord', DashboardController::class)->name('dashboard');
        Route::get('/', [TourController::class, 'index'])->name('home');
        Route::get('visites', [TourController::class, 'history'])->name('history');
        // Son rapport d'activité en PDF (semaine, mois ou dates libres)
        Route::get('mon-activite', [ActivityReportController::class, 'mine'])->middleware(EnsureModuleIsActive::using(Module::Reporting))->name('activity.pdf');
        Route::post('visites', [ControlVisitController::class, 'store'])->name('visits.store');
        Route::post('visites/{visit}/fiches', [ControlVisitController::class, 'sheet'])->name('visits.sheet');
        Route::post('visites/{visit}/inventaire', [ControlVisitController::class, 'inventory'])->middleware(EnsureModuleIsActive::using(Module::Stocks))->name('visits.inventory');
        Route::patch('visites/{visit}/quitter', [ControlVisitController::class, 'checkout'])->name('visits.checkout');

        // Plan d'action de la semaine suivante, envoyé à ses responsables (idéalement le samedi)
        Route::get('plan', [ActionPlanController::class, 'show'])->name('plan');
        Route::post('plan', [ActionPlanController::class, 'store'])->name('plan.store');

        // Stock des magasins du portefeuille : consultation, ajout de produits, corrections, retraits, réassort
        Route::get('stock', [StockController::class, 'index'])->name('stock');
        Route::post('stock/magasins/{site}/produits', [FieldStockController::class, 'store'])->name('stock.store');
        Route::patch('stock/{inventory}', [FieldStockController::class, 'update'])->name('stock.update');
        Route::delete('stock/{inventory}', [FieldStockController::class, 'destroy'])->name('stock.destroy');
        Route::post('stock/{inventory}/reassort', [FieldStockController::class, 'restock'])
            ->middleware(EnsureModuleIsActive::using(Module::Stocks))->name('stock.restock');
    });
