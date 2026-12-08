<?php

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Jours de repos des hôtesses, fixés par le gérant ou leur superviseur (1 = lundi … 7 = dimanche).
 *
 * Une hôtesse peut venir travailler un jour de repos pour rattraper son objectif : ses ventes de ce
 * jour-là comptent alors pour la semaine qu'elle termine. Chaque rapport retient donc la semaine
 * d'objectif pour laquelle il compte (target_week, le lundi de cette semaine), et s'il a été fait
 * un jour de repos (on_rest_day). Les rapports existants comptent pour leur semaine de calendrier.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('rest_days')->nullable()->after('status');
        });

        Schema::table('daily_reports', function (Blueprint $table) {
            $table->date('target_week')->nullable()->after('report_date');
            $table->boolean('on_rest_day')->default(false)->after('target_week');
            $table->index(['user_id', 'target_week']);
        });

        // Semaine de calendrier des rapports déjà faits, jour par jour (une requête par date distincte)
        DB::table('daily_reports')->select('report_date')->distinct()->orderBy('report_date')
            ->pluck('report_date')
            ->each(fn ($date) => DB::table('daily_reports')->where('report_date', $date)->update([
                'target_week' => CarbonImmutable::parse($date)->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
            ]));

        // Au déploiement : l'étape suivante, à faire une fois (docs/deploiements/2026-12-jours-de-repos.md)
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln([
                '',
                '  <comment>ÉTAPE SUIVANTE OBLIGATOIRE (une seule fois) : jours de repos des hôtesses</comment>',
                '  Toutes les hôtesses passent au repos le lundi, et leurs ventes du lundi 7 décembre 2026',
                '  comptent pour la semaine précédente. Lancer, dans cet ordre :',
                '    php artisan motriks:repos-lundi --depuis=2026-12-07 --simulation',
                '    php artisan motriks:repos-lundi --depuis=2026-12-07',
                '  Ne rien modifier à la main en base. Détails : docs/deploiements/2026-12-jours-de-repos.md',
                '',
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('daily_reports', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'target_week']);
            $table->dropColumn(['target_week', 'on_rest_day']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('rest_days');
        });
    }
};
