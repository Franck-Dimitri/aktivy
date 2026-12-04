<?php

namespace App\Http\Controllers\Commercial;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Support\Stock\Restock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock des magasins du portefeuille du commercial (supermarché, hypermarché, boutique… peu importe) :
 * il voit ce qui reste sur chaque point de vente et enregistre les réassorts qu'il apporte. Les
 * hôtesses du magasin sont prévenues, comme pour un réassort fait par le gérant.
 */
class StockController extends Controller
{
    public function index(Request $request): Response
    {
        $siteIds = $request->user()->managedSiteIds() ?? [];

        $sites = Site::whereIn('id', $siteIds)->orderBy('name')
            ->with(['siteProducts' => fn ($q) => $q->with('product:id,name,unit,image')->orderBy('current_stock')])
            ->get(['id', 'name', 'city', 'type'])
            ->map(fn (Site $site) => [
                'id' => $site->id,
                'name' => $site->name,
                'city' => $site->city,
                'type' => $site->type?->label(),
                'products' => $site->siteProducts
                    ->filter(fn (SiteProduct $i) => $i->product !== null)
                    ->map(fn (SiteProduct $i) => [
                        'uuid' => $i->uuid,
                        'name' => $i->product->name,
                        'unit' => $i->product->unit,
                        'stock' => (int) $i->current_stock,
                        'status' => $i->stockStatus(),
                    ])->values(),
            ]);

        return Inertia::render('commercial/stock', [
            'sites' => $sites,
        ]);
    }

    public function restock(Request $request, SiteProduct $inventory): RedirectResponse
    {
        // Seulement sur un magasin de son portefeuille (affectation en cours), dans son entreprise
        abort_unless(
            $inventory->company_id === $request->user()->company_id && $request->user()->managesSite($inventory->site_id),
            403,
            'Ce point de vente n’est pas dans votre portefeuille.',
        );

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'quantity.min' => 'Indiquez au moins une unité livrée.',
        ]);

        Restock::record($inventory, $validated['quantity'], $request->user(), $validated['notes'] ?? null);

        return back()->with('success', "Réassort de {$validated['quantity']} enregistré.");
    }
}
