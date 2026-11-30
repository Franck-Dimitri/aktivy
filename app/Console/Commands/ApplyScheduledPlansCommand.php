<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Support\Payments\ActivateSubscription;
use Illuminate\Console\Command;

/** Forfaits payés d'avance dont la date est arrivée. Les 3 jours de tolérance couvrent un retard de cette tâche. */
class ApplyScheduledPlansCommand extends Command
{
    protected $signature = 'subscriptions:apply-scheduled';

    protected $description = 'Active les forfaits déjà payés qui démarrent à la fin du forfait en cours';

    public function handle(ActivateSubscription $activate): int
    {
        $applied = Company::whereNotNull('next_plan')->get()->filter(fn (Company $c) => $activate->applyScheduled($c))->count();
        $this->info("{$applied} forfait(s) activé(s).");

        return self::SUCCESS;
    }
}
