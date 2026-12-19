<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Support\Stock\Restock;
use App\Support\Stock\SiteInventory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SiteInventoryController extends Controller
{
    /** Add a product to a site. */
    public function store(Request $request, Site $site): RedirectResponse
    {
        $this->authorizeSite($request, $site);

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'current_stock' => ['required', 'integer', 'min:0'],
            'alert_threshold' => ['required', 'integer', 'min:0'],
            'critical_threshold' => ['required', 'integer', 'min:0', 'lte:alert_threshold'],
        ]);

        $company = $request->user()->company;

        abort_if(! $company->products()->where('id', $validated['product_id'])->exists(), 403);

        $already = $site->siteProducts()->where('product_id', $validated['product_id'])->exists();
        if ($already) {
            return back()->withErrors(['product_id' => 'Ce produit est déjà dans l\'inventaire de ce site.']);
        }

        // Le produit entre aussi dans les rapports ouverts du site, et ses hôtesses sont prévenues
        SiteInventory::add(
            $site,
            $company->products()->findOrFail($validated['product_id']),
            $validated['current_stock'],
            $validated['alert_threshold'],
            $validated['critical_threshold'],
            $request->user(),
        );

        return back()->with('success', 'Produit ajouté à l\'inventaire.');
    }

    /** Update stock or thresholds. */
    public function update(Request $request, Site $site, SiteProduct $inventory): RedirectResponse
    {
        $this->authorizeSite($request, $site);
        abort_if($inventory->site_id !== $site->id, 404);

        $validated = $request->validate([
            'current_stock' => ['required', 'integer', 'min:0'],
            'alert_threshold' => ['required', 'integer', 'min:0'],
            'critical_threshold' => ['required', 'integer', 'min:0', 'lte:alert_threshold'],
            'notes' => ['nullable', 'string', 'max:500'],
            // Déjà vendu aujourd'hui, pas encore envoyé dans un rapport
            'unsent_units' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        // Un stock saisi à la main est un inventaire : l'écart est tracé dans le journal, compté dans les
        // rapports ouverts du site, et ses hôtesses sont prévenues
        SiteInventory::adjust(
            $inventory,
            $validated['current_stock'],
            $validated['alert_threshold'],
            $validated['critical_threshold'],
            $validated['notes'] ?? null,
            $request->user(),
            (int) ($validated['unsent_units'] ?? 0),
        );

        return back()->with('success', 'Stock mis à jour.');
    }

    /** Réassort : ajoute une livraison au stock du site. */
    public function restock(Request $request, Site $site, SiteProduct $inventory): RedirectResponse
    {
        $this->authorizeSite($request, $site);
        abort_if($inventory->site_id !== $site->id, 404);

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'quantity.min' => 'Indiquez au moins une unité livrée.',
        ]);

        // Mouvement de stock, puis les hôtesses du site prévenues sur leur téléphone
        Restock::record($inventory, $validated['quantity'], $request->user(), $validated['notes'] ?? null);

        return back()->with('success', "Réassort de {$validated['quantity']} enregistré.");
    }

    /** Remove a product from a site. */
    public function destroy(Request $request, Site $site, SiteProduct $inventory): RedirectResponse
    {
        $this->authorizeSite($request, $site);
        abort_if($inventory->site_id !== $site->id, 404);

        // Refusé s'il figure dans des ventes enregistrées (les rapports référencent la ligne d'inventaire)
        if ($error = SiteInventory::remove($inventory, $request->user())) {
            return back()->withErrors(['inventory' => $error]);
        }

        return back()->with('success', 'Produit retiré de l\'inventaire.');
    }

    private function authorizeSite(Request $request, Site $site): void
    {
        abort_if($site->company_id !== $request->user()->company_id, 403);
        abort_unless($request->user()->managesSite($site->id), 403);
    }
}
