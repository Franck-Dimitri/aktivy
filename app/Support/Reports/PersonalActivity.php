<?php

namespace App\Support\Reports;

use App\Enums\Role;
use App\Models\ControlVisit;
use App\Models\DailyReport;
use App\Models\PurchaseOrder;
use App\Models\SalesTarget;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Visit;
use App\Models\WeeklyTarget;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Rapport d'activité personnel sur une période, téléchargé par l'hôtesse ou le commercial lui-même.
 *
 * Hôtesse : ses journées (magasin, arrivée, départ, ventes, rapport), ses ventes par produit et son
 * objectif. Commercial : ses passages en magasin, ses inventaires et ses bons de commande.
 */
final class PersonalActivity
{
    public function __construct(
        public readonly User $user,
        public readonly ActivityPeriod $period,
    ) {}

    public function isCommercial(): bool
    {
        return $this->user->hasRole(Role::Commercial);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        return $this->isCommercial() ? $this->commercial() : $this->hostess();
    }

    /**
     * @return array<string, mixed>
     */
    private function hostess(): array
    {
        $tz = $this->period->timezone;
        $sales = new SalesReport($this->user->company, $this->period->from->startOfDay(), $this->period->to->endOfDay(), userId: $this->user->id);

        $visits = Visit::query()
            ->where('user_id', $this->user->id)
            ->whereBetween('checked_in_at', [$this->period->startsAt(), $this->period->endsAt()])
            ->with('site:id,name')
            ->orderBy('checked_in_at')
            ->get();

        $reports = DailyReport::query()
            ->where('user_id', $this->user->id)
            ->where(fn ($q) => $q->whereIn('visit_id', $visits->pluck('id'))
                ->orWhere(fn ($q) => $q->whereDate('report_date', '>=', $this->period->from->toDateString())
                    ->whereDate('report_date', '<=', $this->period->to->toDateString())))
            ->withSum('lines', 'revenue')
            ->withSum('lines', 'units_sold')
            ->get()
            ->keyBy('visit_id');

        $days = $visits->map(function (Visit $v) use ($reports, $tz) {
            $in = CarbonImmutable::instance($v->checked_in_at)->setTimezone($tz);
            $out = $v->checked_out_at ? CarbonImmutable::instance($v->checked_out_at)->setTimezone($tz) : null;
            $report = $reports->get($v->id);
            $sent = $report?->status === 'submitted';

            return [
                'date' => $in,
                'site' => $v->site?->name,
                'in' => $in,
                'out' => $out,
                // Clôturée un autre jour : la durée ne dirait rien du temps passé au magasin
                'minutes' => $out && $out->isSameDay($in) ? (int) $in->diffInMinutes($out) : null,
                'late' => $out !== null && ! $out->isSameDay($in),
                'report' => $report ? ($sent ? 'Envoyé' : 'Non envoyé') : 'Aucun',
                'revenue' => $sent ? (float) $report->lines_sum_revenue : null,
                'units' => $sent ? (int) $report->lines_sum_units_sold : null,
                'rest_day' => (bool) $report?->on_rest_day,
            ];
        });

        $totals = $sales->totals();
        $target = $this->target();

        return [
            'kind' => 'hostess',
            'totals' => $totals,
            'previous' => (new SalesReport($this->user->company, $this->period->previous()->from->startOfDay(), $this->period->previous()->to->endOfDay(), userId: $this->user->id))->totals(),
            'daysWorked' => $days->map(fn ($d) => $d['date']->toDateString())->unique()->count(),
            'minutes' => (int) $days->sum('minutes'),
            'days' => $days,
            'unsent' => $reports->where('status', 'draft')->count(),
            'target' => $target,
            'progress' => $target ? (int) round($totals['revenue'] / $target * 100) : null,
            'byProduct' => $sales->byProduct(),
            'bySite' => $sales->bySite(),
        ];
    }

    /** Objectif de la semaine ou du mois ; aucun pour des dates libres. */
    private function target(): ?int
    {
        $amount = match ($this->period->kind) {
            'week' => WeeklyTarget::effective([$this->user->id], $this->period->targetWeek())->get($this->user->id)?->amount,
            'month' => SalesTarget::latestFor($this->user->company_id, $this->period->from)->get(SalesTarget::keyFor(null, $this->user->id))?->amount,
            default => null,
        };

        return $amount > 0 ? $amount : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function commercial(): array
    {
        $tz = $this->period->timezone;
        [$start, $end] = [$this->period->startsAt(), $this->period->endsAt()];

        $passages = ControlVisit::query()
            ->where('user_id', $this->user->id)
            ->whereBetween('checked_in_at', [$start, $end])
            ->with('site:id,name')
            ->orderBy('checked_in_at')
            ->get()
            ->map(function (ControlVisit $v) use ($tz) {
                $in = $v->checked_in_at->setTimezone($tz);
                $out = $v->checked_out_at?->setTimezone($tz);

                return [
                    'site_id' => $v->site_id,
                    'site' => $v->site?->name,
                    'in' => $in,
                    'out' => $out,
                    'minutes' => $out ? (int) $in->diffInMinutes($out) : null,
                ];
            });

        $counts = StockCount::where('user_id', $this->user->id)->whereBetween('counted_at', [$start, $end])->count();
        $orders = PurchaseOrder::where('user_id', $this->user->id)->whereBetween('created_at', [$start, $end])->with('site:id,name')->orderBy('created_at')->get();

        // Magasins du portefeuille sans passage sur la période
        $portfolio = $this->user->affectations()->ongoing()->with('site:id,name')->get()->pluck('site')->filter()->unique('id');
        $visited = $passages->pluck('site_id')->unique();

        return [
            'kind' => 'commercial',
            'passages' => $passages,
            'daysWorked' => $passages->map(fn ($p) => $p['in']->toDateString())->unique()->count(),
            'stores' => $visited->count(),
            'minutes' => (int) $passages->sum('minutes'),
            'inventories' => $counts,
            'orders' => $orders->map(fn (PurchaseOrder $o) => [
                'date' => CarbonImmutable::instance($o->created_at)->setTimezone($tz),
                'site' => $o->site?->name,
                'number' => $o->number,
                'status' => $o->status,
            ]),
            'portfolio' => $portfolio->count(),
            'notVisited' => $portfolio->reject(fn ($s) => $visited->contains($s->id))->pluck('name')->sort()->values(),
        ];
    }

    /** Nom du fichier : « mon-activite-2026-12-22-au-2026-12-28.pdf ». */
    public function filename(): string
    {
        return 'activite-'.Str::slug($this->user->name).'-'.$this->period->slug().'.pdf';
    }

    /** Durée lisible : « 7 h 45 », « 25 min ». */
    public static function duration(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }

        return $minutes < 60 ? "{$minutes} min" : intdiv($minutes, 60).' h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    /** « mar. 22/12 » */
    public static function day(CarbonInterface $date): string
    {
        return ucfirst(CarbonImmutable::instance($date)->locale('fr')->isoFormat('ddd DD/MM'));
    }
}
