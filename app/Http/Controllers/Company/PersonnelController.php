<?php

namespace App\Http\Controllers\Company;

use App\Enums\AccountStatus;
use App\Enums\AffectationStatus;
use App\Enums\Role;
use App\Http\Controllers\Company\Concerns\PaginatesLists;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\StaffDocument;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\Plans\PlanUsage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class PersonnelController extends Controller
{
    use PaginatesLists;

    /** Cartes par page : divisible par 2, 3 et 4, la grille tombe juste quel que soit l'écran. */
    private const PER_PAGE = 36;

    /** Statuts qu'un responsable peut donner à un membre. */
    private const MANAGEABLE_STATUSES = [
        AccountStatus::Active,
        AccountStatus::Suspended,
    ];

    public function index(Request $request): Response|RedirectResponse
    {
        $company = $request->user()->company;
        $manageable = array_column($this->manageableRoles($request->user()), 'value');

        $role = $this->choice($request, 'role', $manageable);
        $status = $this->choice($request, 'statut', [AccountStatus::Active->value, AccountStatus::Suspended->value]);
        $onSiteOnly = $request->boolean('en_poste');
        $sort = $this->choice($request, 'tri', ['visits']) ?? 'name';
        $search = $this->searchTerm($request);

        // Même périmètre pour la liste et pour les compteurs (superviseur : ses hôtesses seulement)
        // Le gérant n'apparaît pas dans sa propre liste : son compte se gère dans son profil
        $scoped = fn () => $company->users()
            ->whereIn('role', $manageable)
            ->whereKeyNot($request->user()->getKey())
            ->visibleTo($request->user());

        $staff = $scoped()
            ->when($role, fn ($q) => $q->where('role', $role))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($onSiteOnly, fn ($q) => $q->whereHas('activeVisit'))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('phone', "%{$search}%")))
            ->withCount('visits')
            ->with(['activeVisit.site:id,name'])
            ->when($sort === 'visits', fn ($q) => $q->orderByDesc('visits_count'))
            ->orderBy('name')
            // Ordre stable d'une page à l'autre (homonymes)
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (User $u) => [
                'id' => $u->id,
                'uuid' => $u->uuid,
                'name' => $u->name,
                'role' => $u->role->value,
                'role_label' => $u->role->label(),
                'phone' => $u->phone,
                'status' => $u->status->value,
                'status_label' => $u->status === AccountStatus::Active ? 'Actif' : 'Suspendu',
                'visits_count' => $u->visits_count,
                'password_help' => $u->password_help_requested_at !== null,
                'on_site_now' => $u->activeVisit->first()?->site?->name,
            ]);

        if ($redirect = $this->beyondLastPage($staff)) {
            return $redirect;
        }

        // Compteurs des filtres sur toute l'équipe visible, pas seulement la page affichée
        $byRole = $scoped()->toBase()->selectRaw('role, COUNT(*) as total')->groupBy('role')->pluck('total', 'role');
        $byStatus = $scoped()->toBase()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return Inertia::render('personnel/index', [
            'staff' => $staff,
            'filters' => [
                'role' => $role,
                'statut' => $status,
                'en_poste' => $onSiteOnly,
                'tri' => $sort,
                'q' => $search,
            ],
            'counts' => [
                'all' => (int) $byRole->sum(),
                Role::FieldAgent->value => (int) ($byRole[Role::FieldAgent->value] ?? 0),
                Role::Supervisor->value => (int) ($byRole[Role::Supervisor->value] ?? 0),
                Role::Commercial->value => (int) ($byRole[Role::Commercial->value] ?? 0),
                Role::Accountant->value => (int) ($byRole[Role::Accountant->value] ?? 0),
                Role::CompanyAdmin->value => (int) ($byRole[Role::CompanyAdmin->value] ?? 0),
                AccountStatus::Active->value => (int) ($byStatus[AccountStatus::Active->value] ?? 0),
                AccountStatus::Suspended->value => (int) ($byStatus[AccountStatus::Suspended->value] ?? 0),
                'on_site' => $scoped()->whereHas('activeVisit')->count(),
            ],
            // Options du modal « Nouveau membre » (même source que create()).
            'roles' => $this->roleOptions($request->user()),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('personnel/create', [
            'roles' => $this->roleOptions($request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:255'],
            'role' => ['required', 'string', 'in:'.implode(',', array_column($this->manageableRoles($request->user()), 'value'))],
            'password' => ['required', 'confirmed', ...User::PROVISIONAL_PASSWORD_RULES],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (empty($validated['phone']) && empty($validated['email'])) {
            return back()->withErrors(['phone' => 'Au moins un identifiant (téléphone ou e-mail) est requis.'])->withInput();
        }

        // Ancien membre supprimé de l'entreprise (mêmes identifiants) : son compte est réactivé plutôt
        // que refusé. Supprimer garde le compte en base (historique) jusqu'à son anonymisation, avec son
        // téléphone et son e-mail : sans cela, réintégrer quelqu'un sous un autre rôle était impossible.
        $returning = $this->returningMember($request->user()->company, $validated);

        if (! $returning && ($errors = $this->identifierErrors($validated))) {
            return back()->withErrors($errors)->withInput();
        }

        // Limite du forfait : hôtesses d'un côté, superviseurs de l'autre (gérant et comptables non comptés)
        $limitKey = PlanUsage::keyForRole(Role::from($validated['role']));
        if ($limitKey && ($message = PlanUsage::exceeded($request->user()->company, $limitKey))) {
            return back()->withErrors(['role' => $message])->withInput();
        }

        // Co-gérant : au plus Company::MAX_MANAGERS gérants par entreprise
        if ($validated['role'] === Role::CompanyAdmin->value
            && ($message = $request->user()->company->managersLimitReached())) {
            return back()->withErrors(['role' => $message])->withInput();
        }

        $attributes = [
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'email' => isset($validated['email']) ? strtolower($validated['email']) : null,
            'role' => $validated['role'],
            'password' => Hash::make($validated['password']),
            'status' => AccountStatus::Active,
            'must_change_password' => true,
        ];

        if ($returning) {
            $previousEmail = $returning->email;
            $returning->restore();
            $returning->fill($attributes);
            // Nouvelle adresse : à vérifier de nouveau
            if ($returning->email !== $previousEmail) {
                $returning->email_verified_at = null;
            }
            $returning->save();
            $member = $returning;
        } else {
            $member = $request->user()->company->users()->create($attributes);
        }

        // Envoyer l'email de vérification si le membre a une adresse email non vérifiée
        if ($member->email !== null && ! $member->hasVerifiedEmail()) {
            $member->sendEmailVerificationNotification();
        }

        return redirect()->route('personnel.index')
            ->with('success', $returning
                ? "Compte de {$member->name} réactivé avec son nouveau rôle. Son historique est conservé."
                : 'Membre du personnel ajouté.');
    }

    public function show(Request $request, User $personnel): Response
    {
        $this->authorizeCompany($request, $personnel);

        // Superviseur : seulement ce qui s'est passé sur ses sites (l'hôtesse a pu travailler ailleurs)
        $siteIds = $request->user()->managedSiteIds();
        $visits = fn () => $personnel->visits()->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds));

        // Performance stats
        $stats = [
            'total_visits' => $visits()->count(),
            'visits_30d' => $visits()->where('checked_in_at', '>=', now()->subDays(30))->count(),
            'avg_duration' => (int) $visits()->whereNotNull('duration_minutes')->avg('duration_minutes'),
            'completed_visits' => $visits()->where('status', 'completed')->count(),
        ];

        // Current affectations with site info
        $affectations = $personnel->affectations()
            ->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds))
            ->with('site:id,uuid,name,city,type')
            ->where('status', 'active')
            ->orderBy('starts_on')
            ->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'uuid' => $a->uuid,
                'site_id' => $a->site_id,
                'site_uuid' => $a->site->uuid,
                'site_name' => $a->site->name,
                'site_city' => $a->site->city,
                'site_type' => $a->site->type->label(),
                'starts_on' => $a->starts_on->format('d/m/Y'),
                'ends_on' => $a->ends_on?->format('d/m/Y'),
                'slot_start' => $a->slot_start,
                'slot_end' => $a->slot_end,
                'is_current' => $a->isCurrentlyActive(),
            ]);

        // Recent visits with site
        $recentVisits = $visits()
            ->with('site:id,name')
            ->latest('checked_in_at')
            ->limit(10)
            ->get()
            ->map(fn ($v) => [
                'id' => $v->id,
                'site_name' => $v->site->name,
                'checked_in_at' => $v->checked_in_at->format('d/m/Y H:i'),
                'checked_out_at' => $v->checked_out_at?->format('H:i'),
                'duration_minutes' => $v->duration_minutes,
                'status' => $v->status->value,
                'status_label' => $v->status->label(),
            ]);

        return Inertia::render('personnel/show', [
            'member' => [
                'id' => $personnel->id,
                'uuid' => $personnel->uuid,
                'name' => $personnel->name,
                'role' => $personnel->role->value,
                'role_label' => $personnel->role->label(),
                'phone' => $personnel->phone,
                'email' => $personnel->email,
                'status' => $personnel->status->value,
                'status_label' => $personnel->status === AccountStatus::Active ? 'Actif' : 'Suspendu',
                'password_help_at' => $personnel->password_help_requested_at?->format('d/m/Y H:i'),
                'can_reset_password' => $personnel->defaultPassword() !== null && $personnel->isManageableBy($request->user()),
            ],
            'stats' => $stats,
            'documents' => $personnel->documents()->with('uploader:id,name')->latest()->get()->map(fn (StaffDocument $d) => [
                'id' => $d->id,
                'uuid' => $d->uuid,
                'type_label' => StaffDocument::TYPES[$d->type] ?? $d->type,
                'title' => $d->title,
                'size' => $d->size,
                'is_pdf' => $d->mime === 'application/pdf',
                'uploaded_at' => $d->created_at->format('d/m/Y'),
                'uploader' => $d->uploader?->name,
            ]),
            'document_types' => collect(StaffDocument::TYPES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'affectations' => $affectations,
            'recent_visits' => $recentVisits,
            // Options du modal « Modifier »
            'roles' => $this->roleOptions($request->user()),
            'statuses' => [
                ['value' => AccountStatus::Active->value,    'label' => 'Actif'],
                ['value' => AccountStatus::Suspended->value, 'label' => 'Suspendu'],
            ],
        ]);
    }

    public function edit(Request $request, User $personnel): Response
    {
        $this->authorizeCompany($request, $personnel);

        return Inertia::render('personnel/edit', [
            'member' => [
                'id' => $personnel->id,
                'uuid' => $personnel->uuid,
                'name' => $personnel->name,
                'phone' => $personnel->phone,
                'email' => $personnel->email,
                'role' => $personnel->role->value,
                'status' => $personnel->status->value,
            ],
            'roles' => $this->roleOptions($request->user()),
            'statuses' => [
                ['value' => AccountStatus::Active->value,    'label' => 'Actif'],
                ['value' => AccountStatus::Suspended->value, 'label' => 'Suspendu'],
            ],
        ]);
    }

    public function update(Request $request, User $personnel): RedirectResponse
    {
        $this->authorizeCompany($request, $personnel);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:255'],
            'role' => ['required', 'string', 'in:'.implode(',', array_column($this->manageableRoles($request->user()), 'value'))],
            'status' => ['required', 'string', 'in:'.implode(',', array_column(self::MANAGEABLE_STATUSES, 'value'))],
            'password' => ['nullable', 'confirmed', ...User::PROVISIONAL_PASSWORD_RULES],
        ]);

        if (empty($validated['phone']) && empty($validated['email'])) {
            return back()->withErrors(['phone' => 'Au moins un identifiant (téléphone ou e-mail) est requis.'])->withInput();
        }

        if ($errors = $this->identifierErrors($validated, $personnel)) {
            return back()->withErrors($errors)->withInput();
        }

        // Changer de rôle (hôtesse → superviseur…) compte dans une autre limite du forfait
        $limitKey = PlanUsage::keyForRole(Role::from($validated['role']));
        if ($limitKey && $limitKey !== PlanUsage::keyForRole($personnel->role)
            && ($message = PlanUsage::exceeded($request->user()->company, $limitKey))) {
            return back()->withErrors(['role' => $message])->withInput();
        }

        // Devenir gérant : au plus Company::MAX_MANAGERS gérants par entreprise
        if ($validated['role'] === Role::CompanyAdmin->value && ! $personnel->hasRole(Role::CompanyAdmin)
            && ($message = $request->user()->company->managersLimitReached($personnel))) {
            return back()->withErrors(['role' => $message])->withInput();
        }

        // Activer ou désactiver un compte : le gérant seul
        abort_if($validated['status'] !== $personnel->status->value && ! $request->user()->hasRole(Role::CompanyAdmin), 403);

        $personnel->fill([
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'email' => isset($validated['email']) ? strtolower($validated['email']) : null,
            'role' => $validated['role'],
            'status' => $validated['status'],
        ]);

        if (! empty($validated['password'])) {
            $personnel->password = Hash::make($validated['password']);
            $personnel->must_change_password = true;
        }

        $personnel->save();

        return redirect()->route('personnel.show', $personnel)
            ->with('success', 'Profil mis à jour.');
    }

    /**
     * Mot de passe oublié : remis par défaut (6 derniers chiffres du numéro). Le membre se connecte avec,
     * puis en choisit un nouveau.
     */
    public function resetPassword(Request $request, User $personnel): RedirectResponse
    {
        $this->authorizeCompany($request, $personnel);

        if ($personnel->defaultPassword() === null) {
            return back()->withErrors(['password' => 'Ce compte n’a pas de numéro de téléphone : modifiez son profil pour lui donner un mot de passe provisoire.']);
        }

        $personnel->resetToDefaultPassword();
        AuditLog::record('user.password_reset_default', $personnel);

        return back()->with('success', "Mot de passe remis par défaut : {$personnel->name} se connecte avec son numéro et les 6 derniers chiffres de ce numéro, puis en choisit un nouveau.");
    }

    /**
     * Supprimer un compte : le gérant seul. Le compte n'est pas effacé de la base (suppression douce) :
     * il ne peut plus se connecter et disparaît de l'entreprise, mais son historique est conservé.
     */
    public function destroy(Request $request, User $personnel): RedirectResponse
    {
        $this->authorizeCompany($request, $personnel);
        abort_unless($request->user()->hasRole(Role::CompanyAdmin), 403);

        $personnel->affectations()
            ->where('status', AffectationStatus::Active)
            ->update(['status' => AffectationStatus::Completed, 'ends_on' => now()->toDateString()]);

        $personnel->delete();

        return redirect()->route('personnel.index')
            ->with('success', 'Membre supprimé.');
    }

    private function authorizeCompany(Request $request, User $personnel): void
    {
        // Le gérant n'est géré par personne ; le superviseur ne gère que les hôtesses de ses sites
        abort_unless($personnel->isManageableBy($request->user()), 403);
    }

    /**
     * Erreurs si le téléphone ou l'e-mail est déjà pris par un autre compte.
     * Le téléphone est comparé sous sa forme normalisée, celle qui est enregistrée ;
     * les comptes supprimés comptent aussi, l'index unique les inclut.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string>
     */
    /**
     * Le compte supprimé de cette entreprise qui porte ces identifiants, s'il est le seul à les porter.
     * Null si aucun, s'il est encore actif, s'il appartient à une autre entreprise, ou si téléphone et
     * e-mail désignent deux comptes différents (le formulaire signale alors le conflit).
     *
     * @param  array<string, mixed>  $validated
     */
    private function returningMember(Company $company, array $validated): ?User
    {
        $phone = PhoneNumber::normalize($validated['phone'] ?? null);
        $email = isset($validated['email']) ? strtolower($validated['email']) : null;

        $matches = User::withTrashed()
            ->where(fn ($q) => $q
                ->when($phone !== null, fn ($w) => $w->orWhere('phone', $phone))
                ->when($email !== null, fn ($w) => $w->orWhere('email', $email)))
            ->get();

        $candidate = $matches->first();

        return $matches->count() === 1 && $candidate->trashed() && $candidate->company_id === $company->id
            && $candidate->anonymized_at === null
            ? $candidate
            : null;
    }

    private function identifierErrors(array $validated, ?User $ignore = null): array
    {
        $taken = fn (string $column, ?string $value) => $value !== null && User::withTrashed()
            ->where($column, $value)
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore->id))
            ->exists();

        return array_filter([
            'phone' => $taken('phone', PhoneNumber::normalize($validated['phone'] ?? null))
                ? 'Ce numéro est déjà utilisé par un autre compte.' : null,
            'email' => $taken('email', isset($validated['email']) ? strtolower($validated['email']) : null)
                ? 'Cette adresse e-mail est déjà utilisée par un autre compte.' : null,
        ]);
    }

    /**
     * Rôles que $viewer peut attribuer : le superviseur ne gère que des hôtesses.
     *
     * @return array<int, Role>
     */
    private function manageableRoles(User $viewer): array
    {
        return User::manageableRolesFor($viewer);
    }

    /** @return array<int, array{value: string, label: string}> */
    private function roleOptions(User $viewer): array
    {
        return array_map(
            fn (Role $r) => [
                'value' => $r->value,
                'label' => $r === Role::CompanyAdmin
                    ? 'Co-gérant (accès complet, '.Company::MAX_MANAGERS.' gérants au plus)'
                    : $r->label(),
            ],
            $this->manageableRoles($viewer),
        );
    }
}
