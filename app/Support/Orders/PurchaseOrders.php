<?php

namespace App\Support\Orders;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderPhoto;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Notifications\PurchaseOrderSent;
use App\Support\Notifications\Notify;
use App\Support\Stock\StockLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bons de commande : quantités proposées, demande à l'hôtesse, envoi (par elle ou automatique), livraison.
 */
class PurchaseOrders
{
    /** Ventes prises en compte pour proposer une quantité. */
    private const HISTORY_DAYS = 28;

    /** Jours de vente à couvrir : une semaine de livraison, plus une semaine de marge. */
    private const COVER_DAYS = 14;

    /** Après l'annulation d'un bon, jours sans nouvelle demande pour ses produits. */
    private const CANCELLED_PAUSE_DAYS = 3;

    /**
     * Quantité à commander : de quoi couvrir deux semaines de vente, et au moins deux fois le seuil
     * d'alerte, moins le stock en place.
     */
    public static function suggest(SiteProduct $stock): int
    {
        $sold = (int) DB::table('daily_report_lines as l')
            ->join('daily_reports as r', 'r.id', '=', 'l.daily_report_id')
            ->where('l.site_product_id', $stock->id)
            ->where('r.status', 'submitted')
            ->whereDate('r.report_date', '>', today()->subDays(self::HISTORY_DAYS))
            ->sum('l.units_sold');

        $target = max((int) ceil($sold / self::HISTORY_DAYS * self::COVER_DAYS), 2 * $stock->alert_threshold);

        return max(0, $target - $stock->current_stock);
    }

    /**
     * Produits sous leur seuil qui ne sont dans aucun bon en cours : ajoutés au bon à remplir du site
     * (créé au besoin). Renvoie le bon s'il a été créé ou complété.
     */
    public static function request(Company $company, Site $site, CarbonImmutable $autoSendAt): ?PurchaseOrder
    {
        return DB::transaction(function () use ($company, $site, $autoSendAt) {
            // Un seul passage à la fois par site : jamais deux bons à remplir
            Site::whereKey($site->id)->lockForUpdate()->first();

            $covered = DB::table('purchase_order_lines as l')
                ->join('purchase_orders as o', 'o.id', '=', 'l.purchase_order_id')
                ->where('o.site_id', $site->id)
                // En cours, ou annulé il y a peu par le responsable : on ne redemande pas tout de suite
                ->where(fn ($q) => $q
                    ->whereIn('o.status', [PurchaseOrder::PENDING, PurchaseOrder::SENT])
                    ->orWhere(fn ($q) => $q->where('o.status', PurchaseOrder::CANCELLED)->where('o.closed_at', '>', now()->subDays(self::CANCELLED_PAUSE_DAYS))))
                // Bon papier : seuls les produits qui manquaient ce jour-là sont considérés comme commandés
                ->where(fn ($q) => $q->where('o.is_paper', false)->orWhere('l.suggested', '>', 0))
                ->whereNotNull('l.site_product_id')
                ->pluck('l.site_product_id');

            $low = SiteProduct::where('company_id', $company->id)
                ->where('site_id', $site->id)
                ->whereColumn('current_stock', '<=', 'alert_threshold')
                ->whereNotIn('id', $covered)
                ->whereHas('product', fn ($q) => $q->where('is_active', true))
                ->with('product')
                ->get()
                ->filter(fn (SiteProduct $s) => self::suggest($s) > 0);

            if ($low->isEmpty()) {
                return null;
            }

            $order = PurchaseOrder::firstOrCreate(
                ['company_id' => $company->id, 'site_id' => $site->id, 'status' => PurchaseOrder::PENDING],
                ['auto_send_at' => $autoSendAt],
            );

            foreach ($low as $stock) {
                self::addLine($order, $stock, self::suggest($stock), 0);
            }

            return $order;
        });
    }

    /**
     * Envoi par l'hôtesse : ses quantités par produit du site (0 = pas commandé).
     *
     * @param  array<int, int>  $quantities  par identifiant de SiteProduct
     */
    public static function submit(User $hostess, Site $site, array $quantities, ?string $notes): ?PurchaseOrder
    {
        $quantities = array_filter($quantities, fn (int $q) => $q > 0);

        return DB::transaction(function () use ($hostess, $site, $quantities, $notes) {
            Site::whereKey($site->id)->lockForUpdate()->first();

            $stocks = SiteProduct::where('company_id', $hostess->company_id)
                ->where('site_id', $site->id)
                ->whereIn('id', array_keys($quantities))
                ->whereHas('product', fn ($q) => $q->where('is_active', true))
                ->with('product')
                ->get();

            if ($stocks->isEmpty()) {
                return null;
            }

            $order = PurchaseOrder::firstOrCreate(
                ['company_id' => $hostess->company_id, 'site_id' => $site->id, 'status' => PurchaseOrder::PENDING],
            );

            foreach ($stocks as $stock) {
                self::addLine($order, $stock, self::suggest($stock), $quantities[$stock->id]);
            }

            // Un produit demandé que l'hôtesse laisse à 0 reste sur le bon, à 0 : le gérant le voit
            return self::send($order, $hostess, $notes);
        });
    }

    /**
     * Bon papier photographié : envoyé sans quantités (elles sont sur la photo). Tous les produits du
     * site y figurent, pour saisir les quantités reçues à la livraison.
     *
     * @param  list<UploadedFile>  $photos
     */
    public static function submitPaper(User $hostess, Site $site, array $photos, ?string $notes): PurchaseOrder
    {
        return DB::transaction(function () use ($hostess, $site, $photos, $notes) {
            Site::whereKey($site->id)->lockForUpdate()->first();

            $order = PurchaseOrder::firstOrCreate(
                ['company_id' => $hostess->company_id, 'site_id' => $site->id, 'status' => PurchaseOrder::PENDING],
            );
            $order->update(['is_paper' => true]);

            SiteProduct::where('company_id', $hostess->company_id)
                ->where('site_id', $site->id)
                ->whereHas('product', fn ($q) => $q->where('is_active', true))
                ->with('product')
                ->get()
                ->each(fn (SiteProduct $s) => self::addLine($order, $s, $s->current_stock <= $s->alert_threshold ? self::suggest($s) : 0, 0));

            self::storePhotos($order, $hostess, $photos);

            return self::send($order, $hostess, $notes);
        });
    }

    /**
     * Photo ajoutée à un bon déjà envoyé (la copie papier remise au magasin) : les responsables la reçoivent.
     *
     * @param  list<UploadedFile>  $photos
     */
    public static function addPhotos(PurchaseOrder $order, User $hostess, array $photos): void
    {
        DB::transaction(function () use ($order, $hostess, $photos) {
            PurchaseOrder::whereKey($order->id)->lockForUpdate()->first();

            if ($order->photos()->count() + count($photos) > PurchaseOrderPhoto::MAX) {
                throw ValidationException::withMessages(['photos' => 'Ce bon a déjà '.PurchaseOrderPhoto::MAX.' photos au maximum.']);
            }

            self::storePhotos($order, $hostess, $photos);
            Notify::send(Notify::siteManagers($order->company_id, [$order->site_id]), LiveNotification::purchaseOrderPhoto($order, $hostess));
        });
    }

    /** @param  list<UploadedFile>  $photos */
    private static function storePhotos(PurchaseOrder $order, User $hostess, array $photos): void
    {
        foreach ($photos as $photo) {
            $order->photos()->create([
                'user_id' => $hostess->id,
                'path' => $photo->store("order-photos/{$order->company_id}/{$order->id}", 'local'),
                'size' => $photo->getSize(),
            ]);
        }
    }

    /** Demande d'un commercial après son inventaire : le bon part aussitôt en son nom, avec les quantités proposées. */
    public static function requestNow(Company $company, Site $site, User $by): ?PurchaseOrder
    {
        $order = self::request($company, $site, CarbonImmutable::now())
            ?? PurchaseOrder::where('company_id', $company->id)->where('site_id', $site->id)->where('status', PurchaseOrder::PENDING)->first();

        return $order ? self::sendAutomatically($order, $by, 'Demandé après l’inventaire.') : null;
    }

    /** Sans réponse de l'hôtesse : le bon part avec les quantités proposées. Null si plus rien ne manque. */
    public static function sendAutomatically(PurchaseOrder $order, ?User $by = null, ?string $notes = null): ?PurchaseOrder
    {
        return DB::transaction(function () use ($order, $by, $notes) {
            $locked = PurchaseOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== PurchaseOrder::PENDING) {
                return null;
            }

            // Le stock a pu bouger depuis la demande : quantités recalculées, produits réassortis retirés
            foreach ($locked->lines()->with('siteProduct.product')->get() as $line) {
                $stock = $line->siteProduct;
                if (! $stock?->product || $stock->current_stock > $stock->alert_threshold) {
                    $line->delete();

                    continue;
                }
                $suggested = self::suggest($stock);
                $line->update(['stock' => $stock->current_stock, 'suggested' => $suggested, 'quantity' => $suggested]);
            }

            if ($locked->lines()->where('quantity', '>', 0)->doesntExist()) {
                $locked->delete();

                return null;
            }

            return self::send($locked, $by, $notes);
        });
    }

    /**
     * Livraison : les quantités reçues s'ajoutent au stock du site, comme un réassort.
     *
     * @param  array<int, int>  $delivered  par identifiant de ligne
     */
    public static function deliver(PurchaseOrder $order, User $by, array $delivered): bool
    {
        return DB::transaction(function () use ($order, $by, $delivered) {
            $locked = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== PurchaseOrder::SENT) {
                return false;
            }

            foreach ($locked->lines as $line) {
                $quantity = max(0, (int) ($delivered[$line->id] ?? 0));
                $line->update(['delivered' => $quantity]);

                if ($quantity > 0 && $line->site_product_id) {
                    StockLedger::move($line->site_product_id, $quantity, StockMovement::RESTOCK, $by, notes: "Bon de commande {$locked->number}");
                }
            }

            $locked->update(['status' => PurchaseOrder::DELIVERED, 'closed_at' => now(), 'closed_by' => $by->id]);

            return true;
        });
    }

    /**
     * Hôtesses actives affectées aujourd'hui à ce site.
     *
     * @return Collection<int, User>
     */
    public static function hostesses(int $siteId): Collection
    {
        return User::where('role', Role::FieldAgent)
            ->where('status', AccountStatus::Active)
            ->whereHas('affectations', fn ($a) => $a->current()->where('site_id', $siteId))
            ->get();
    }

    private static function addLine(PurchaseOrder $order, SiteProduct $stock, int $suggested, int $quantity): void
    {
        $order->lines()->updateOrCreate(['site_product_id' => $stock->id], [
            'product_name' => $stock->product->name,
            'unit' => $stock->product->unit,
            'unit_price' => $stock->product->price ?? 0,
            'stock' => $stock->current_stock,
            'suggested' => $suggested,
            'quantity' => $quantity,
        ]);
    }

    private static function send(PurchaseOrder $order, ?User $hostess, ?string $notes): PurchaseOrder
    {
        $today = CarbonImmutable::now($order->company->timezone ?: config('app.timezone'));

        $order->update([
            'user_id' => $hostess?->id,
            'is_automatic' => $hostess === null,
            'number' => self::nextNumber($order->company_id, $today->year),
            'status' => PurchaseOrder::SENT,
            'sent_at' => now(),
            'due_on' => $today->addDays(PurchaseOrder::DELIVERY_DAYS)->toDateString(),
            'notes' => $notes,
        ]);

        Notify::send(Notify::siteManagers($order->company_id, [$order->site_id]), new PurchaseOrderSent($order));

        return $order;
    }

    /** BC-2026-0001 : suite par entreprise et par année. */
    private static function nextNumber(int $companyId, int $year): string
    {
        // Verrou sur l'entreprise : deux envois au même instant n'ont pas le même numéro
        Company::whereKey($companyId)->lockForUpdate()->first();
        $last = PurchaseOrder::where('company_id', $companyId)->where('number', 'like', "BC-{$year}-%")->max('number');

        return sprintf('BC-%d-%04d', $year, $last ? ((int) substr($last, -4)) + 1 : 1);
    }
}
