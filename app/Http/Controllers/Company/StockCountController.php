<?php

namespace App\Http\Controllers\Company;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\StockCount;
use App\Models\StockCountLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/** Inventaires des commerciaux : écarts par magasin et par produit. Superviseur : ses points de vente. */
class StockCountController extends Controller
{
    private const DEFAULT_DAYS = 30;

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d'],
            'site' => ['nullable', 'integer'],
            'commercial' => ['nullable', 'integer'],
            'produit' => ['nullable', 'string', 'max:255'],
        ]);
        $viewer = $request->user();
        $company = $viewer->company;
        $siteIds = $viewer->managedSiteIds();
        $from = Carbon::parse($filters['du'] ?? today()->subDays(self::DEFAULT_DAYS))->startOfDay();
        $to = Carbon::parse($filters['au'] ?? today())->endOfDay();
        $product = $filters['produit'] ?? null;

        $scope = fn (Builder $q) => $q->where('stock_counts.company_id', $company->id)
            ->when($siteIds !== null, fn (Builder $q) => $q->whereIn('stock_counts.site_id', $siteIds))
            ->whereBetween('counted_at', [$from, $to])
            ->when($filters['site'] ?? null, fn (Builder $q, $id) => $q->where('stock_counts.site_id', $id))
            ->when($filters['commercial'] ?? null, fn (Builder $q, $id) => $q->where('stock_counts.user_id', $id));
        $lines = fn () => StockCountLine::query()->whereHas('stockCount', $scope);

        $stats = $lines()->toBase()->selectRaw('COUNT(*) as total, SUM(CASE WHEN gap < 0 THEN -gap ELSE 0 END) as missing, SUM(CASE WHEN gap < 0 THEN -gap * unit_price ELSE 0 END) as missing_value, SUM(CASE WHEN gap <> 0 THEN 1 ELSE 0 END) as gaps')->first();
        $byProduct = $lines()->toBase()
            ->selectRaw('product_name, COUNT(*) as total, SUM(gap) as gap, SUM(gap * unit_price) as amount')
            ->groupBy('product_name')->orderBy('gap')->orderBy('product_name')->limit(100)->get();

        $counts = StockCount::query()->tap($scope)
            ->when($product, fn (Builder $q) => $q->whereHas('lines', fn ($l) => $l->where('product_name', $product)))
            ->with(['site:id,uuid,name', 'counter:id,name', 'lines' => fn ($q) => $q->orderBy('product_name')])
            ->latest('counted_at')->latest('id')
            ->paginate(15)->withQueryString()
            ->through(fn (StockCount $c) => [
                'uuid' => $c->uuid,
                'site' => $c->site?->name,
                'commercial' => $c->counter?->name,
                'date' => $c->counted_at->format('d/m/Y H:i'),
                'lines' => $c->lines->when($product, fn ($l) => $l->where('product_name', $product))->map(fn (StockCountLine $l) => [
                    'id' => $l->id,
                    'product' => $l->product_name,
                    'unit' => $l->unit,
                    'expected' => $l->expected(),
                    'counted' => $l->counted,
                    'gap' => $l->gap,
                    'applied' => $l->applied,
                    'alarming' => $l->isAlarming(),
                ])->values(),
            ]);

        return Inertia::render('controls/inventories', [
            'counts' => $counts,
            'filters' => [
                'du' => $from->toDateString(), 'au' => $to->toDateString(),
                'site' => isset($filters['site']) ? (int) $filters['site'] : null,
                'commercial' => isset($filters['commercial']) ? (int) $filters['commercial'] : null,
                'produit' => $product,
            ],
            'summary' => [
                'counts' => StockCount::query()->tap($scope)->count(),
                'lines' => (int) $stats->total,
                'gaps' => (int) $stats->gaps,
                'missing' => (int) $stats->missing,
                'missing_value' => (float) $stats->missing_value,
            ],
            // Les plus gros manques d'abord
            'by_product' => $byProduct->map(fn ($r) => [
                'name' => $r->product_name, 'total' => (int) $r->total, 'gap' => (int) $r->gap, 'amount' => (float) $r->amount,
            ])->values(),
            'options' => [
                'sites' => $company->sites()->when($siteIds !== null, fn ($q) => $q->whereIn('id', $siteIds))->orderBy('name')->get(['id', 'name']),
                'commercials' => $company->users()->where('role', Role::Commercial)->orderBy('name')->get(['id', 'name']),
            ],
        ]);
    }
}
