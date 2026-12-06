<?php

namespace App\Http\Controllers\Commercial;

use App\Http\Controllers\Controller;
use App\Models\ActionPlan;
use App\Models\Site;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Plan d'action hebdomadaire du commercial : pour la semaine suivante, les magasins de son portefeuille
 * qu'il prévoit de visiter jour par jour, et ses objectifs. Envoyé à ses responsables (idéalement le
 * samedi), modifiable tant que la semaine n'a pas commencé.
 */
class ActionPlanController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $request->user();
        $week = ActionPlan::upcomingWeek();
        $plan = ActionPlan::where('user_id', $user->id)->whereDate('week_start', $week)->first();

        return Inertia::render('commercial/plan', [
            'week' => [
                'start' => $week->toDateString(),
                'label' => 'Semaine du '.$week->translatedFormat('j F').' au '.$week->addDays(5)->translatedFormat('j F Y'),
                'days' => collect(ActionPlan::DAYS)->map(fn (string $label, string $key) => [
                    'key' => $key,
                    'label' => $label,
                    'date' => $week->addDays(array_search($key, array_keys(ActionPlan::DAYS), true))->translatedFormat('j M'),
                ])->values(),
            ],
            'sites' => Site::whereIn('id', $user->managedSiteIds() ?? [])->orderBy('name')->get(['id', 'name', 'city']),
            'plan' => $plan ? $this->present($plan) : null,
            'history' => ActionPlan::where('user_id', $user->id)->whereDate('week_start', '<', $week)
                ->whereNotNull('submitted_at')->latest('week_start')->limit(8)->get()
                ->map(fn (ActionPlan $p) => $this->present($p)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $portfolio = $user->managedSiteIds() ?? [];
        $week = ActionPlan::upcomingWeek();

        $rules = ['objectives' => ['nullable', 'string', 'max:2000'], 'days' => ['required', 'array']];
        foreach (array_keys(ActionPlan::DAYS) as $day) {
            $rules["days.{$day}"] = ['nullable', 'array'];
            $rules["days.{$day}.site_ids"] = ['nullable', 'array', 'max:20'];
            // Seulement les magasins de son portefeuille
            $rules["days.{$day}.site_ids.*"] = ['integer', Rule::in($portfolio)];
            $rules["days.{$day}.note"] = ['nullable', 'string', 'max:300'];
        }
        $data = $request->validate($rules, [
            'days.*.site_ids.*.in' => 'Ce magasin n’est pas dans votre portefeuille.',
        ]);

        $days = collect(ActionPlan::DAYS)->mapWithKeys(fn ($label, $key) => [$key => [
            'site_ids' => collect($data['days'][$key]['site_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'note' => trim((string) ($data['days'][$key]['note'] ?? '')) ?: null,
        ]])->all();

        if (collect($days)->every(fn ($d) => $d['site_ids'] === [] && $d['note'] === null) && blank($data['objectives'] ?? null)) {
            return back()->withErrors(['days' => 'Prévoyez au moins un magasin ou un objectif pour la semaine.']);
        }

        // whereDate : la colonne peut être stockée avec une heure (00:00:00) selon la base
        $plan = ActionPlan::where('user_id', $user->id)->whereDate('week_start', $week)->first()
            ?? new ActionPlan(['user_id' => $user->id, 'week_start' => $week]);
        abort_if($plan->exists && ! $plan->isEditable(), 422, 'Cette semaine a commencé : son plan ne peut plus être modifié.');
        $updated = $plan->submitted_at !== null;

        $plan->fill([
            'company_id' => $user->company_id,
            'days' => $days,
            'objectives' => trim((string) ($data['objectives'] ?? '')) ?: null,
            'submitted_at' => CarbonImmutable::now(),
        ])->save();

        // Ses responsables : le gérant, et les superviseurs des magasins prévus
        $plan->setRelation('author', $user);
        Notify::send(Notify::siteManagers($user->company_id, $plan->siteIds() ?: $portfolio), LiveNotification::actionPlanSubmitted($plan, $updated));

        return back()->with('success', $updated ? 'Plan d’action mis à jour et renvoyé.' : 'Plan d’action envoyé à votre responsable.');
    }

    /** @return array<string, mixed> */
    private function present(ActionPlan $plan): array
    {
        return [
            'uuid' => $plan->uuid,
            'week_start' => $plan->week_start->toDateString(),
            'week_label' => 'Semaine du '.$plan->week_start->translatedFormat('j F Y'),
            'days' => $plan->days,
            'objectives' => $plan->objectives,
            'submitted_at' => $plan->submitted_at?->translatedFormat('l j F à H:i'),
            'editable' => $plan->isEditable(),
            'visits' => collect($plan->days)->sum(fn ($d) => count($d['site_ids'] ?? [])),
        ];
    }
}
