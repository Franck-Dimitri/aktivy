<?php

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\Plan;
use App\Enums\Role;
use App\Models\Company;
use App\Notifications\PlanExpiring;
use App\Support\Notifications\Notify;
use Illuminate\Console\Command;

/**
 * Prévient le gérant 7, 3 et 1 jours avant la fin de son forfait ou de son essai (et 30 jours avant, hors essai),
 * puis le lendemain, quand l'entreprise est passée en Motriks Starter.
 */
class NotifyModuleExpiryCommand extends Command
{
    protected $signature = 'subscriptions:reminders';

    protected $description = 'Prévient les gérants dont le forfait arrive à échéance';

    private const DAYS_BEFORE = [30, 7, 3, 1];

    public function handle(): int
    {
        $sent = 0;

        $grace = (int) config('plans.grace_days');

        // Le lendemain de l'échéance, puis à la fin de la tolérance (forfaits payés)
        foreach (array_unique([...self::DAYS_BEFORE, -1, -1 - $grace]) as $days) {
            $companies = Company::query()
                ->where('plan', '!=', Plan::Starter->value)
                ->whereDate('plan_ends_on', today()->addDays($days)->toDateString())
                // Suite déjà payée : rien à rappeler
                ->whereNull('next_plan')
                ->when($days < -1, fn ($q) => $q->where('plan_trial', false))
                // Un essai dure 30 jours : le rappel à 30 jours partirait le jour même de son début
                ->when($days === 30, fn ($q) => $q->where('plan_trial', false))
                ->with('users')
                ->get();

            foreach ($companies as $company) {
                $admins = $company->users->where('role', Role::CompanyAdmin)->where('status', AccountStatus::Active);

                if ($admins->isNotEmpty()) {
                    Notify::send($admins, new PlanExpiring($company->plan->label(), $days, $company->plan_ends_on->format('d/m/Y'), (bool) $company->plan_trial, $company->inGrace() ? $company->graceEndsOn()->format('d/m/Y') : null));
                    $sent++;
                }
            }
        }

        $this->info("{$sent} rappel(s) envoyé(s).");

        return self::SUCCESS;
    }
}
