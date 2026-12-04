<?php

namespace App\Http\Controllers\Company;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\ActionPlan;
use App\Models\Affectation;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Plans d'action hebdomadaires des commerciaux, pour le gérant et les superviseurs : qui a envoyé
 * son plan, quels magasins sont prévus chaque jour. Le superviseur ne voit que les commerciaux qui
 * travaillent sur ses magasins.
 */
class ActionPlanController extends Controller
{
    public function index(Request $request): Response
    {
        $viewer = $request->user();
        $upcoming = ActionPlan::upcomingWeek();
        // Sans semaine choisie : la semaine à venir (celle des plans envoyés le samedi)
        $asked = $request->query('semaine');
        $week = is_string($asked) && $asked !== ''
            ? rescue(fn () => CarbonImmutable::parse($asked)->startOfWeek(), $upcoming, false)
            : $upcoming;
        if ($week->isAfter($upcoming)) {
            $week = $upcoming;
        }

        // Commerciaux visibles : tous pour le gérant, ceux qui partagent un magasin pour le superviseur
        $siteIds = $viewer->managedSiteIds();
        $commercials = User::where('company_id', $viewer->company_id)->where('role', Role::Commercial)
            ->where('status', AccountStatus::Active)
            ->when($siteIds !== null, fn ($q) => $q->whereIn('id', Affectation::whereIn('site_id', $siteIds)->ongoing()->select('user_id')))
            ->orderBy('name')->get(['id', 'name']);

        $plans = ActionPlan::whereIn('user_id', $commercials->pluck('id'))->whereDate('week_start', $week)
            ->whereNotNull('submitted_at')->get()->keyBy('user_id');
        $siteNames = Site::where('company_id', $viewer->company_id)
            ->whereIn('id', $plans->flatMap(fn (ActionPlan $p) => $p->siteIds())->unique())
            ->pluck('name', 'id');

        return Inertia::render('action-plans/index', [
            'week' => [
                'start' => $week->toDateString(),
                'label' => 'Semaine du '.$week->translatedFormat('j F').' au '.$week->addDays(5)->translatedFormat('j F Y'),
                'previous' => $week->subWeek()->toDateString(),
                'next' => $week->isBefore($upcoming) ? $week->addWeek()->toDateString() : null,
                'is_upcoming' => $week->equalTo($upcoming),
            ],
            'days' => collect(ActionPlan::DAYS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
            'commercials' => $commercials->map(function (User $c) use ($plans, $siteNames) {
                $plan = $plans->get($c->id);

                return [
                    'id' => $c->id,
                    'name' => $c->name,
                    'plan' => $plan ? [
                        'submitted_at' => $plan->submitted_at?->translatedFormat('l j F à H:i'),
                        'objectives' => $plan->objectives,
                        'visits' => collect($plan->days)->sum(fn ($d) => count($d['site_ids'] ?? [])),
                        'days' => collect(ActionPlan::DAYS)->mapWithKeys(fn ($label, $key) => [$key => [
                            'sites' => collect($plan->days[$key]['site_ids'] ?? [])->map(fn ($id) => $siteNames[$id] ?? null)->filter()->values(),
                            'note' => $plan->days[$key]['note'] ?? null,
                        ]]),
                    ] : null,
                ];
            }),
        ]);
    }
}
