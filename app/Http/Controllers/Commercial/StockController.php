<?php

namespace App\Http\Controllers\Commercial;

use App\Enums\Module;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Support\Stock\SiteInventory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock des magasins du portefeuille du commercial (supermarché, hypermarché, boutique… peu importe) :
 * ce qui reste sur chaque point de vente. Il le gère comme le gérant (Stock\FieldStockController) :
 * ajouter un produit du catalogue ou un nouveau, corriger, réassort, retirer. Les hôtesses du magasin
 * voient chaque changement aussitôt, même en service.
 */
class StockController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $siteIds = $user->managedSiteIds() ?? [];

        $unsent = SiteInventory::unsentUnits($siteIds);

        $sites = Site::whereIn('id', $siteIds)->orderBy('name')
            ->with(['siteProducts' => fn ($q) => $q->with('product:id,name,unit,price,image')->orderBy('current_stock')])
            ->get(['id', 'uuid', 'name', 'city', 'type'])
            ->map(fn (Site $site) => [
                'id' => $site->id,
                'uuid' => $site->uuid,
                'name' => $site->name,
                'city' => $site->city,
                'type' => $site->type?->label(),
                'products' => $site->siteProducts
                    ->filter(fn (SiteProduct $i) => $i->product !== null)
                    ->map(fn (SiteProduct $i) => [
                        'uuid' => $i->uuid,
                        'product_id' => $i->product_id,
                        'name' => $i->product->name,
                        'unit' => $i->product->unit,
                        'price' => (float) $i->product->price,
                        'stock' => (int) $i->current_stock,
                        'unsent' => $unsent[$i->id] ?? null,
                        'alert_threshold' => (int) $i->alert_threshold,
                        'critical_threshold' => (int) $i->critical_threshold,
                        'status' => $i->stockStatus(),
                    ])->values(),
            ]);

        return Inertia::render('commercial/stock', [
            'sites' => $sites,
            'catalogue' => SiteInventory::catalogue($user->company),
            'can_restock' => $user->company->hasModule(Module::Stocks),
        ]);
    }
}
