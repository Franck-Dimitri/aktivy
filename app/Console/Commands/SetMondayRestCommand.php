<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Company;
use App\Models\DailyReport;
use App\Models\User;
use App\Support\Targets\WeeklyTargets;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Mise en place des jours de repos : le lundi devient jour de repos des hôtesses, et leurs rapports
 * déjà faits depuis une date sont rangés à nouveau. Un lundi de repos travaillé compte alors pour la
 * semaine qui s'achevait (cf. WeeklyTarget::countsFor), avec le badge « Repos travaillé ».
 *
 * À lancer une fois, au déploiement de la fonction. Sans risque à relancer : une hôtesse déjà au repos
 * le lundi ne change pas. Ses autres jours de repos, s'il y en a, sont gardés.
 */
class SetMondayRestCommand extends Command
{
    protected $signature = 'motriks:repos-lundi
        {--entreprise= : Numéro ou nom exact d\'une entreprise (par défaut : toutes)}
        {--depuis= : Date AAAA-MM-JJ à partir de laquelle les rapports sont rangés à nouveau (par défaut : début de la semaine dernière)}
        {--simulation : Affiche ce qui serait fait, sans rien enregistrer}';

    protected $description = 'Met le lundi en jour de repos des hôtesses et range leurs ventes du lundi dans la semaine précédente';

    public function handle(): int
    {
        $company = null;
        if ($asked = $this->option('entreprise')) {
            $company = Company::query()->whereKey(ctype_digit((string) $asked) ? (int) $asked : 0)->orWhere('name', $asked)->first();
            if (! $company) {
                $this->error("Entreprise introuvable : « {$asked} ».");

                return self::FAILURE;
            }
        }

        try {
            $from = $this->option('depuis')
                ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('depuis'))
                : CarbonImmutable::now()->startOfWeek()->subWeek();
        } catch (\Throwable) {
            $from = false;
        }
        if (! $from) {
            $this->error('Date --depuis invalide : attendu AAAA-MM-JJ, par exemple 2026-12-07.');

            return self::FAILURE;
        }

        $hostesses = User::query()
            ->where('role', Role::FieldAgent)
            ->whereNotNull('company_id')
            ->when($company, fn ($q) => $q->where('company_id', $company->id))
            ->with('company:id,name')
            ->orderBy('company_id')->orderBy('name')
            ->get();

        $simulation = (bool) $this->option('simulation');
        $this->info(($simulation ? '[SIMULATION] ' : '')."Repos le lundi pour {$hostesses->count()} hôtesse(s), rapports rangés à nouveau depuis le {$from->toDateString()}.");

        $rows = [];
        $totalMoved = 0;
        foreach ($hostesses as $hostess) {
            $already = in_array(1, $hostess->restDays(), true);
            $mondays = DailyReport::where('user_id', $hostess->id)
                ->whereDate('report_date', '>=', $from->toDateString())
                ->get(['id', 'report_date'])
                ->filter(fn ($r) => $r->report_date->isMonday())
                ->count();

            $moved = 0;
            if (! $simulation) {
                $moved = DB::transaction(function () use ($hostess, $from) {
                    $hostess->rest_days = array_values(array_unique([1, ...$hostess->restDays()]));
                    $hostess->save();

                    return WeeklyTargets::regroupReports($hostess, $from);
                });
            }
            $totalMoved += $moved;

            $rows[] = [
                $hostess->company?->name ?? '—',
                $hostess->name,
                $already ? 'déjà' : 'ajouté',
                $mondays,
                $simulation ? '—' : $moved,
            ];
        }

        $this->table(['Entreprise', 'Hôtesse', 'Repos lundi', 'Rapports du lundi', 'Rapports déplacés'], $rows);
        $this->info($simulation
            ? 'Simulation terminée : rien n\'a été enregistré. Relancez sans --simulation pour appliquer.'
            : "Terminé : {$totalMoved} rapport(s) comptent maintenant pour la semaine précédente.");

        return self::SUCCESS;
    }
}
