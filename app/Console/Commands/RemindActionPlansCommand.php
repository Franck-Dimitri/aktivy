<?php

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\Module;
use App\Enums\Role;
use App\Models\ActionPlan;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;
use Illuminate\Console\Command;

/**
 * Le samedi : rappel aux commerciaux qui n'ont pas encore envoyé leur plan d'action de la semaine
 * suivante. Une seule fois par semaine (planifiée le samedi matin).
 */
class RemindActionPlansCommand extends Command
{
    protected $signature = 'plans:remind';

    protected $description = 'Rappelle aux commerciaux d\'envoyer leur plan d\'action de la semaine suivante';

    public function handle(): int
    {
        $week = ActionPlan::upcomingWeek();
        $sent = ActionPlan::whereDate('week_start', $week)->whereNotNull('submitted_at')->pluck('user_id');

        $commercials = User::where('role', Role::Commercial)->where('status', AccountStatus::Active)
            ->whereNotIn('id', $sent)
            ->with('company')->get()
            // Entreprise active avec l'espace terrain (le module des commerciaux)
            ->filter(fn (User $u) => $u->company?->isActive() && $u->company->hasModule(Module::Terrain));

        foreach ($commercials as $commercial) {
            Notify::send($commercial, LiveNotification::actionPlanReminder());
        }

        $this->info("{$commercials->count()} rappel(s) envoyé(s).");

        return self::SUCCESS;
    }
}
