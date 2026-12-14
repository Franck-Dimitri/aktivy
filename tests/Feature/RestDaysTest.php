<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Models\DailyReport;
use App\Models\ReminderLog;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\User;
use App\Models\WeeklyTarget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jours de repos des hôtesses : fixés par le gérant ou le superviseur. Une hôtesse qui vient
 * travailler un jour de repos en début de semaine (le lundi) rattrape l'objectif de la semaine
 * qui s'achève : ses ventes de ce jour-là comptent pour celle-ci, pas pour la nouvelle.
 */
class RestDaysTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $hostess;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        // Semaine du lundi 2 au dimanche 8 novembre 2026 ; le lundi suivant est le 9
        $this->travelTo(CarbonImmutable::parse('2026-11-04 10:00'));

        $this->manager = User::factory()->create();
        $this->hostess = User::factory()->fieldAgent()->create(['company_id' => $this->manager->company_id, 'name' => 'Awa']);
        // Sans jour de repos au départ : chaque test fixe les siens (une nouvelle hôtesse a le lundi d'office)
        $this->hostess->forceFill(['rest_days' => null])->saveQuietly();

        $this->site = $this->manager->company->sites()->create(['name' => 'Kalis Akwa', 'type' => 'autre', 'city' => 'Douala', 'created_by' => $this->manager->id]);
        $product = $this->manager->company->products()->create(['name' => 'Savon', 'unit' => 'pièce', 'price' => 500]);
        SiteProduct::create(['company_id' => $this->manager->company_id, 'site_id' => $this->site->id, 'product_id' => $product->id, 'current_stock' => 100]);

        $this->manager->company->affectations()->create([
            'site_id' => $this->site->id,
            'user_id' => $this->hostess->id,
            'assigned_by' => $this->manager->id,
            'starts_on' => '2026-10-01',
            'status' => AffectationStatus::Active,
        ]);
    }

    /** L'hôtesse prend son service, vend $sold savons à 500 et envoie son rapport. */
    private function work(int $sold): DailyReport
    {
        $this->actingAs($this->hostess)->post(route('terrain.visit.store'), [
            'affectation_id' => $this->hostess->affectations()->value('id'),
        ])->assertSessionHasNoErrors();

        $report = DailyReport::where('user_id', $this->hostess->id)->whereDate('report_date', today()->toDateString())->with('lines')->firstOrFail();
        $lines = [['id' => $report->lines->first()->id, 'units_sold' => $sold]];

        $this->actingAs($this->hostess)->post(route('terrain.report.submit', $report->visit), ['lines' => $lines])
            ->assertSessionHasNoErrors();
        // Fin de journée : elle quitte le point de vente
        $report->visit->update(['status' => 'completed', 'checked_out_at' => now()]);

        return $report->fresh();
    }

    /** Le gérant fixe les jours de repos depuis la fenêtre des objectifs de la semaine. */
    private function setRestDays(array $days): void
    {
        $this->actingAs($this->manager)->post(route('weekly-targets.store'), [
            'week_start' => WeeklyTarget::weekOf(now())->toDateString(),
            'targets' => [['user_id' => $this->hostess->id, 'amount' => null, 'rest_days' => $days]],
        ])->assertSessionHasNoErrors();
        $this->hostess->refresh();
    }

    public function test_a_leading_rest_day_counts_for_the_week_before()
    {
        $monday = CarbonImmutable::parse('2026-11-09');

        $this->assertSame('2026-11-02', WeeklyTarget::countsFor([1], $monday)['week']->toDateString());
        $this->assertTrue(WeeklyTarget::countsFor([1], $monday)['rest_day']);
        // Lundi et mardi de repos : le mardi aussi termine la semaine d'avant
        $this->assertSame('2026-11-02', WeeklyTarget::countsFor([1, 2], $monday->addDay())['week']->toDateString());
        // Repos en milieu de semaine : il reste dans sa semaine
        $this->assertSame('2026-11-09', WeeklyTarget::countsFor([1, 3], $monday->addDays(2))['week']->toDateString());
        $this->assertSame('2026-11-09', WeeklyTarget::countsFor([3], $monday->addDays(2))['week']->toDateString());
        // Jour de travail ordinaire, ou pas de repos fixé
        $this->assertFalse(WeeklyTarget::countsFor([1], $monday->addDay())['rest_day']);
        $this->assertSame('2026-11-09', WeeklyTarget::countsFor([], $monday)['week']->toDateString());
    }

    public function test_the_manager_sets_the_rest_days_and_sees_them_again()
    {
        $this->setRestDays([1]);

        $this->assertSame([1], $this->hostess->fresh()->restDays());
        $this->actingAs($this->manager)->getJson(route('weekly-targets.show'))
            ->assertOk()
            ->assertJsonPath('hostesses.0.rest_days', [1]);
    }

    public function test_a_hostess_must_keep_at_least_one_working_day()
    {
        $this->actingAs($this->manager)->post(route('weekly-targets.store'), [
            'week_start' => '2026-11-02',
            'targets' => [['user_id' => $this->hostess->id, 'rest_days' => [1, 2, 3, 4, 5, 6, 7]]],
        ])->assertSessionHasErrors('targets.0.rest_days');
    }

    public function test_working_on_a_monday_off_catches_up_the_week_that_ends()
    {
        $this->setRestDays([1]);
        WeeklyTarget::create(['company_id' => $this->hostess->company_id, 'user_id' => $this->hostess->id, 'week_start' => '2026-11-02', 'amount' => 5000]);

        // Mercredi : 3 000 sur 5 000
        $this->work(6);

        // Lundi de repos : elle vient rattraper, 2 500 de plus
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00'));
        $this->actingAs($this->hostess)->get(route('terrain.home'))
            ->assertInertia(fn ($page) => $page
                ->where('my_week_target.catch_up', true)
                ->where('my_week_target.week_end', '2026-11-08')
                ->where('my_week_target.actual', 3000));

        $report = $this->work(5);

        $this->assertTrue($report->on_rest_day);
        $this->assertSame('2026-11-02', $report->target_week->toDateString());

        // Objectif de la semaine passée atteint grâce au lundi : hôtesse et gérant prévenus
        $this->assertTrue(ReminderLog::where('key', "target-reached:week:{$this->hostess->id}:2026-11-02")->exists());

        // Le gérant voit la semaine passée atteinte, et rien encore pour la nouvelle
        $this->actingAs($this->manager)->get(route('reports.objectives', ['period' => 'last_week']))
            ->assertInertia(fn ($page) => $page
                ->where('overview.rows.0.actual', 5500)
                ->where('overview.rows.0.status', 'reached'));
        $this->actingAs($this->manager)->get(route('reports.objectives'))
            ->assertInertia(fn ($page) => $page->where('overview.rows.0.actual', 0));

        // Le rapport est signalé comme repos travaillé
        $this->actingAs($this->manager)->get(route('daily-reports.index', ['date' => '2026-11-09']))
            ->assertInertia(fn ($page) => $page
                ->where('reports.0.on_rest_day', true)
                ->where('reports.0.counts_for_week', '2026-11-02'));
    }

    public function test_without_rest_days_monday_counts_for_the_new_week()
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00'));
        $report = $this->work(2);

        $this->assertFalse($report->on_rest_day);
        $this->assertSame('2026-11-09', $report->target_week->toDateString());
    }

    public function test_setting_the_rest_day_afterwards_moves_this_mondays_report()
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00'));
        $report = $this->work(2);
        $this->assertSame('2026-11-09', $report->target_week->toDateString());

        // Le gérant fixe le lundi comme repos le jour même : le rapport rejoint la semaine passée
        $this->setRestDays([1]);

        $report->refresh();
        $this->assertTrue($report->on_rest_day);
        $this->assertSame('2026-11-02', $report->target_week->toDateString());
    }

    public function test_the_deployment_command_puts_everyone_at_rest_on_monday_and_moves_this_mondays_sales()
    {
        // Lundi 7 décembre : elle a travaillé ; déploiement le mardi 8
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00'));
        $monday = $this->work(4);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00'));
        $tuesday = $this->work(2);
        $this->assertSame('2026-12-07', $monday->fresh()->target_week->toDateString());

        // Simulation : rien ne change
        $this->artisan('motriks:repos-lundi', ['--depuis' => '2026-12-07', '--simulation' => true])->assertSuccessful();
        $this->assertSame([], $this->hostess->fresh()->restDays());

        $this->artisan('motriks:repos-lundi', ['--depuis' => '2026-12-07'])
            ->expectsOutputToContain('1 rapport(s) comptent maintenant pour la semaine précédente')
            ->assertSuccessful();

        $this->assertSame([1], $this->hostess->fresh()->restDays());
        $monday->refresh();
        $this->assertTrue($monday->on_rest_day);
        $this->assertSame('2026-11-30', $monday->target_week->toDateString());
        // Le mardi reste dans la nouvelle semaine
        $this->assertSame('2026-12-07', $tuesday->fresh()->target_week->toDateString());

        // Relancer ne change rien
        $this->artisan('motriks:repos-lundi', ['--depuis' => '2026-12-07'])
            ->expectsOutputToContain('0 rapport(s)')
            ->assertSuccessful();
    }

    public function test_the_deployment_command_refuses_an_unknown_company()
    {
        $this->artisan('motriks:repos-lundi', ['--entreprise' => 'Inconnue'])->assertFailed();
    }

    public function test_a_new_hostess_rests_on_monday()
    {
        // Sans jour de repos fourni (la fabrique de test en donne aucun, d'où le null)
        $new = User::factory()->fieldAgent()->create(['company_id' => $this->manager->company_id, 'rest_days' => null]);
        $this->assertSame([1], $new->restDays());

        // Un superviseur qui redevient hôtesse aussi ; un choix du responsable n'est jamais écrasé
        $promoted = User::factory()->create(['company_id' => $this->manager->company_id, 'role' => 'supervisor']);
        $this->assertSame([], $promoted->restDays());
        $promoted->update(['role' => 'field_agent']);
        $this->assertSame([1], $promoted->fresh()->restDays());

        $new->forceFill(['rest_days' => [3]])->save();
        $new->update(['name' => 'Autre']);
        $this->assertSame([3], $new->fresh()->restDays());
    }

    public function test_a_hostess_on_her_rest_day_is_not_listed_as_missing()
    {
        $this->setRestDays([3]);

        // Mercredi, jour de repos : elle n'a pas pointé, et c'est normal
        $this->actingAs($this->manager)->get(route('daily-reports.index'))
            ->assertInertia(fn ($page) => $page->has('missing', 0));
    }
}
