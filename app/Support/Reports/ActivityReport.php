<?php

namespace App\Support\Reports;

use App\Enums\AffectationStatus;
use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Affectation;
use App\Models\Company;
use App\Models\ControlVisit;
use App\Models\DailyReport;
use App\Models\PurchaseOrder;
use App\Models\SalesTarget;
use App\Models\SiteProduct;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Visit;
use App\Models\WeeklyTarget;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Rapport d'activité d'une équipe sur une période, pour le gérant ou un superviseur : présence des
 * hôtesses (jours pointés, celles qui n'ont pas pointé), ventes et objectifs, puis les points à
 * suivre (rapports non envoyés, pointages très courts, journées non clôturées, stocks…).
 *
 * Les ventes viennent de SalesReport, comme la page « Ventes & objectifs » et ses exports : les
 * chiffres concordent.
 */
final class ActivityReport
{
    /** Pointage plus court que ceci : l'hôtesse a pointé pour envoyer son rapport, pas en arrivant. */
    public const SHORT_VISIT_MINUTES = 15;

    public readonly SalesReport $sales;

    /** @var array<int, int>|null */
    private readonly ?array $siteIds;

    public function __construct(
        public readonly Company $company,
        public readonly ActivityPeriod $period,
        public readonly User $viewer,
    ) {
        $this->siteIds = $viewer->managedSiteIds();
        $this->sales = $this->salesFor($period);
    }

    private function salesFor(ActivityPeriod $period): SalesReport
    {
        return new SalesReport($this->company, $period->from->startOfDay(), $period->to->endOfDay(), allowedSiteIds: $this->siteIds);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $hostesses = $this->hostesses();
        $ids = $hostesses->pluck('id');

        $visits = $this->visits(Role::FieldAgent);
        $reports = DailyReport::query()
            ->where('company_id', $this->company->id)
            ->whereIn('user_id', $ids)
            ->whereDate('report_date', '>=', $this->period->from->toDateString())
            ->whereDate('report_date', '<=', $this->period->to->toDateString())
            ->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds))
            ->with(['agent:id,name', 'site:id,name'])
            ->withSum('lines', 'revenue')
            ->orderBy('report_date')
            ->get();

        $totals = $this->sales->totals();
        $previous = $this->salesFor($this->period->previous())->totals();
        $rows = $this->hostessRows($hostesses, $visits, $reports);

        return [
            'totals' => $totals,
            'previous' => $previous,
            'team' => $hostesses->count(),
            'sold' => $rows->where('revenue', '>', 0)->count(),
            'hostesses' => $rows,
            'absent' => $rows->where('days', 0)->values(),
            'withTarget' => $rows->whereNotNull('target')->isNotEmpty(),
            'bySite' => $this->sales->bySite(),
            'byProduct' => $this->sales->byProduct(),
            'unsent' => $this->unsent($reports),
            'shortVisits' => $this->shortVisits($visits),
            'lateClosures' => $this->lateClosures($visits),
            'gps' => ['total' => $visits->count(), 'located' => $visits->whereNotNull('checkin_latitude')->count()],
            'restDays' => $reports->where('status', 'submitted')->where('on_rest_day', true)
                ->map(fn (DailyReport $r) => ['name' => $r->agent?->name, 'date' => $r->report_date, 'revenue' => (float) $r->lines_sum_revenue])->values(),
            'stockGaps' => $this->stockGaps(),
            'lowStock' => $this->lowStock(),
            'orders' => $this->orders(),
            'commercials' => $this->commercials(),
        ];
    }

    /**
     * Hôtesses de l'équipe sur la période : affectées à l'un des sites pendant la période, ou ayant
     * pointé ou envoyé un rapport. Celles sans affectation ni activité n'en font pas partie.
     *
     * @return Collection<int, User>
     */
    private function hostesses(): Collection
    {
        $from = $this->period->from->toDateString();
        $to = $this->period->to->toDateString();

        $assigned = Affectation::query()
            ->where('status', AffectationStatus::Active)
            ->whereDate('starts_on', '<=', $to)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds))
            ->select('user_id');

        $active = $this->visitQuery()->select('user_id');

        return User::query()
            ->where('company_id', $this->company->id)
            ->where('role', Role::FieldAgent)
            ->where(fn ($q) => $q->whereIn('id', $assigned)->orWhereIn('id', $active))
            ->orderBy('name')
            ->get(['id', 'name', 'status']);
    }

    /** Pointages de la période (sites visibles seulement). */
    /** @return Builder<Visit> */
    private function visitQuery(): Builder
    {
        return Visit::query()
            ->where('company_id', $this->company->id)
            ->whereBetween('checked_in_at', [$this->period->startsAt(), $this->period->endsAt()])
            ->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds));
    }

    /**
     * @return Collection<int, Visit>
     */
    private function visits(Role $role): Collection
    {
        return $this->visitQuery()
            ->whereHas('agent', fn ($q) => $q->where('role', $role))
            ->with(['agent:id,name', 'site:id,name'])
            ->orderBy('checked_in_at')
            ->get();
    }

    /**
     * Une ligne par hôtesse : magasins, jours pointés, ventes, objectif.
     *
     * @param  Collection<int, User>  $hostesses
     * @param  Collection<int, Visit>  $visits
     * @param  Collection<int, DailyReport>  $reports
     * @return Collection<int, array<string, mixed>>
     */
    private function hostessRows(Collection $hostesses, Collection $visits, Collection $reports): Collection
    {
        $ids = $hostesses->pluck('id');
        $sales = $this->sales->query()->whereIn('r.user_id', $ids)->groupBy('r.user_id')
            ->selectRaw('r.user_id, SUM(l.revenue) as revenue, SUM(l.units_sold) as units')
            ->get()->keyBy('user_id');
        $targets = $this->targets($ids);
        $sites = $this->sitesOf($ids);
        $lastVisit = Visit::whereIn('user_id', $ids)->groupBy('user_id')->selectRaw('user_id, MAX(checked_in_at) as last')->pluck('last', 'user_id');
        $tz = $this->period->timezone;

        return $hostesses->map(function (User $h) use ($visits, $reports, $sales, $targets, $sites, $lastVisit, $tz) {
            $mine = $visits->where('user_id', $h->id);
            $revenue = (float) ($sales[$h->id]->revenue ?? 0);
            $target = $targets[$h->id] ?? null;
            $last = $lastVisit[$h->id] ?? null;

            return [
                'name' => $h->name,
                'sites' => $sites[$h->id] ?? '',
                'days' => $mine->map(fn (Visit $v) => $v->checked_in_at->setTimezone($tz)->toDateString())->unique()->count(),
                'revenue' => $revenue,
                'units' => (int) ($sales[$h->id]->units ?? 0),
                'reports' => $reports->where('user_id', $h->id)->where('status', 'submitted')->count(),
                'target' => $target,
                'progress' => $target ? (int) round($revenue / $target * 100) : null,
                'last_visit' => $last ? CarbonImmutable::parse($last, 'UTC')->setTimezone($tz) : null,
            ];
        })->sortByDesc(fn (array $r) => [$r['revenue'], $r['days']])->values();
    }

    /**
     * Objectif de chaque hôtesse pour la période : celui de la semaine, ou celui du mois. Pas
     * d'objectif pour des dates libres : il ne correspondrait à aucune période d'objectif.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, int>
     */
    private function targets(Collection $ids): array
    {
        return match ($this->period->kind) {
            'week' => WeeklyTarget::effective($ids, $this->period->targetWeek())->map(fn (WeeklyTarget $t) => $t->amount)->all(),
            'month' => SalesTarget::latestFor($this->company->id, $this->period->from)
                ->filter(fn (SalesTarget $t) => $t->site_id === null && $t->user_id !== null && $ids->contains($t->user_id) && $t->amount > 0)
                ->mapWithKeys(fn (SalesTarget $t) => [$t->user_id => $t->amount])->all(),
            default => [],
        };
    }

    /**
     * Magasins de chaque hôtesse sur la période (affectations, sinon ceux où elle a pointé).
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, string>
     */
    private function sitesOf(Collection $ids): array
    {
        $from = $this->period->from->toDateString();
        $to = $this->period->to->toDateString();

        $assigned = Affectation::query()
            ->whereIn('user_id', $ids)
            ->where('status', AffectationStatus::Active)
            ->whereDate('starts_on', '<=', $to)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds))
            ->with('site:id,name')
            ->get()
            ->map(fn (Affectation $a) => ['user_id' => $a->user_id, 'name' => $a->site?->name]);

        $visited = $this->visitQuery()->whereIn('user_id', $ids)->with('site:id,name')->get(['id', 'user_id', 'site_id'])
            ->map(fn (Visit $v) => ['user_id' => $v->user_id, 'name' => $v->site?->name]);

        return $assigned->concat($visited)->filter(fn ($r) => $r['name'])->groupBy('user_id')
            ->map(fn (Collection $rows) => $rows->pluck('name')->unique()->sort()->implode(', '))
            ->all();
    }

    /**
     * Rapports restés en brouillon : leurs ventes ne sont pas comptées.
     *
     * @param  Collection<int, DailyReport>  $reports
     * @return Collection<int, array{name: string|null, site: string|null, date: CarbonImmutable, today: bool}>
     */
    private function unsent(Collection $reports): Collection
    {
        $today = CarbonImmutable::now($this->period->timezone)->toDateString();

        return $reports->where('status', 'draft')->map(fn (DailyReport $r) => [
            'name' => $r->agent?->name,
            'site' => $r->site?->name,
            'date' => CarbonImmutable::parse($r->report_date->toDateString()),
            'today' => $r->report_date->toDateString() === $today,
        ])->values();
    }

    /**
     * @param  Collection<int, Visit>  $visits
     * @return Collection<int, array{name: string|null, at: CarbonImmutable, minutes: int}>
     */
    private function shortVisits(Collection $visits): Collection
    {
        $tz = $this->period->timezone;

        return $visits->filter(fn (Visit $v) => $v->checked_out_at !== null
            && $v->checked_in_at->diffInMinutes($v->checked_out_at) < self::SHORT_VISIT_MINUTES)
            ->map(fn (Visit $v) => [
                'name' => $v->agent?->name,
                'at' => CarbonImmutable::instance($v->checked_in_at)->setTimezone($tz),
                'minutes' => (int) $v->checked_in_at->diffInMinutes($v->checked_out_at),
            ])->values();
    }

    /**
     * Journées clôturées un autre jour que celui du pointage, ou jamais clôturées (hors aujourd'hui).
     *
     * @param  Collection<int, Visit>  $visits
     * @return Collection<int, array{name: string|null, at: CarbonImmutable, closed: CarbonImmutable|null}>
     */
    private function lateClosures(Collection $visits): Collection
    {
        $tz = $this->period->timezone;
        $today = CarbonImmutable::now($tz)->toDateString();

        return $visits->map(fn (Visit $v) => [
            'name' => $v->agent?->name,
            'at' => CarbonImmutable::instance($v->checked_in_at)->setTimezone($tz),
            'closed' => $v->checked_out_at ? CarbonImmutable::instance($v->checked_out_at)->setTimezone($tz) : null,
            'open' => $v->status === VisitStatus::InProgress,
        ])->filter(fn (array $v) => $v['closed']
            ? $v['closed']->toDateString() !== $v['at']->toDateString()
            : $v['at']->toDateString() !== $today)
            ->values();
    }

    /**
     * Écarts déclarés au comptage de fin de journée.
     *
     * @return Collection<int, object>
     */
    private function stockGaps(): Collection
    {
        return $this->sales->query()
            ->where('l.stock_gap', '!=', 0)
            ->orderBy('r.report_date')
            ->get(['u.name as hostess', 's.name as site', 'r.report_date', 'l.product_name', 'l.stock_gap', 'l.gap_reason']);
    }

    /**
     * Produits sous leur seuil d'alerte au moment de l'édition, du plus bas au moins bas.
     *
     * @return Collection<int, array{site: string|null, product: string|null, stock: int, alert: int}>
     */
    private function lowStock(): Collection
    {
        return SiteProduct::query()
            ->where('company_id', $this->company->id)
            ->whereColumn('current_stock', '<=', 'alert_threshold')
            ->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds))
            ->whereHas('product')
            ->with(['product:id,name', 'site:id,name'])
            ->orderBy('current_stock')
            ->get()
            ->map(fn (SiteProduct $s) => ['site' => $s->site?->name, 'product' => $s->product?->name, 'stock' => (int) $s->current_stock, 'alert' => (int) $s->alert_threshold]);
    }

    /**
     * Bons de commande créés sur la période, par statut.
     *
     * @return array{count: int, by_status: array<string, int>}
     */
    private function orders(): array
    {
        $byStatus = PurchaseOrder::query()
            ->where('company_id', $this->company->id)
            ->whereBetween('created_at', [$this->period->startsAt(), $this->period->endsAt()])
            ->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds))
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as n')
            ->pluck('n', 'status')
            ->map(fn ($n) => (int) $n)
            ->all();

        return ['count' => array_sum($byStatus), 'by_status' => $byStatus];
    }

    /**
     * Activité des commerciaux : passages en magasin, inventaires, bons de commande.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function commercials(): Collection
    {
        [$start, $end] = [$this->period->startsAt(), $this->period->endsAt()];
        $tz = $this->period->timezone;

        $commercials = User::query()
            ->where('company_id', $this->company->id)
            ->where('role', Role::Commercial)
            ->where(fn ($q) => $q
                ->whereHas('affectations', fn ($a) => $a->where('status', AffectationStatus::Active)
                    ->when($this->siteIds !== null, fn ($a) => $a->whereIn('site_id', $this->siteIds)))
                ->orWhereIn('id', ControlVisit::whereBetween('checked_in_at', [$start, $end])->select('user_id')))
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($commercials->isEmpty()) {
            return collect();
        }

        $ids = $commercials->pluck('id');
        $inScope = fn ($q) => $q->whereIn('user_id', $ids)->when($this->siteIds !== null, fn ($q) => $q->whereIn('site_id', $this->siteIds));

        $passages = $inScope(ControlVisit::query()->whereBetween('checked_in_at', [$start, $end]))->get(['user_id', 'site_id', 'checked_in_at']);
        $counts = $inScope(StockCount::query()->whereBetween('counted_at', [$start, $end]))->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $orders = $inScope(PurchaseOrder::query()->whereBetween('created_at', [$start, $end]))->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $last = ControlVisit::whereIn('user_id', $ids)->groupBy('user_id')->selectRaw('user_id, MAX(checked_in_at) as last')->pluck('last', 'user_id');

        return $commercials->map(function (User $c) use ($passages, $counts, $orders, $last, $tz) {
            $mine = $passages->where('user_id', $c->id);

            return [
                'name' => $c->name,
                'passages' => $mine->count(),
                'stores' => $mine->pluck('site_id')->unique()->count(),
                'days' => $mine->map(fn (ControlVisit $v) => $v->checked_in_at->setTimezone($tz)->toDateString())->unique()->count(),
                'inventories' => (int) ($counts[$c->id] ?? 0),
                'orders' => (int) ($orders[$c->id] ?? 0),
                'last_visit' => isset($last[$c->id]) ? CarbonImmutable::parse($last[$c->id], 'UTC')->setTimezone($tz) : null,
            ];
        });
    }

    /** Nom du fichier : « activite-kaliss-expert-2026-12-22-au-2026-12-28.pdf ». */
    public function filename(): string
    {
        return 'activite-'.Str::slug($this->company->name).'-'.$this->period->slug().'.pdf';
    }
}
