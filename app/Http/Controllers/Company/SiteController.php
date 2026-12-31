<?php

namespace App\Http\Controllers\Company;

use App\Enums\AffectationStatus;
use App\Enums\Role;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Http\Controllers\Company\Concerns\PaginatesLists;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Plans\PlanUsage;
use App\Support\Stock\SiteInventory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class SiteController extends Controller
{
    use PaginatesLists;

    /** Cartes par page : divisible par 2, 3 et 4, la grille tombe juste quel que soit l'écran. */
    private const PER_PAGE = 36;

    public function index(Request $request): Response|RedirectResponse
    {
        $company = $request->user()->company;
        $siteIds = $request->user()->managedSiteIds();
        $search = $this->searchTerm($request);

        // Même périmètre pour la liste et pour les compteurs (superviseur : ses sites seulement)
        $scoped = fn () => $company->sites()
            ->when($siteIds !== null, fn ($q) => $q->whereIn('id', $siteIds));

        $sites = $scoped()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('city', "%{$search}%")
                ->orWhereLike('region', "%{$search}%")
                ->orWhereLike('code', "%{$search}%")))
            ->withCount(['affectations' => fn ($q) => $q->where('status', 'active')])
            ->orderBy('name')
            // Ordre stable d'une page à l'autre (deux magasins du même nom dans deux villes)
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Site $site) => [
                'id' => $site->id,
                'uuid' => $site->uuid,
                'name' => $site->name,
                'code' => $site->code,
                'type' => $site->type->value,
                'type_label' => $site->type->label(),
                'city' => $site->city,
                'region' => $site->region,
                'status' => $site->status->value,
                'status_label' => $site->status->label(),
                'active_affectations_count' => $site->affectations_count,
                'last_visit_at' => $site->last_visit_at?->diffForHumans(),
                'has_coordinates' => $site->hasCoordinates(),
            ]);

        if ($redirect = $this->beyondLastPage($sites)) {
            return $redirect;
        }

        return Inertia::render('sites/index', [
            'sites' => $sites,
            'filters' => ['q' => $search],
            // Compteurs du haut de page sur tous les sites visibles, pas seulement la page affichée
            'stats' => [
                'total' => $scoped()->count(),
                'active' => $scoped()->where('status', SiteStatus::Active)->count(),
                'with_hostess' => $scoped()->whereHas('affectations', fn ($q) => $q->where('status', 'active'))->count(),
                'visited' => $scoped()->whereNotNull('last_visit_at')->count(),
            ],
            // Options du modal « Nouveau site » (même source que create()).
            'types' => collect(SiteType::cases())->map(fn ($t) => [
                'value' => $t->value,
                'label' => $t->label(),
            ]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('sites/create', [
            'types' => collect(SiteType::cases())->map(fn ($t) => [
                'value' => $t->value,
                'label' => $t->label(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:30'],
            'type' => ['required', 'string', 'in:'.implode(',', array_column(SiteType::cases(), 'value'))],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['required', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:25'],
            'opening_time' => ['nullable', 'date_format:H:i'],
            'closing_time' => ['nullable', 'date_format:H:i', 'after:opening_time'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $company = $request->user()->company;

        // Validate unique code within the company
        if ($message = PlanUsage::exceeded($company, 'sites')) {
            return back()->withErrors(['name' => $message])->withInput();
        }

        if (! empty($validated['code'])) {
            $exists = $company->sites()->where('code', $validated['code'])->exists();
            if ($exists) {
                return back()->withErrors(['code' => 'Ce code est déjà utilisé par un autre site.'])->withInput();
            }
        }

        $site = $company->sites()->create([
            ...$validated,
            'created_by' => $request->user()->id,
        ]);

        // Un superviseur ne voit que ses sites : celui qu'il crée lui est affecté
        if ($request->user()->hasRole(Role::Supervisor)) {
            $company->affectations()->create([
                'site_id' => $site->id,
                'user_id' => $request->user()->id,
                'assigned_by' => $request->user()->id,
                'starts_on' => today()->toDateString(),
                'status' => AffectationStatus::Active,
            ]);
        }

        return redirect()->route('sites.index')
            ->with('success', 'Site créé avec succès.');
    }

    public function show(Request $request, Site $site): Response
    {
        $this->authorizeCompany($request, $site);

        // Un nom de membre n'est un lien que vers une fiche que l'utilisateur peut ouvrir
        $canOpen = User::profileOpener($request->user());
        // Le superviseur ne déplace ni ne retire que des hôtesses (pas un collègue superviseur du site)
        $supervisor = $request->user()->hasRole(Role::Supervisor);

        // ── Affectations actives ──────────────────────────────────────────────
        $affectations = $site->affectations()
            ->with('agent:id,uuid,company_id,name,phone,role')
            ->where('status', 'active')
            ->orderBy('starts_on')
            ->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'uuid' => $a->uuid,
                'agent_id' => $a->user_id,
                'agent_uuid' => $a->agent->uuid,
                'agent_name' => $a->agent->name,
                'agent_phone' => $a->agent->phone,
                'agent_can_open' => $canOpen($a->agent),
                'can_edit' => ! $supervisor || $a->agent->hasRole(Role::FieldAgent),
                'starts_on' => $a->starts_on->format('d/m/Y'),
                'ends_on' => $a->ends_on?->format('d/m/Y'),
                'slot_start' => $a->slot_start,
                'slot_end' => $a->slot_end,
                'is_current' => $a->isCurrentlyActive(),
            ]);

        // ── Visites récentes (10) ─────────────────────────────────────────────
        $recentVisits = $site->visits()
            ->with('agent:id,uuid,name')
            ->latest('checked_in_at')
            ->limit(10)
            ->get()
            ->map(fn ($v) => [
                'id' => $v->id,
                'uuid' => $v->uuid,
                'agent_id' => $v->user_id,
                'agent_uuid' => $v->agent->uuid,
                'agent_name' => $v->agent->name,
                'checked_in_at' => $v->checked_in_at->format('d/m/Y H:i'),
                'checked_out_at' => $v->checked_out_at?->format('H:i'),
                'duration_minutes' => $v->duration_minutes,
                'status' => $v->status->value,
                'status_label' => $v->status->label(),
            ]);

        // ── Stats globales ────────────────────────────────────────────────────
        $totalVisits = $site->visits()->count();
        $visitsThisMonth = $site->visits()->where('checked_in_at', '>=', now()->startOfMonth())->count();
        $avgDuration = (int) ($site->visits()->whereNotNull('duration_minutes')->avg('duration_minutes') ?? 0);
        $completedVisits = $site->visits()->where('status', 'completed')->count();

        // ── Stats ventes du site ──────────────────────────────────────────────
        $siteSalesBase = fn () => DB::table('daily_report_lines')
            ->join('daily_reports', 'daily_reports.id', '=', 'daily_report_lines.daily_report_id')
            ->where('daily_reports.site_id', $site->id)
            ->where('daily_reports.status', 'submitted');

        $revenueAllTime = (float) $siteSalesBase()->sum('daily_report_lines.revenue');
        $revenueThisMonth = (float) $siteSalesBase()->where('daily_reports.report_date', '>=', now()->startOfMonth()->toDateString())->sum('daily_report_lines.revenue');
        $unitsSoldThisMonth = (int) $siteSalesBase()->where('daily_reports.report_date', '>=', now()->startOfMonth()->toDateString())->sum('daily_report_lines.units_sold');
        $reportsSubmitted = DB::table('daily_reports')->where('site_id', $site->id)->where('status', 'submitted')->count();

        // ── Données graphique : 7 derniers jours ─────────────────────────────
        // Une seule lecture des pointages des 12 derniers mois, comptés par jour puis par mois
        // (au lieu de trois lectures, une par graphique)
        $checkins = $site->visits()
            ->where('checked_in_at', '>=', now()->subMonths(11)->startOfMonth())
            ->pluck('checked_in_at')
            ->map(fn ($at) => Carbon::parse($at));
        $dayRows = $checkins->countBy(fn (Carbon $at) => $at->format('Y-m-d'));
        $weekRows = $dayRows;

        $weekData = collect(range(6, 0))->map(function ($daysAgo) use ($weekRows) {
            $date = now()->subDays($daysAgo)->format('Y-m-d');

            return [
                'label' => now()->subDays($daysAgo)->locale('fr')->isoFormat('ddd D'),
                'count' => (int) ($weekRows[$date] ?? 0),
            ];
        })->values()->all();

        // ── Données graphique : 30 derniers jours ────────────────────────────
        $monthRows = $dayRows;

        $monthData = collect(range(29, 0))->map(function ($daysAgo) use ($monthRows) {
            $date = now()->subDays($daysAgo)->format('Y-m-d');

            return [
                'label' => now()->subDays($daysAgo)->format('d/m'),
                'count' => (int) ($monthRows[$date] ?? 0),
            ];
        })->values()->all();

        // ── Données graphique : 12 derniers mois ─────────────────────────────
        $yearRows = $checkins->countBy(fn (Carbon $at) => $at->format('Y-m'));

        $yearData = collect(range(11, 0))->map(function ($monthsAgo) use ($yearRows) {
            $month = now()->subMonths($monthsAgo)->format('Y-m');

            return [
                'label' => now()->subMonths($monthsAgo)->locale('fr')->isoFormat('MMM YY'),
                'count' => (int) ($yearRows[$month] ?? 0),
            ];
        })->values()->all();

        // ── Historique des hôtesses (toutes affectations) ────────────────────
        $allAffectations = $site->affectations()
            ->with('agent:id,uuid,company_id,name,phone,role')
            ->orderByDesc('starts_on')
            ->get();

        // Pointages par hôtesse sur ce site : un seul comptage groupé (au lieu d'une requête par hôtesse)
        $visitCounts = $site->visits()
            ->selectRaw('user_id, COUNT(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $hostessHistory = $allAffectations
            ->groupBy('user_id')
            ->map(function ($aff) use ($visitCounts, $canOpen) {
                $agent = $aff->first()->agent;
                $visitCount = (int) ($visitCounts[$agent->id] ?? 0);
                $firstDate = $aff->min(fn ($a) => $a->starts_on->toDateString());
                $lastDate = $aff->max(fn ($a) => $a->ends_on?->toDateString() ?? now()->toDateString());
                $isCurrent = $aff->contains(fn ($a) => $a->isCurrentlyActive());

                return [
                    'agent_id' => $agent->id,
                    'agent_uuid' => $agent->uuid,
                    'agent_name' => $agent->name,
                    'agent_phone' => $agent->phone,
                    'agent_can_open' => $canOpen($agent),
                    'role_label' => $agent->role?->label() ?? '',
                    'visit_count' => $visitCount,
                    'first_date' => Carbon::parse($firstDate)->format('d/m/Y'),
                    'last_date' => Carbon::parse($lastDate)->format('d/m/Y'),
                    'is_current' => $isCurrent,
                ];
            })
            ->values()
            ->all();

        // ── Photos publiques ──────────────────────────────────────────────────
        $photos = collect($site->photos ?? [])->map(fn ($p) => asset("storage/{$p}"))->all();

        // ── Inventaire du site ────────────────────────────────────────────────
        $unsent = SiteInventory::unsentUnits([$site->id]);
        $inventory = $site->siteProducts()
            ->with('product:id,name,sku,unit,price,image,is_active')
            ->orderBy('created_at')
            ->get()
            ->map(fn ($sp) => [
                'id' => $sp->id,
                'uuid' => $sp->uuid,
                'product_id' => $sp->product_id,
                'product_name' => $sp->product->name,
                'product_sku' => $sp->product->sku,
                'product_unit' => $sp->product->unit,
                'product_price' => $sp->product->price,
                'product_image_url' => $sp->product->image ? asset("storage/{$sp->product->image}") : null,
                'current_stock' => $sp->current_stock,
                'unsent_units' => $unsent[$sp->id] ?? null,
                'alert_threshold' => $sp->alert_threshold,
                'critical_threshold' => $sp->critical_threshold,
                'stock_status' => $sp->stockStatus(),
                'updated_at' => $sp->updated_at->diffForHumans(),
            ]);

        // ── Produits disponibles (pas encore dans l'inventaire de ce site) ──
        $assignedProductIds = $site->siteProducts()->pluck('product_id');
        $availableProducts = $request->user()->company->products()
            ->where('is_active', true)
            ->whereNotIn('id', $assignedProductIds)
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'unit'])
            ->map(fn ($p) => [
                'value' => $p->id,
                'label' => $p->sku ? "{$p->name} ({$p->sku})" : $p->name,
                'unit' => $p->unit,
            ]);

        // ── Personnel affectable ──────────────────────────────────────────────
        $availableStaff = $request->user()->company->users()
            ->whereIn('role', [Role::Supervisor->value, Role::Commercial->value, Role::FieldAgent->value])
            ->visibleTo($request->user())
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn ($u) => [
                'value' => $u->id,
                'label' => $u->name,
                'role_label' => $u->role->label(),
            ]);

        return Inertia::render('sites/show', [
            'site' => [
                'id' => $site->id,
                'uuid' => $site->uuid,
                'name' => $site->name,
                'code' => $site->code,
                'type' => $site->type->value,
                'type_label' => $site->type->label(),
                'address' => $site->address,
                'city' => $site->city,
                'region' => $site->region,
                'latitude' => $site->latitude,
                'longitude' => $site->longitude,
                'contact_name' => $site->contact_name,
                'contact_phone' => $site->contact_phone,
                'opening_time' => $site->opening_time,
                'closing_time' => $site->closing_time,
                'notes' => $site->notes,
                'status' => $site->status->value,
                'status_label' => $site->status->label(),
                'last_visit_at' => $site->last_visit_at?->diffForHumans(),
                'photos' => $photos,
                'photos_count' => count($photos),
            ],
            'stats' => [
                'total_visits' => $totalVisits,
                'visits_this_month' => $visitsThisMonth,
                'avg_duration' => $avgDuration,
                'completed_visits' => $completedVisits,
                'revenue_all_time' => $revenueAllTime,
                'revenue_this_month' => $revenueThisMonth,
                'units_sold_this_month' => $unitsSoldThisMonth,
                'reports_submitted' => $reportsSubmitted,
            ],
            'chart' => [
                'week' => $weekData,
                'month' => $monthData,
                'year' => $yearData,
            ],
            // Chiffres du site : ce mois face au mois dernier, meilleurs produits et hôtesses sur 30 jours
            'performance' => $this->performance($site, $canOpen),
            'affectations' => $affectations,
            'recent_visits' => $recentVisits,
            'hostess_history' => $hostessHistory,
            'available_staff' => $availableStaff,
            'inventory' => $inventory,
            // Journal des mouvements de stock du site (les plus récents)
            'stock_movements' => StockMovement::where('site_id', $site->id)
                ->with(['siteProduct.product:id,name', 'author:id,name', 'dailyReport:id,uuid'])
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn (StockMovement $m) => [
                    'id' => $m->id,
                    'date' => $m->created_at->format('d/m/Y H:i'),
                    'product_name' => $m->siteProduct?->product?->name,
                    'type' => $m->type,
                    'type_label' => StockMovement::LABELS[$m->type] ?? $m->type,
                    'quantity' => $m->quantity,
                    'stock_after' => $m->stock_after,
                    'author' => $m->author?->name,
                    'notes' => $m->notes,
                    'daily_report_id' => $m->daily_report_id,
                    'daily_report_uuid' => $m->dailyReport?->uuid,
                ]),
            'available_products' => $availableProducts,
            // Options du modal « Modifier »
            'types' => collect(SiteType::cases())->map(fn ($t) => [
                'value' => $t->value,
                'label' => $t->label(),
            ]),
            'statuses' => collect(SiteStatus::cases())->map(fn ($s) => [
                'value' => $s->value,
                'label' => $s->label(),
            ]),
        ]);
    }

    /** Fenêtre des classements « meilleurs produits » et « meilleures hôtesses ». */
    private const RANKING_DAYS = 30;

    /**
     * Chiffres de vente du site (rapports soumis, boutiques extérieures comprises) : ce mois-ci face au
     * même nombre de jours du mois dernier, et les classements des 30 derniers jours.
     *
     * @param  \Closure(User|null): bool  $canOpen
     * @return array<string, mixed>
     */
    private function performance(Site $site, \Closure $canOpen): array
    {
        $today = now()->startOfDay();
        $monthStart = $today->copy()->startOfMonth();
        // Comparaison juste : du 1er au même jour du mois dernier
        $lastStart = $monthStart->copy()->subMonthNoOverflow();
        $lastEnd = $lastStart->copy()->addDays($today->day - 1)->min($monthStart->copy()->subDay());
        $rankingStart = $today->copy()->subDays(self::RANKING_DAYS - 1);

        $lines = fn () => DB::table('daily_report_lines as l')
            ->join('daily_reports as r', 'r.id', '=', 'l.daily_report_id')
            ->where('r.site_id', $site->id)
            ->where('r.status', 'submitted');

        $period = function ($from, $to) use ($lines) {
            $row = $lines()
                ->whereDate('r.report_date', '>=', $from->toDateString())
                ->whereDate('r.report_date', '<=', $to->toDateString())
                ->selectRaw('COALESCE(SUM(l.revenue), 0) as revenue, COALESCE(SUM(l.units_sold), 0) as units, COUNT(DISTINCT r.id) as reports')
                ->selectRaw('COALESCE(SUM(CASE WHEN l.external_shop IS NOT NULL THEN l.revenue ELSE 0 END), 0) as external')
                ->first();

            return [
                'revenue' => (float) $row->revenue,
                'units' => (int) $row->units,
                'reports' => (int) $row->reports,
                'external_revenue' => (float) $row->external,
                'average_per_report' => $row->reports > 0 ? round($row->revenue / $row->reports) : 0.0,
            ];
        };

        $ranking = $lines()->whereDate('r.report_date', '>=', $rankingStart->toDateString());
        $rankingTotal = (float) (clone $ranking)->sum('l.revenue');

        $products = (clone $ranking)
            ->selectRaw('l.product_name as name, l.unit as unit, SUM(l.units_sold) as units, SUM(l.revenue) as revenue')
            ->groupBy('l.product_name', 'l.unit')
            // Expression et non l'alias : PostgreSQL (production) n'accepte pas d'alias dans HAVING
            ->havingRaw('SUM(l.units_sold) > 0')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get()
            ->map(fn ($p) => [
                'name' => $p->name,
                'unit' => $p->unit,
                'units' => (int) $p->units,
                'revenue' => (float) $p->revenue,
                'share' => $rankingTotal > 0 ? round($p->revenue / $rankingTotal * 100) : 0,
            ]);

        $hostesses = (clone $ranking)
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->selectRaw('u.id as id, u.uuid as uuid, u.name as name, SUM(l.revenue) as revenue, SUM(l.units_sold) as units, COUNT(DISTINCT r.id) as days')
            ->groupBy('u.id', 'u.uuid', 'u.name')
            ->orderByDesc('revenue')
            ->limit(5)
            ->get();
        $members = User::whereKey($hostesses->pluck('id'))->get()->keyBy('id');
        $hostesses = $hostesses->map(fn ($h) => [
            'id' => (int) $h->id,
            'uuid' => $h->uuid,
            'name' => $h->name,
            'revenue' => (float) $h->revenue,
            'units' => (int) $h->units,
            'days' => (int) $h->days,
            'can_open' => $canOpen($members->get((int) $h->id)),
        ]);

        return [
            'this_month' => $period($monthStart, $today),
            'last_month' => $period($lastStart, $lastEnd),
            'month_label' => $today->locale('fr')->isoFormat('MMMM'),
            'ranking_days' => self::RANKING_DAYS,
            'ranking_revenue' => $rankingTotal,
            'best_products' => $products,
            'best_hostesses' => $hostesses,
        ];
    }

    public function edit(Request $request, Site $site): Response
    {
        $this->authorizeCompany($request, $site);

        return Inertia::render('sites/edit', [
            'site' => [
                'id' => $site->id,
                'uuid' => $site->uuid,
                'name' => $site->name,
                'code' => $site->code,
                'type' => $site->type->value,
                'address' => $site->address,
                'city' => $site->city,
                'region' => $site->region,
                'latitude' => $site->latitude,
                'longitude' => $site->longitude,
                'contact_name' => $site->contact_name,
                'contact_phone' => $site->contact_phone,
                'opening_time' => $site->opening_time,
                'closing_time' => $site->closing_time,
                'notes' => $site->notes,
                'status' => $site->status->value,
            ],
            'types' => collect(SiteType::cases())->map(fn ($t) => [
                'value' => $t->value,
                'label' => $t->label(),
            ]),
            'statuses' => collect(SiteStatus::cases())->map(fn ($s) => [
                'value' => $s->value,
                'label' => $s->label(),
            ]),
        ]);
    }

    public function update(Request $request, Site $site): RedirectResponse
    {
        $this->authorizeCompany($request, $site);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:30'],
            'type' => ['required', 'string', 'in:'.implode(',', array_column(SiteType::cases(), 'value'))],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['required', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:25'],
            'opening_time' => ['nullable', 'date_format:H:i'],
            'closing_time' => ['nullable', 'date_format:H:i', 'after:opening_time'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'string', 'in:'.implode(',', array_column(SiteStatus::cases(), 'value'))],
        ]);

        if (! empty($validated['code']) && $validated['code'] !== $site->code) {
            $exists = $request->user()->company->sites()
                ->where('code', $validated['code'])
                ->where('id', '!=', $site->id)
                ->exists();

            if ($exists) {
                return back()->withErrors(['code' => 'Ce code est déjà utilisé par un autre site.'])->withInput();
            }
        }

        $site->update($validated);

        return redirect()->route('sites.show', $site)
            ->with('success', 'Site mis à jour.');
    }

    public function destroy(Request $request, Site $site): RedirectResponse
    {
        $this->authorizeCompany($request, $site);

        // Des hôtesses y travaillent encore : on exige le nom du site tapé à la main,
        // pour qu'un clic de trop ne laisse pas une équipe sans point de vente.
        $assigned = $site->affectations()->where('status', AffectationStatus::Active)->count();

        if ($assigned > 0 && ! self::sameName((string) $request->input('confirm_name'), $site->name)) {
            return back()->withErrors([
                'confirm_name' => "Tapez le nom du site « {$site->name} » pour confirmer la suppression.",
            ]);
        }

        // Plus personne ne doit pouvoir pointer sur un site supprimé
        $site->affectations()
            ->where('status', AffectationStatus::Active)
            ->update(['status' => AffectationStatus::Completed, 'ends_on' => now()->toDateString()]);

        $site->delete();

        return redirect()->route('sites.index')
            ->with('success', 'Site supprimé.');
    }

    /**
     * Compare deux noms sans tenir compte des majuscules, accents ni espaces en trop.
     */
    private static function sameName(string $typed, string $name): bool
    {
        $clean = fn (string $v) => Str::lower(Str::ascii(Str::squish($v)));

        return $typed !== '' && $clean($typed) === $clean($name);
    }

    /**
     * Nombre de visites du site depuis $from, regroupées selon $format (ex. 'Y-m-d').
     *
     * Le regroupement se fait en PHP plutôt qu'en SQL : les fonctions de date
     * (AT TIME ZONE, TO_CHAR…) diffèrent entre SQLite et PostgreSQL, alors que
     * ce calcul fonctionne à l'identique sur toutes les bases.
     *
     * @return Collection<string, int>
     */
    private function authorizeCompany(Request $request, Site $site): void
    {
        abort_if($site->company_id !== $request->user()->company_id, 403);
        abort_unless($request->user()->managesSite($site->id), 403);
    }
}
