<?php

namespace App\Support\Stock;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Models\Company;
use App\Models\DailyReport;
use App\Models\DailyReportLine;
use App\Models\Product;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gestion du stock d'un point de vente, la même pour le gérant, le superviseur, le commercial et
 * l'hôtesse : ajouter un produit (du catalogue ou nouveau), corriger une quantité, retirer un produit.
 *
 * Après chaque changement, les rapports du jour encore ouverts sur ce site restent justes (un produit
 * ajouté y entre aussitôt ; réassorts et corrections comptent dans le stock disponible, cf.
 * ReportSales::restocked) et les hôtesses du site sont prévenues : leur écran se met à jour en direct.
 */
final class SiteInventory
{
    /** Ajoute un produit au site, avec son stock de départ et ses seuils. */
    public static function add(Site $site, Product $product, int $stock, int $alert, int $critical, User $by): SiteProduct
    {
        $inventory = DB::transaction(function () use ($site, $product, $stock, $alert, $critical, $by) {
            $inventory = SiteProduct::create([
                'company_id' => $site->company_id,
                'site_id' => $site->id,
                'product_id' => $product->id,
                'current_stock' => 0,
                'alert_threshold' => $alert,
                'critical_threshold' => min($critical, $alert),
                'updated_by' => $by->id,
            ]);

            StockLedger::set($inventory, $stock, StockMovement::INITIAL, $by);

            // Rapports ouverts : le produit y entre aussitôt, avec son stock de départ
            foreach (self::openReports($site->id) as $report) {
                DailyReportLine::create([
                    'daily_report_id' => $report->id,
                    'site_product_id' => $inventory->id,
                    'product_name' => $product->name,
                    'unit' => $product->unit,
                    'unit_price' => $product->price ?? 0,
                    'opening_stock' => $stock,
                    'units_sold' => 0,
                    'closing_stock' => $stock,
                    'revenue' => 0,
                ]);
            }

            return $inventory;
        });

        self::announce($inventory, "{$product->name} ajouté au stock ({$stock} {$product->unit}).", $by);

        return $inventory;
    }

    /**
     * Corrige la quantité en stock (et les seuils, s'ils sont donnés).
     *
     * $counted est ce qui se trouve vraiment en rayon. Les ventes du jour ne sortent du stock qu'à l'envoi du
     * rapport : celles déjà faites et pas encore envoyées ($unsent) s'y ajoutent, sinon elles seraient
     * déduites deux fois. Sans rapport ouvert (il vient d'être envoyé), elles sont déjà déduites : ignorées.
     */
    public static function adjust(SiteProduct $inventory, int $counted, ?int $alert, ?int $critical, ?string $notes, User $by, int $unsent = 0): void
    {
        $stock = $counted + ($unsent > 0 && array_key_exists($inventory->id, self::unsentUnits([$inventory->site_id])) ? $unsent : 0);

        if ($alert !== null && $critical !== null) {
            $inventory->update(['alert_threshold' => $alert, 'critical_threshold' => min($critical, $alert), 'updated_by' => $by->id]);
        }

        $before = $inventory->current_stock;
        StockLedger::set($inventory, $stock, StockMovement::ADJUSTMENT, $by, $notes);

        // Rapports ouverts : l'écart est reporté sur leur stock d'ouverture, pour que le stock disponible et la
        // clôture restent justes. Reporté ici plutôt que déduit de l'heure du mouvement : une correction faite
        // dans la même seconde que la prise de service aurait été comptée deux fois.
        $delta = $stock - $before;
        if ($delta !== 0) {
            DailyReportLine::where('site_product_id', $inventory->id)
                ->whereIn('daily_report_id', self::openReports($inventory->site_id)->pluck('id'))
                ->update([
                    'opening_stock' => DB::raw("opening_stock + ({$delta})"),
                    'closing_stock' => DB::raw("closing_stock + ({$delta})"),
                ]);
        }

        if ($before !== $stock) {
            $inventory->loadMissing('product:id,name,unit');
            self::announce($inventory, "Stock de {$inventory->product?->name} corrigé : {$before} → {$stock} {$inventory->product?->unit}.", $by);
        }
    }

    /**
     * Retire le produit du site. Refusé (message renvoyé) s'il figure dans un rapport, envoyé ou en cours :
     * ses lignes restent liées à l'historique, et une hôtesse en service peut avoir des ventes saisies sur son
     * téléphone, pas encore envoyées. On met alors son stock à 0.
     */
    public static function remove(SiteProduct $inventory, User $by): ?string
    {
        if (DailyReportLine::where('site_product_id', $inventory->id)->exists()) {
            return 'Ce produit figure dans un rapport (en cours ou envoyé) : il ne peut pas être retiré. Mettez son stock à 0.';
        }

        $inventory->loadMissing(['product:id,name', 'site:id,name']);
        $name = $inventory->product?->name;
        $inventory->delete();

        self::announce($inventory, "{$name} retiré du stock.", $by);

        return null;
    }

    /**
     * Produit du catalogue de l'entreprise portant ce nom (même casse ou non), sinon créé : une hôtesse qui
     * « ajoute un nouveau produit » déjà au catalogue ne crée pas de doublon.
     */
    public static function findOrCreateProduct(Company $company, string $name, string $unit, ?float $price, User $by): Product
    {
        $name = trim($name);
        $existing = $company->products()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        return $existing ?? $company->products()->create([
            'name' => $name,
            'unit' => $unit,
            'price' => $price,
            'is_active' => true,
            'created_by' => $by->id,
        ]);
    }

    /**
     * Catalogue actif de l'entreprise, pour ajouter un produit existant à un magasin.
     *
     * @return Collection<int, array{id: int, name: string, unit: string|null, price: float}>
     */
    public static function catalogue(Company $company): Collection
    {
        return $company->products()->where('is_active', true)->orderBy('name')
            ->get(['id', 'name', 'unit', 'price'])
            ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'price' => (float) $p->price]);
    }

    /**
     * Rapports du jour encore en brouillon sur ce site (hôtesses en service ou pas encore soumis).
     *
     * @return Collection<int, DailyReport>
     */
    public static function openReports(int $siteId): Collection
    {
        return DailyReport::where('site_id', $siteId)
            ->where('status', 'draft')
            ->whereDate('report_date', today())
            ->get(['id', 'site_id', 'user_id']);
    }

    /**
     * Ventes du jour connues du serveur et pas encore déduites du stock (brouillons), par ligne de stock.
     * Un produit absent du résultat ne figure dans aucun rapport ouvert.
     *
     * @param  array<int, int>  $siteIds
     * @return array<int, int>
     */
    public static function unsentUnits(array $siteIds): array
    {
        return DailyReportLine::query()
            ->whereNotNull('site_product_id')
            ->whereHas('report', fn ($q) => $q->whereIn('site_id', $siteIds)->where('status', 'draft')->whereDate('report_date', today()))
            ->selectRaw('site_product_id, SUM(units_sold) as total')
            ->groupBy('site_product_id')
            ->pluck('total', 'site_product_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Les hôtesses du site (sauf l'auteur) voient le changement aussitôt ; quand c'est une hôtesse ou un
     * commercial qui modifie, les responsables du site sont prévenus aussi.
     */
    private static function announce(SiteProduct $inventory, string $text, User $by): void
    {
        $inventory->loadMissing('site:id,uuid,name');

        $hostesses = User::where('role', Role::FieldAgent)
            ->where('status', AccountStatus::Active)
            ->whereKeyNot($by->id)
            ->whereHas('affectations', fn ($a) => $a->current()->where('site_id', $inventory->site_id))
            ->get();
        if ($hostesses->isNotEmpty()) {
            Notify::send($hostesses, LiveNotification::stockUpdated($inventory, $text, $by));
        }

        if ($by->hasRole(Role::FieldAgent, Role::Commercial)) {
            $managers = Notify::siteManagers($inventory->company_id, [$inventory->site_id])->reject(fn (User $u) => $u->is($by));
            if ($managers->isNotEmpty()) {
                Notify::send($managers, LiveNotification::stockUpdated($inventory, $text, $by, forManagers: true));
            }
        }
    }
}
