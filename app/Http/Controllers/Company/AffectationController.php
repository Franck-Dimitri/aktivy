<?php

namespace App\Http\Controllers\Company;

use App\Enums\AffectationStatus;
use App\Enums\Role;
use App\Http\Controllers\Company\Concerns\PaginatesLists;
use App\Http\Controllers\Controller;
use App\Models\Affectation;
use App\Models\Company;
use App\Models\Site;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AffectationController extends Controller
{
    use PaginatesLists;

    /** Cartes par page : divisible par 2, 3 et 4, la grille tombe juste quel que soit l'écran. */
    private const PER_PAGE = 36;

    private const ASSIGNABLE_ROLES = [Role::Supervisor, Role::Commercial, Role::FieldAgent];

    public function index(Request $request): Response|RedirectResponse
    {
        $company = $request->user()->company;

        $siteIds = $request->user()->managedSiteIds();
        $status = $this->choice($request, 'statut', array_column(AffectationStatus::cases(), 'value'));
        $currentOnly = $request->boolean('en_poste');
        $search = $this->searchTerm($request);

        // Même périmètre pour la liste et pour les compteurs (superviseur : ses sites seulement)
        $scoped = fn () => $company->affectations()
            ->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds));

        // Membres que l'utilisateur gère (le superviseur : ses hôtesses) : seules leurs affectations se modifient
        $manageable = $this->staff($request)->pluck('users.id')->flip();
        $canOpen = User::profileOpener($request->user());

        $affectations = $scoped()
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($currentOnly, fn ($q) => $q->current())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('agent', fn ($a) => $a->whereLike('name', "%{$search}%"))
                ->orWhereHas('site', fn ($s) => $s->where(fn ($n) => $n
                    ->whereLike('name', "%{$search}%")
                    ->orWhereLike('city', "%{$search}%")))))
            ->with(['agent:id,uuid,company_id,name,role,phone', 'site:id,uuid,name,city,type'])
            ->orderByRaw("CASE status WHEN 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('starts_on')
            // Ordre stable d'une page à l'autre (plusieurs affectations commencent le même jour)
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Affectation $a) => [
                'id' => $a->id,
                'uuid' => $a->uuid,
                'agent_id' => $a->user_id,
                'agent_uuid' => $a->agent->uuid,
                'agent_name' => $a->agent->name,
                'agent_role' => $a->agent->role->value,
                'agent_phone' => $a->agent->phone,
                'site_id' => $a->site_id,
                'site_uuid' => $a->site->uuid,
                'site_name' => $a->site->name,
                'site_city' => $a->site->city,
                'site_type' => $a->site->type->label(),
                'starts_on' => $a->starts_on->format('d/m/Y'),
                'ends_on' => $a->ends_on?->format('d/m/Y'),
                'slot_start' => $a->slot_start,
                'slot_end' => $a->slot_end,
                'status' => $a->status->value,
                'status_label' => $a->status->label(),
                'is_current' => $a->isCurrentlyActive(),
                'notes' => $a->notes,
                // Fiche du membre et boutons Modifier / Supprimer : seulement si l'utilisateur y a droit
                'agent_can_open' => $canOpen($a->agent),
                'can_edit' => $manageable->has($a->user_id),
            ]);

        if ($redirect = $this->beyondLastPage($affectations)) {
            return $redirect;
        }

        // Compteurs sur toutes les affectations du périmètre, pas seulement la page affichée
        $byStatus = $scoped()->toBase()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $stats = [
            'total' => (int) $byStatus->sum(),
            'active' => (int) ($byStatus[AffectationStatus::Active->value] ?? 0),
            'current' => $scoped()->current()->count(),
            'completed' => (int) ($byStatus[AffectationStatus::Completed->value] ?? 0),
            'cancelled' => (int) ($byStatus[AffectationStatus::Cancelled->value] ?? 0),
        ];

        return Inertia::render('affectations/index', [
            'affectations' => $affectations,
            'stats' => $stats,
            'filters' => ['statut' => $status, 'en_poste' => $currentOnly, 'q' => $search],

            // Listes en lecture seule pour la modification dans la fenêtre flottante
            // (mêmes requêtes que edit()).
            'sites' => $this->sites($request)
                ->orderBy('name')
                ->get(['id', 'name', 'city'])
                ->map(fn ($s) => ['value' => $s->id, 'label' => "{$s->name} ({$s->city})"]),
            'staff' => $this->staff($request)
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'phone'])
                ->map(fn ($u) => [
                    'value' => $u->id,
                    'label' => $u->name,
                    'role' => $u->role->value,
                    'role_label' => $u->role->label(),
                    'phone' => $u->phone,
                ]),
            'statuses' => collect(AffectationStatus::cases())
                ->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
        ]);
    }

    public function create(Request $request): Response
    {
        $company = $request->user()->company;

        return Inertia::render('affectations/create', [
            'sites' => $this->sites($request)
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'city', 'type'])
                ->map(fn ($s) => [
                    'value' => $s->id,
                    'label' => "{$s->name} ({$s->city})",
                ]),
            'staff' => $this->staff($request)
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'phone'])
                ->map(fn ($u) => [
                    'value' => $u->id,
                    'label' => $u->name,
                    // Un superviseur ou un commercial peut être affecté à plusieurs points de vente d'un coup
                    'role' => $u->role->value,
                    'role_label' => $u->role->label(),
                    'phone' => $u->phone,
                ]),
            'default_site_id' => (int) $request->query('site_id', 0) ?: null,
            'default_agent_id' => (int) $request->query('agent_id', 0) ?: null,
        ]);
    }

    /**
     * Crée l'affectation. Un superviseur peut être affecté à plusieurs points de vente d'un coup
     * (site_ids) : une affectation par site, mêmes dates et même créneau. Une hôtesse est affectée
     * à un seul point de vente à la fois, celui où elle prend son service.
     */
    public function store(Request $request): RedirectResponse
    {
        $company = $request->user()->company;

        $validated = $request->validate([
            // site_ids : plusieurs sites (superviseur) ; site_id reste accepté pour un seul site
            'site_ids' => ['required_without:site_id', 'array', 'min:1', 'max:200'],
            'site_ids.*' => ['integer', 'distinct', "exists:sites,id,company_id,{$company->id}"],
            'site_id' => ['required_without:site_ids', 'integer', "exists:sites,id,company_id,{$company->id}"],
            'user_id' => ['required', 'integer', "exists:users,id,company_id,{$company->id}"],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'slot_start' => ['nullable', 'date_format:H:i'],
            'slot_end' => ['nullable', 'date_format:H:i', 'after:slot_start'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'site_ids.required_without' => 'Choisissez au moins un point de vente.',
            'site_id.required_without' => 'Choisissez au moins un point de vente.',
        ]);

        $siteIds = array_values(array_unique(array_map('intval', $validated['site_ids'] ?? [$validated['site_id']])));
        $member = $company->users()->findOrFail($validated['user_id']);

        if (count($siteIds) > 1 && ! $member->hasRole(Role::Supervisor, Role::Commercial)) {
            return back()->withErrors(['site_ids' => 'Une hôtesse est affectée à un seul point de vente à la fois. Choisissez-en un.'])->withInput();
        }

        foreach ($siteIds as $siteId) {
            $this->authorizeChoice($request, $siteId, $member->id);
        }

        // Points de vente où il est déjà affecté (affectation en cours) : on ne crée pas de doublon
        $already = Affectation::where('user_id', $member->id)->ongoing()->whereIn('site_id', $siteIds)->pluck('site_id')->all();
        $toCreate = array_values(array_diff($siteIds, $already));

        if ($toCreate === []) {
            return back()->withErrors(['site_ids' => count($siteIds) > 1
                ? "{$member->name} est déjà affecté(e) à tous ces points de vente."
                : "{$member->name} est déjà affecté(e) à ce point de vente."])->withInput();
        }

        $fields = collect($validated)->only(['user_id', 'starts_on', 'ends_on', 'slot_start', 'slot_end', 'notes'])->all();

        $created = DB::transaction(fn () => collect($toCreate)->map(fn (int $siteId) => $company->affectations()->create([
            ...$fields,
            'site_id' => $siteId,
            'assigned_by' => $request->user()->id,
            'status' => AffectationStatus::Active,
        ])));

        // La personne affectée l'apprend sur son téléphone : une seule notification, même pour plusieurs sites
        $created->each->load('site:id,name');
        if ($member->id !== $request->user()->id) {
            Notify::send($member, $created->count() > 1
                ? LiveNotification::assignedToSites($created)
                : LiveNotification::assignedToSite($created->first(), $member->hasRole(Role::FieldAgent)));
        }

        $message = $created->count() > 1
            ? "{$member->name} est affecté(e) à {$created->count()} points de vente."
            : 'Affectation créée.';
        if ($already !== []) {
            $message .= ' Déjà affecté(e) à '.count($already).' autre'.(count($already) > 1 ? 's' : '').' : ignoré'.(count($already) > 1 ? 's' : '').'.';
        }

        return redirect()->route('affectations.index')->with('success', $message);
    }

    public function edit(Request $request, Affectation $affectation): Response
    {
        $this->authorizeCompany($request, $affectation);

        $company = $request->user()->company;

        return Inertia::render('affectations/edit', [
            'affectation' => [
                'id' => $affectation->id,
                'uuid' => $affectation->uuid,
                'site_id' => $affectation->site_id,
                'user_id' => $affectation->user_id,
                'starts_on' => $affectation->starts_on->format('Y-m-d'),
                'ends_on' => $affectation->ends_on?->format('Y-m-d'),
                'slot_start' => $affectation->slot_start,
                'slot_end' => $affectation->slot_end,
                'status' => $affectation->status->value,
                'notes' => $affectation->notes,
            ],
            'sites' => $this->sites($request)
                ->orderBy('name')
                ->get(['id', 'name', 'city'])
                ->map(fn ($s) => ['value' => $s->id, 'label' => "{$s->name} ({$s->city})"]),
            'staff' => $this->staff($request)
                ->orderBy('name')
                ->get(['id', 'name', 'role', 'phone'])
                ->map(fn ($u) => [
                    'value' => $u->id,
                    'label' => $u->name,
                    'role_label' => $u->role->label(),
                    'phone' => $u->phone,
                ]),
            'statuses' => collect(AffectationStatus::cases())
                ->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
        ]);
    }

    public function update(Request $request, Affectation $affectation): RedirectResponse
    {
        $this->authorizeCompany($request, $affectation);

        $company = $request->user()->company;

        $validated = $request->validate([
            'site_id' => ['required', 'integer', "exists:sites,id,company_id,{$company->id}"],
            'user_id' => ['required', 'integer', "exists:users,id,company_id,{$company->id}"],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'slot_start' => ['nullable', 'date_format:H:i'],
            'slot_end' => ['nullable', 'date_format:H:i', 'after:slot_start'],
            'status' => ['required', 'string', 'in:'.implode(',', array_column(AffectationStatus::cases(), 'value'))],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->authorizeChoice($request, $validated['site_id'], $validated['user_id']);

        $affectation->update($validated);

        return redirect()->route('affectations.index')
            ->with('success', 'Affectation mise à jour.');
    }

    public function destroy(Request $request, Affectation $affectation): RedirectResponse
    {
        $this->authorizeCompany($request, $affectation);

        $affectation->delete();

        return redirect()->route('affectations.index')
            ->with('success', 'Affectation supprimée.');
    }

    /**
     * Swap the agent on an active affectation: complete the current one and create a new one atomically.
     */
    public function permuter(Request $request, Affectation $affectation): RedirectResponse
    {
        $this->authorizeCompany($request, $affectation);

        $company = $request->user()->company;

        $validated = $request->validate([
            'user_id' => ['required', 'integer', "exists:users,id,company_id,{$company->id}"],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'slot_start' => ['nullable', 'date_format:H:i'],
            'slot_end' => ['nullable', 'date_format:H:i', 'after:slot_start'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->authorizeChoice($request, $affectation->site_id, $validated['user_id']);

        DB::transaction(function () use ($affectation, $validated, $request, $company) {
            $affectation->update([
                'status' => AffectationStatus::Completed,
                'ends_on' => now()->toDateString(),
            ]);

            $company->affectations()->create([
                'site_id' => $affectation->site_id,
                'user_id' => $validated['user_id'],
                'starts_on' => $validated['starts_on'],
                'ends_on' => $validated['ends_on'] ?? null,
                'slot_start' => $validated['slot_start'] ?? null,
                'slot_end' => $validated['slot_end'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'assigned_by' => $request->user()->id,
                'status' => AffectationStatus::Active,
            ]);
        });

        return back()->with('success', 'Hôtesse permutée avec succès.');
    }

    /**
     * Sites que l'utilisateur peut choisir : tous pour le gérant, les siens pour le superviseur.
     *
     * @return HasMany<Site, Company>
     */
    private function sites(Request $request): HasMany
    {
        $siteIds = $request->user()->managedSiteIds();

        return $request->user()->company->sites()
            ->when($siteIds !== null, fn ($q) => $q->whereIn('id', $siteIds));
    }

    /**
     * Membres que l'utilisateur peut affecter : le superviseur n'affecte que des hôtesses.
     *
     * @return HasMany<User, Company>
     */
    private function staff(Request $request): HasMany
    {
        $viewer = $request->user();
        $roles = $viewer->hasRole(Role::Supervisor) ? [Role::FieldAgent] : self::ASSIGNABLE_ROLES;

        return $viewer->company->users()
            ->whereIn('role', array_column($roles, 'value'))
            ->visibleTo($viewer);
    }

    /**
     * Le site et le membre choisis doivent faire partie de ce que l'utilisateur peut affecter.
     */
    private function authorizeChoice(Request $request, int $siteId, int $userId): void
    {
        abort_unless($this->sites($request)->whereKey($siteId)->exists(), 403);
        abort_unless($this->staff($request)->whereKey($userId)->exists(), 403);
    }

    private function authorizeCompany(Request $request, Affectation $affectation): void
    {
        abort_if($affectation->company_id !== $request->user()->company_id, 403);
        abort_unless($request->user()->managesSite($affectation->site_id), 403);
        // La personne affectée doit aussi être de celles qu'il gère : un superviseur ne touche qu'aux
        // affectations d'hôtesses, pas à celle d'un collègue superviseur sur un site qu'ils partagent
        abort_unless($this->staff($request)->whereKey($affectation->user_id)->exists(), 403);
    }
}
