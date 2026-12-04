<?php

namespace App\Http\Controllers\Commercial;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Affectation;
use App\Models\ControlVisit;
use App\Models\HostessControl;
use App\Models\Site;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tableau de bord du commercial : son portefeuille, ses passages et ce que ses fiches ont relevé.
 * Uniquement ses propres visites, sur les magasins où il a une affectation en cours.
 */
class DashboardController extends Controller
{
    /** Fenêtre des alertes affichées (absences, notes basses). */
    private const ALERT_DAYS = 30;

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $siteIds = $user->managedSiteIds() ?? [];
        $today = CarbonImmutable::today();
        $monthStart = $today->startOfMonth();

        $visits = ControlVisit::where('user_id', $user->id);

        // Dernier passage du commercial sur chaque magasin de son portefeuille
        $last = (clone $visits)->whereIn('site_id', $siteIds)
            ->selectRaw('site_id, MAX(checked_in_at) as last_at')->groupBy('site_id')->toBase()->pluck('last_at', 'site_id');
        $sites = Site::whereIn('id', $siteIds)->orderBy('name')->get(['id', 'name', 'city'])
            ->map(function (Site $site) use ($last, $today) {
                $days = isset($last[$site->id]) ? (int) CarbonImmutable::parse($last[$site->id])->startOfDay()->diffInDays($today) : null;

                return [
                    'id' => $site->id,
                    'name' => $site->name,
                    'city' => $site->city,
                    'days_since' => $days,
                    'overdue' => $days === null || $days > ControlVisit::OVERDUE_DAYS,
                ];
            });

        // Hôtesses actives affectées à ces magasins, et celles qui ont pointé aujourd'hui
        $hostessIds = Affectation::whereIn('site_id', $siteIds)->ongoing()
            ->whereHas('agent', fn ($q) => $q->where('role', Role::FieldAgent)->where('status', AccountStatus::Active))
            ->distinct()->pluck('user_id');
        $checkedIn = Visit::whereIn('site_id', $siteIds)->whereIn('user_id', $hostessIds)
            ->whereDate('checked_in_at', $today)->distinct()->count('user_id');

        $controls = HostessControl::where('user_id', $user->id)->where('created_at', '>=', $monthStart);
        $rated = (clone $controls)->whereNotNull('rating');

        // 7 derniers jours, regroupés en PHP (même résultat sur SQLite et PostgreSQL)
        $weekDays = (clone $visits)->where('checked_in_at', '>=', $today->subDays(6))->pluck('checked_in_at')
            ->countBy(fn ($at) => CarbonImmutable::parse($at)->toDateString());
        $trend = collect(range(6, 0))->map(fn (int $ago) => $today->subDays($ago))->map(fn (CarbonImmutable $day) => [
            'label' => ucfirst($day->locale('fr')->isoFormat('ddd')),
            'visits' => (int) ($weekDays[$day->toDateString()] ?? 0),
        ])->values();

        $current = (clone $visits)->where('status', 'in_progress')->whereDate('checked_in_at', $today)
            ->with('site:id,name')->withCount('controls')->latest('id')->first();

        return Inertia::render('commercial/dashboard', [
            'stats' => [
                'sites_total' => $sites->count(),
                'sites_overdue' => $sites->where('overdue', true)->count(),
                'sites_seen_week' => (clone $visits)->whereIn('site_id', $siteIds)
                    ->where('checked_in_at', '>=', $today->subDays(ControlVisit::OVERDUE_DAYS - 1))->distinct()->count('site_id'),
                'hostesses_total' => $hostessIds->count(),
                'hostesses_checked_in' => $checkedIn,
                'visits_today' => (clone $visits)->whereDate('checked_in_at', $today)->count(),
                'visits_week' => (clone $visits)->where('checked_in_at', '>=', $today->startOfWeek())->count(),
                'visits_month' => (clone $visits)->where('checked_in_at', '>=', $monthStart)->count(),
                'sheets_month' => (clone $controls)->count(),
                'average_rating' => ($avg = (clone $rated)->avg('rating')) !== null ? round((float) $avg, 1) : null,
                'absences_month' => (clone $controls)->where('presence', 'absent')->count(),
                'late_month' => (clone $controls)->where('presence', 'late')->count(),
                'outfit_ok_rate' => $this->rate((clone $controls)->whereNotNull('outfit_ok'), 'outfit_ok'),
                'shelf_ok_rate' => $this->rate((clone $controls)->whereNotNull('shelf_ok'), 'shelf_ok'),
            ],
            'trend' => $trend,
            'current' => $current ? [
                'site' => $current->site?->name,
                'checked_in' => $current->checked_in_at->format('H:i'),
                'sheets' => $current->controls_count,
            ] : null,
            // Jamais vus d'abord, puis les plus anciens
            'priority_sites' => $sites->where('overdue', true)
                ->sortBy(fn (array $s) => $s['days_since'] === null ? -100000 : -$s['days_since'])->take(5)->values(),
            'recent_visits' => (clone $visits)->with('site:id,name')->withCount('controls')
                ->latest('checked_in_at')->limit(5)->get()
                ->map(fn (ControlVisit $v) => [
                    'uuid' => $v->uuid,
                    'site' => $v->site?->name,
                    'date' => $v->checked_in_at->format('d/m'),
                    'from' => $v->checked_in_at->format('H:i'),
                    'to' => $v->checked_out_at?->format('H:i'),
                    'status' => $v->status,
                    'sheets' => $v->controls_count,
                ]),
            'alerts' => HostessControl::where('user_id', $user->id)
                ->where('created_at', '>=', $today->subDays(self::ALERT_DAYS))
                ->where(fn ($q) => $q->where('presence', 'absent')->orWhere('rating', '<=', HostessControl::LOW_RATING))
                ->with(['hostess:id,name', 'site:id,name'])->latest()->limit(5)->get()
                ->map(fn (HostessControl $c) => [
                    'uuid' => $c->uuid,
                    'hostess' => $c->hostess?->name,
                    'site' => $c->site?->name,
                    'date' => $c->created_at->format('d/m'),
                    'presence' => $c->presence,
                    'rating' => $c->rating,
                ]),
        ]);
    }

    /** Part des fiches où le point est conforme, en %, ou null sans fiche. */
    private function rate($query, string $column): ?int
    {
        $total = (clone $query)->count();

        return $total === 0 ? null : (int) round((clone $query)->where($column, true)->count() * 100 / $total);
    }
}
