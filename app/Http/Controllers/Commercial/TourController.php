<?php

namespace App\Http\Controllers\Commercial;

use App\Enums\AccountStatus;
use App\Enums\Module;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Affectation;
use App\Models\ControlVisit;
use App\Models\DailyReport;
use App\Models\HostessControl;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Espace du commercial : sa tournée (magasins de son portefeuille) et ses passages. */
class TourController extends Controller
{
    /** Tout ce qu'il faut pour travailler sans réseau tient dans cette page. */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $siteIds = $user->managedSiteIds() ?? [];
        $last = ControlVisit::where('user_id', $user->id)->whereIn('site_id', $siteIds)
            ->selectRaw('site_id, MAX(checked_in_at) as last_at')->groupBy('site_id')->toBase()->pluck('last_at', 'site_id');
        $hostesses = $this->hostesses($siteIds);
        $products = $user->company->hasModule(Module::Stocks) ? $this->products($siteIds) : collect();

        $sites = Site::whereIn('id', $siteIds)->orderBy('name')->get(['id', 'name', 'city', 'address'])
            ->map(function (Site $site) use ($last, $hostesses, $products) {
                $days = isset($last[$site->id]) ? (int) now()->parse($last[$site->id])->startOfDay()->diffInDays(today()) : null;

                return [
                    'id' => $site->id,
                    'name' => $site->name,
                    'city' => $site->city,
                    'address' => $site->address,
                    'days_since' => $days,
                    'overdue' => $days === null || $days > ControlVisit::OVERDUE_DAYS,
                    'hostesses' => $hostesses->get($site->id, collect())->values(),
                    'products' => $products->get($site->id, collect())->values(),
                ];
            })
            // Jamais vus, puis les plus anciens
            ->sortBy(fn (array $s) => $s['days_since'] === null ? -100000 : -$s['days_since'])->values();

        $current = ControlVisit::where('user_id', $user->id)->where('status', 'in_progress')
            ->whereDate('checked_in_at', today())->with(['controls:id,control_visit_id,hostess_id,presence,rating', 'stockCounts.lines:id,stock_count_id,site_product_id,gap'])->latest('id')->first();

        return Inertia::render('commercial/home', [
            'sites' => $sites,
            'current' => $current ? [
                'uuid' => $current->uuid,
                'site_id' => $current->site_id,
                'checked_in' => $current->checked_in_at->format('H:i'),
                'controls' => $current->controls->map->only(['hostess_id', 'presence', 'rating'])->values(),
                'inventory' => $this->inventory($current),
            ] : null,
            'today_count' => ControlVisit::where('user_id', $user->id)->whereDate('checked_in_at', today())->count(),
        ]);
    }

    public function history(Request $request): Response
    {
        $userId = $request->user()->id;
        $mine = ControlVisit::where('user_id', $userId);

        return Inertia::render('commercial/visites', [
            // Totaux de toutes les visites, pas seulement de la page affichée
            'totals' => [
                'visits' => (clone $mine)->count(),
                'completed' => (clone $mine)->where('status', 'completed')->count(),
                'off_site' => (clone $mine)->where('distance_m', '>', Visit::OFF_SITE_METERS)->count(),
                'sheets' => HostessControl::where('user_id', $userId)->count(),
                'average_rating' => ($avg = HostessControl::where('user_id', $userId)->avg('rating')) !== null ? round((float) $avg, 1) : null,
            ],
            'visits' => ControlVisit::where('user_id', $userId)
                ->with(['site:id,name,city', 'controls.hostess:id,name', 'stockCounts.lines:id,stock_count_id,site_product_id,gap'])
                ->latest('checked_in_at')->paginate(20)
                ->through(fn (ControlVisit $v) => [
                    'uuid' => $v->uuid,
                    'site' => $v->site?->name,
                    'city' => $v->site?->city,
                    'day' => $v->checked_in_at->format('d'),
                    'month' => ucfirst($v->checked_in_at->locale('fr')->isoFormat('MMM')),
                    'date' => $v->checked_in_at->format('d/m/Y'),
                    'from' => $v->checked_in_at->format('H:i'),
                    'to' => $v->checked_out_at?->format('H:i'),
                    'status' => $v->status,
                    'off_site' => $v->distance_m !== null && $v->distance_m > Visit::OFF_SITE_METERS,
                    'controls' => $v->controls->map(fn ($c) => [
                        'hostess' => $c->hostess?->name, 'presence' => $c->presence, 'rating' => $c->rating,
                    ])->values(),
                    'inventory' => $this->inventory($v),
                ]),
        ]);
    }

    /** @return array{products: int, gaps: int}|null */
    private function inventory(ControlVisit $visit): ?array
    {
        $lines = $visit->stockCounts->flatMap->lines;

        return $lines->isEmpty() ? null : [
            'products' => $lines->pluck('site_product_id')->unique()->count(),
            'gaps' => $lines->where('gap', '!=', 0)->pluck('site_product_id')->unique()->count(),
        ];
    }

    /**
     * Produits à compter. Le stock de l'application n'est pas envoyé : le commercial compte sans le connaître.
     * « sold » : ventes déjà saisies aujourd'hui dans un rapport pas encore envoyé.
     *
     * @param  array<int, int>  $siteIds
     * @return Collection<int, Collection<int, array{id: int, name: string, unit: string|null, sold: int}>>
     */
    private function products(array $siteIds): Collection
    {
        $sold = DB::table('daily_report_lines as l')->join('daily_reports as r', 'r.id', '=', 'l.daily_report_id')
            ->whereIn('r.site_id', $siteIds)->where('r.status', 'draft')->whereDate('r.report_date', today())
            ->groupBy('l.site_product_id')->selectRaw('l.site_product_id, SUM(l.units_sold) as sold')->pluck('sold', 'site_product_id');

        return SiteProduct::whereIn('site_id', $siteIds)
            ->whereHas('product', fn ($q) => $q->where('is_active', true))->with('product:id,name,unit')->get()
            ->groupBy('site_id')
            ->map(fn (Collection $group) => $group->map(fn (SiteProduct $s) => [
                'id' => $s->id,
                'name' => $s->product->name,
                'unit' => $s->product->unit,
                'sold' => (int) ($sold[$s->id] ?? 0),
            ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE));
    }

    /**
     * Hôtesses affectées aujourd'hui à ces magasins, avec leur heure de pointage.
     *
     * @param  array<int, int>  $siteIds
     * @return Collection<int, Collection<int, array{id: int, name: string, checked_in: string|null, report_sent: bool}>>
     */
    private function hostesses(array $siteIds): Collection
    {
        $affectations = Affectation::whereIn('site_id', $siteIds)->ongoing()
            ->whereHas('agent', fn ($q) => $q->where('role', Role::FieldAgent)->where('status', AccountStatus::Active))
            ->with('agent:id,name')->get(['id', 'site_id', 'user_id']);
        $arrivals = Visit::whereIn('site_id', $siteIds)->whereIn('user_id', $affectations->pluck('user_id'))
            ->whereDate('checked_in_at', today())->get(['user_id', 'site_id', 'checked_in_at'])
            ->keyBy(fn (Visit $v) => "{$v->site_id}:{$v->user_id}");

        $sent = DailyReport::whereIn('site_id', $siteIds)->whereDate('report_date', today())->where('status', 'submitted')
            ->get(['user_id', 'site_id'])->map(fn (DailyReport $r) => $r->user_id.':'.$r->site_id);

        return $affectations->unique(fn ($a) => "{$a->site_id}:{$a->user_id}")->groupBy('site_id')
            ->map(fn (Collection $group) => $group->map(fn (Affectation $a) => [
                'id' => $a->user_id,
                'name' => $a->agent->name,
                'checked_in' => $arrivals->get("{$a->site_id}:{$a->user_id}")?->checked_in_at->format('H:i'),
                'report_sent' => $sent->contains($a->user_id.':'.$a->site_id),
            ])->sortBy('name'));
    }
}
