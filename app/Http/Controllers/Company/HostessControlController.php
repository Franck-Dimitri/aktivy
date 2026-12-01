<?php

namespace App\Http\Controllers\Company;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ControlVisit;
use App\Models\HostessControl;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * « Contrôles terrain » : ce que les commerciaux ont constaté. Gérant et comptable : toute l'entreprise ;
 * superviseur : ses points de vente.
 */
class HostessControlController extends Controller
{
    private const DEFAULT_DAYS = 30;

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d'],
            'site' => ['nullable', 'integer'],
            'hotesse' => ['nullable', 'integer'],
            'commercial' => ['nullable', 'integer'],
            'constat' => ['nullable', Rule::in(['absent', 'late', 'low'])],
        ]);
        $viewer = $request->user();
        $company = $viewer->company;
        $siteIds = $viewer->managedSiteIds();
        $from = Carbon::parse($filters['du'] ?? today()->subDays(self::DEFAULT_DAYS))->startOfDay();
        $to = Carbon::parse($filters['au'] ?? today())->endOfDay();

        $base = fn () => HostessControl::query()
            ->where('hostess_controls.company_id', $company->id)
            ->when($siteIds !== null, fn (Builder $q) => $q->whereIn('hostess_controls.site_id', $siteIds))
            // La date du contrôle est celle de la visite (une fiche hors ligne arrive plus tard)
            ->whereHas('visit', fn (Builder $q) => $q->whereBetween('checked_in_at', [$from, $to]))
            ->when($filters['site'] ?? null, fn (Builder $q, $id) => $q->where('hostess_controls.site_id', $id))
            ->when($filters['hotesse'] ?? null, fn (Builder $q, $id) => $q->where('hostess_id', $id))
            ->when($filters['commercial'] ?? null, fn (Builder $q, $id) => $q->where('hostess_controls.user_id', $id));

        $stats = $base()->toBase()->selectRaw("COUNT(*) as total, AVG(rating) as rating, SUM(CASE WHEN presence = 'absent' THEN 1 ELSE 0 END) as absent, SUM(CASE WHEN presence = 'late' THEN 1 ELSE 0 END) as late")->first();
        $byHostess = $base()->toBase()->selectRaw("hostess_id, COUNT(*) as total, AVG(rating) as rating, SUM(CASE WHEN presence = 'absent' THEN 1 ELSE 0 END) as absent")
            ->groupBy('hostess_id')->get();
        $names = User::withTrashed()->whereIn('id', $byHostess->pluck('hostess_id'))->pluck('name', 'id');

        $controls = $base()
            ->when($filters['constat'] ?? null, fn (Builder $q, string $c) => $c === 'low'
                ? $q->where('rating', '<=', HostessControl::LOW_RATING)
                : $q->where('presence', $c))
            ->with(['visit:id,uuid,checked_in_at,distance_m', 'controller:id,name', 'hostess:id,name', 'site:id,uuid,name'])
            ->orderByDesc(ControlVisit::select('checked_in_at')->whereColumn('control_visits.id', 'hostess_controls.control_visit_id'))
            ->orderByDesc('hostess_controls.id')
            ->paginate(20)->withQueryString()
            ->through(fn (HostessControl $c) => [
                'uuid' => $c->uuid,
                'hostess' => $c->hostess?->name,
                'site' => $c->site?->name,
                'commercial' => $c->controller?->name,
                'date' => $c->visit->checked_in_at->format('d/m/Y H:i'),
                'presence' => $c->presence,
                'outfit_ok' => $c->outfit_ok,
                'shelf_ok' => $c->shelf_ok,
                'rating' => $c->rating,
                'comment' => $c->comment,
                'photo' => $c->photo_path ? route('controls.photo', $c) : null,
                'off_site' => $c->visit->distance_m !== null && $c->visit->distance_m > Visit::OFF_SITE_METERS,
            ]);

        $people = fn (Role $role) => $company->users()->where('role', $role)->orderBy('name');

        return Inertia::render('controls/index', [
            'controls' => $controls,
            'filters' => [
                'du' => $from->toDateString(), 'au' => $to->toDateString(),
                'site' => isset($filters['site']) ? (int) $filters['site'] : null,
                'hotesse' => isset($filters['hotesse']) ? (int) $filters['hotesse'] : null,
                'commercial' => isset($filters['commercial']) ? (int) $filters['commercial'] : null,
                'constat' => $filters['constat'] ?? null,
            ],
            'summary' => [
                'visits' => ControlVisit::where('company_id', $company->id)
                    ->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds))
                    ->whereBetween('checked_in_at', [$from, $to])->count(),
                'controls' => (int) $stats->total,
                'rating' => $stats->rating !== null ? round((float) $stats->rating, 1) : null,
                'absent' => (int) $stats->absent,
                'late' => (int) $stats->late,
            ],
            // Les notes les plus basses d'abord : ce sont elles qui demandent une action
            'by_hostess' => $byHostess->map(fn ($r) => [
                'id' => (int) $r->hostess_id, 'name' => $names[$r->hostess_id] ?? '—', 'total' => (int) $r->total,
                'rating' => $r->rating !== null ? round((float) $r->rating, 1) : null, 'absent' => (int) $r->absent,
            ])->sortBy(fn (array $r) => $r['rating'] ?? 0)->values(),
            'options' => [
                'sites' => $company->sites()->when($siteIds !== null, fn ($q) => $q->whereIn('id', $siteIds))->orderBy('name')->get(['id', 'name']),
                'hostesses' => $people(Role::FieldAgent)->when($siteIds !== null, fn ($q) => $q->visibleTo($viewer))->get(['id', 'name']),
                'commercials' => $people(Role::Commercial)->get(['id', 'name']),
            ],
        ]);
    }

    /** Photo du rayon : le commercial qui l'a prise, ou un responsable du site. Jamais l'hôtesse. */
    public function photo(Request $request, HostessControl $control): StreamedResponse
    {
        $user = $request->user();
        $allowed = $control->company_id === $user->company_id && (
            ($user->hasRole(Role::Commercial) && $control->user_id === $user->id)
            || ($user->hasRole(Role::CompanyAdmin, Role::Supervisor, Role::Accountant) && $user->managesSite($control->site_id))
        );
        abort_unless($allowed, 403);
        abort_unless($control->photo_path && Storage::disk('local')->exists($control->photo_path), 404);

        return Storage::disk('local')->response($control->photo_path, headers: ['Cache-Control' => 'private, max-age=86400']);
    }
}
