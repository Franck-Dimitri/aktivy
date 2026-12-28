<?php

use App\Enums\Module;
use App\Enums\Role;
use App\Http\Controllers\ReportPhotoController;
use App\Http\Controllers\Reports\ActivityReportController;
use App\Http\Controllers\Stock\FieldStockController;
use App\Http\Controllers\Terrain\ControlController;
use App\Http\Controllers\Terrain\DailyReportController;
use App\Http\Controllers\Terrain\ExternalShopController;
use App\Http\Controllers\Terrain\HomeController;
use App\Http\Controllers\Terrain\PlanningController;
use App\Http\Controllers\Terrain\PurchaseOrderController;
use App\Http\Controllers\Terrain\ReportHistoryController;
use App\Http\Controllers\Terrain\ReportPdfController;
use App\Http\Controllers\Terrain\SalesController;
use App\Http\Controllers\Terrain\StatsController;
use App\Http\Controllers\Terrain\StockController;
use App\Http\Controllers\Terrain\TicketController;
use App\Http\Controllers\Terrain\VisitController;
use App\Http\Middleware\EnsureModuleIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', EnsureUserHasRole::using(Role::FieldAgent), EnsureModuleIsActive::using(Module::Terrain)])
    ->prefix('terrain')
    ->name('terrain.')
    ->group(function () {
        Route::get('/', HomeController::class)->name('home');

        // Pointage
        Route::post('visite', [VisitController::class, 'store'])->name('visit.store');
        Route::patch('visite/{visit}/quitter', [VisitController::class, 'checkout'])->name('visit.checkout');

        // Rapport journalier
        Route::get('rapport/{visit}', [DailyReportController::class, 'show'])->name('report.show');
        Route::put('rapport/{visit}', [DailyReportController::class, 'update'])->name('report.update');
        Route::post('rapport/{visit}/soumettre', [DailyReportController::class, 'submit'])->name('report.submit');
        Route::post('rapport/{visit}/signaler', [DailyReportController::class, 'flag'])->name('report.flag');
        Route::post('rapport/{visit}/photos', [ReportPhotoController::class, 'store'])->middleware(EnsureModuleIsActive::using(Module::Photos))->name('report.photos.store');
        Route::delete('rapport/{visit}/photos/{photo}', [ReportPhotoController::class, 'destroy'])->name('report.photos.destroy');

        // Statistiques personnelles
        Route::get('stats', StatsController::class)->name('stats');

        // Planning / présence
        Route::get('planning', PlanningController::class)->name('planning');

        // Historique des rapports, et leur PDF (même document que celui du gérant, selon le forfait)
        Route::get('rapports', ReportHistoryController::class)->name('reports.index');
        Route::get('rapports/{dailyReport}/pdf', ReportPdfController::class)
            ->middleware(EnsureModuleIsActive::using(Module::Reporting))
            ->name('reports.pdf');
        // Son rapport d'activité en PDF (semaine, mois ou dates libres)
        Route::get('mon-activite', [ActivityReportController::class, 'mine'])
            ->middleware(EnsureModuleIsActive::using(Module::Reporting))
            ->name('activity.pdf');

        // Stock de ses points de vente, en lecture seule
        Route::get('stock', StockController::class)->name('stock');
        // Stock de ses points de vente : corriger et réassort (ajouter ou retirer un produit : gérant et commercial)
        Route::patch('stock/{inventory}', [FieldStockController::class, 'update'])->name('stock.update');
        Route::post('stock/{inventory}/reassort', [FieldStockController::class, 'restock'])
            ->middleware(EnsureModuleIsActive::using(Module::Stocks))->name('stock.restock');

        // Bons de commande de ses points de vente
        Route::middleware(EnsureModuleIsActive::using(Module::Stocks))->group(function () {
            Route::get('commandes', [PurchaseOrderController::class, 'index'])->name('orders.index');
            Route::post('commandes', [PurchaseOrderController::class, 'store'])->middleware('throttle:10,1')->name('orders.store');
            // Photo du bon papier : un nouveau bon, ou la copie d'un bon déjà envoyé
            Route::post('commandes/photo', [PurchaseOrderController::class, 'storePaper'])->middleware('throttle:10,1')->name('orders.paper');
            Route::post('commandes/{order}/photo', [PurchaseOrderController::class, 'addPhotos'])->middleware('throttle:10,1')->name('orders.photos');
            Route::get('commandes/{order}/pdf', [PurchaseOrderController::class, 'pdf'])->name('orders.pdf');
        });

        // Ventes en boutique extérieure (saisies dans le rapport du jour)
        Route::get('boutiques-exterieures', ExternalShopController::class)->name('external-shops');

        // Notes données par les commerciaux
        Route::get('controles', ControlController::class)->name('controls');

        // Ventes (historique détaillé)
        Route::get('ventes', SalesController::class)->name('sales');

        // Tickets / demandes
        Route::middleware(EnsureModuleIsActive::using(Module::Requests))->group(function () {
            Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
            Route::post('tickets', [TicketController::class, 'store'])->name('tickets.store');
            Route::delete('tickets/{ticket}', [TicketController::class, 'cancel'])->name('tickets.cancel');
        });
    });
