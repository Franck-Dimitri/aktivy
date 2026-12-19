<?php

namespace App\Http\Controllers\Stock;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Support\Stock\Restock;
use App\Support\Stock\SiteInventory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Gestion du stock depuis le terrain, pour l'hôtesse (ses points de vente du moment) et le commercial
 * (les magasins de son portefeuille) : corriger une quantité et réassort pour les deux ; ajouter un produit
 * (du catalogue ou nouveau) et en retirer un, pour le commercial seulement (cf. routes/terrain.php). Mêmes règles que le gérant (cf. SiteInventory) : les
 * rapports ouverts restent justes et les hôtesses du site voient le changement aussitôt.
 */
class FieldStockController extends Controller
{
    /** Ajoute au site un produit du catalogue, ou un nouveau produit créé à la volée. */
    public function store(Request $request, Site $site): RedirectResponse
    {
        $this->authorizeSite($request, $site->company_id, $site->id);
        $company = $request->user()->company;
        $isNew = $request->input('mode') === 'new';

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['existing', 'new'])],
            'product_id' => [Rule::requiredIf(! $isNew), 'nullable', 'integer', Rule::exists('products', 'id')->where('company_id', $company->id)->whereNull('deleted_at')],
            'name' => [Rule::requiredIf($isNew), 'nullable', 'string', 'max:255'],
            'unit' => [Rule::requiredIf($isNew), 'nullable', 'string', 'max:30'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'current_stock' => ['required', 'integer', 'min:0', 'max:1000000'],
            'alert_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'critical_threshold' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ], [
            'product_id.required' => 'Choisissez un produit.',
            'name.required' => 'Donnez un nom au produit.',
        ]);

        $product = $isNew
            ? SiteInventory::findOrCreateProduct($company, $validated['name'], $validated['unit'], isset($validated['price']) ? (float) $validated['price'] : null, $request->user())
            : $company->products()->findOrFail($validated['product_id']);

        if ($site->siteProducts()->where('product_id', $product->id)->exists()) {
            return back()->withErrors(['product_id' => "{$product->name} est déjà dans le stock de ce magasin."]);
        }

        $alert = $validated['alert_threshold'] ?? 10;
        SiteInventory::add($site, $product, $validated['current_stock'], $alert, $validated['critical_threshold'] ?? min(5, $alert), $request->user());

        return back()->with('success', "{$product->name} ajouté au stock.");
    }

    /** Corrige la quantité en stock (inventaire fait sur place). */
    public function update(Request $request, SiteProduct $inventory): RedirectResponse
    {
        $this->authorizeSite($request, $inventory->company_id, $inventory->site_id);

        $validated = $request->validate([
            'current_stock' => ['required', 'integer', 'min:0', 'max:1000000'],
            // Déjà vendu aujourd'hui, pas encore envoyé dans un rapport
            'unsent_units' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        SiteInventory::adjust($inventory, $validated['current_stock'], null, null, $validated['notes'] ?? null, $request->user(), (int) ($validated['unsent_units'] ?? 0));

        return back()->with('success', 'Stock corrigé.');
    }

    /** Réassort : ajoute une livraison au stock. */
    public function restock(Request $request, SiteProduct $inventory): RedirectResponse
    {
        $this->authorizeSite($request, $inventory->company_id, $inventory->site_id);

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['quantity.min' => 'Indiquez au moins une unité livrée.']);

        Restock::record($inventory, $validated['quantity'], $request->user(), $validated['notes'] ?? null);

        return back()->with('success', "Réassort de {$validated['quantity']} enregistré.");
    }

    /** Retire un produit du magasin (refusé s'il a déjà été vendu). */
    public function destroy(Request $request, SiteProduct $inventory): RedirectResponse
    {
        $this->authorizeSite($request, $inventory->company_id, $inventory->site_id);

        if ($error = SiteInventory::remove($inventory, $request->user())) {
            return back()->withErrors(['inventory' => $error]);
        }

        return back()->with('success', 'Produit retiré du stock.');
    }

    /**
     * Hôtesse : un point de vente où elle est affectée aujourd'hui. Commercial : un magasin de son
     * portefeuille. Toujours dans sa propre entreprise.
     */
    private function authorizeSite(Request $request, int $companyId, int $siteId): void
    {
        $user = $request->user();

        $allowed = $companyId === $user->company_id && match (true) {
            $user->hasRole(Role::FieldAgent) => $user->affectations()->current()->where('site_id', $siteId)->exists(),
            $user->hasRole(Role::Commercial) => $user->managesSite($siteId),
            default => false,
        };

        abort_unless($allowed, 403, 'Ce point de vente ne fait pas partie des vôtres.');
    }
}
