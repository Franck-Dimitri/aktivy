<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Enums\Plan;
use App\Models\Company;
use App\Models\ControlVisit;
use App\Models\DailyReport;
use App\Models\DailyReportLine;
use App\Models\Site;
use App\Models\User;
use App\Models\Visit;
use App\Models\WeeklyTarget;
use App\Support\Reports\ActivityPeriod;
use App\Support\Reports\ActivityReport;
use App\Support\Reports\PersonalActivity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Rapports d'activité en PDF : celui de l'équipe (gérant, superviseur) et le sien (hôtesse, commercial).
 */
class ActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Africa/Douala';

    private User $manager;

    private Company $company;

    private Site $odza;

    private Site $mvan;

    private User $mahi;

    private User $sorelle;

    protected function setUp(): void
    {
        parent::setUp();

        // Lundi 28 décembre 2026, midi à Douala : la semaine de travail va du mardi 22 au lundi 28
        $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00', self::TZ));

        $this->manager = User::factory()->create();
        $this->company = $this->manager->company;
        $this->company->update(['timezone' => self::TZ]);
        $this->odza = $this->site('Santa Lucia Odza');
        $this->mvan = $this->site('Santa Lucia Mvan');

        $this->mahi = $this->hostess('Mahi Lagrâce', $this->odza);
        $this->sorelle = $this->hostess('Ottou Sorelle', $this->mvan);
    }

    private function site(string $name): Site
    {
        return $this->company->sites()->create(['name' => $name, 'type' => 'supermarche', 'city' => 'Yaoundé', 'created_by' => $this->manager->id]);
    }

    private function hostess(string $name, Site $site): User
    {
        $user = User::factory()->fieldAgent()->create(['company_id' => $this->company->id, 'name' => $name]);
        $this->company->affectations()->create(['site_id' => $site->id, 'user_id' => $user->id, 'assigned_by' => $this->manager->id, 'starts_on' => '2026-12-01', 'status' => AffectationStatus::Active]);

        return $user;
    }

    /** Une journée : pointage, puis rapport (envoyé ou non) avec ses ventes. */
    private function day(User $user, Site $site, string $in, ?string $out, int $revenue, string $status = 'submitted'): Visit
    {
        $visit = Visit::forceCreate([
            'company_id' => $this->company->id, 'site_id' => $site->id, 'user_id' => $user->id,
            'checked_in_at' => CarbonImmutable::parse($in, self::TZ)->utc(),
            'checked_out_at' => $out ? CarbonImmutable::parse($out, self::TZ)->utc() : null,
            'status' => $out ? 'completed' : 'in_progress',
        ]);
        $report = DailyReport::create([
            'company_id' => $this->company->id, 'site_id' => $site->id, 'user_id' => $user->id, 'visit_id' => $visit->id,
            'report_date' => CarbonImmutable::parse($in)->toDateString(), 'status' => $status,
            'submitted_at' => $status === 'submitted' ? now() : null,
        ]);
        DailyReportLine::create([
            'daily_report_id' => $report->id, 'product_name' => 'Kalis’s Vanille', 'unit' => 'pot', 'unit_price' => 1500,
            'opening_stock' => 50, 'single_units' => intdiv($revenue, 1500), 'units_sold' => intdiv($revenue, 1500),
            'closing_stock' => 50 - intdiv($revenue, 1500), 'revenue' => $revenue,
        ]);

        return $visit;
    }

    private function period(string $kind = 'week'): ActivityPeriod
    {
        return ActivityPeriod::fromRequest(request()->merge(['period' => $kind]), self::TZ);
    }

    public function test_the_work_week_runs_from_tuesday_to_monday()
    {
        foreach (['2026-12-22', '2026-12-25', '2026-12-28'] as $day) {
            $week = ActivityPeriod::week(CarbonImmutable::parse($day), self::TZ);
            $this->assertSame(['2026-12-22', '2026-12-28'], [$week->from->toDateString(), $week->to->toDateString()], $day);
        }

        $week = ActivityPeriod::week(CarbonImmutable::parse('2026-12-28'), self::TZ);
        $this->assertSame('semaine du mardi 22 au lundi 28 décembre 2026', $week->label());
        $this->assertSame('2026-12-15', $week->previous()->from->toDateString());
        $this->assertSame('2026-12-21', $week->targetWeek()->toDateString());

        $month = ActivityPeriod::month(CarbonImmutable::parse('2026-12-10'), self::TZ);
        $this->assertSame(['2026-12-01', '2026-12-31', 'décembre 2026'], [$month->from->toDateString(), $month->to->toDateString(), $month->label()]);
        $this->assertSame('2026-11-01', $month->previous()->from->toDateString());
    }

    public function test_the_team_report_tells_presence_sales_targets_and_what_to_follow()
    {
        WeeklyTarget::create(['company_id' => $this->company->id, 'user_id' => $this->mahi->id, 'week_start' => '2026-12-21', 'amount' => 100000]);
        $this->day($this->mahi, $this->odza, '2026-12-22 09:15', '2026-12-22 21:07', 13500);
        // Pointé pour envoyer le rapport : 3 minutes
        $this->day($this->mahi, $this->odza, '2026-12-27 21:00', '2026-12-27 21:03', 48000);
        // Clôturée le lendemain
        $this->day($this->mahi, $this->odza, '2026-12-24 11:00', '2026-12-25 07:00', 6000);
        // Rapport resté en brouillon : pas compté
        $this->day($this->mahi, $this->odza, '2026-12-26 11:00', '2026-12-26 19:00', 9000, 'draft');
        // Semaine d'avant, pour la comparaison
        $this->day($this->mahi, $this->odza, '2026-12-16 11:00', '2026-12-16 19:00', 30000);

        $data = (new ActivityReport($this->company, $this->period(), $this->manager))->build();

        $this->assertSame(67500.0, $data['totals']['revenue']);
        $this->assertSame(30000.0, $data['previous']['revenue']);
        $this->assertSame(2, $data['team']);
        $mahi = $data['hostesses']->firstWhere('name', 'Mahi Lagrâce');
        $this->assertSame([4, 67500.0, 100000, 68, 'Santa Lucia Odza'], [$mahi['days'], $mahi['revenue'], $mahi['target'], $mahi['progress'], $mahi['sites']]);
        $this->assertSame(['Ottou Sorelle'], $data['absent']->pluck('name')->all());
        $this->assertCount(1, $data['unsent']);
        $this->assertCount(1, $data['shortVisits']);
        $this->assertSame(3, $data['shortVisits'][0]['minutes']);
        $this->assertSame('2026-12-25', $data['lateClosures']->sole()['closed']->toDateString());
        $this->assertSame(['total' => 4, 'located' => 0], $data['gps']);
    }

    public function test_the_manager_downloads_the_team_report_for_a_week_a_month_or_free_dates()
    {
        $this->day($this->mahi, $this->odza, '2026-12-22 09:15', '2026-12-22 21:07', 13500);

        $this->pdf($this->actingAs($this->manager)->get(route('reports.activity')), 'activite-');
        $this->pdf($this->actingAs($this->manager)->get(route('reports.activity', ['period' => 'month', 'date' => '2026-11-15'])), '2026-11-01-au-2026-11-30');
        $this->pdf($this->actingAs($this->manager)->get(route('reports.activity', ['period' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-28'])), '2026-12-01-au-2026-12-28');

        $this->actingAs($this->manager)->get(route('reports.activity', ['period' => 'custom', 'from' => '2024-01-01', 'to' => '2026-12-28']))->assertStatus(422);
        $this->actingAs($this->manager)->get(route('reports.activity', ['period' => 'custom']))->assertSessionHasErrors('from');
    }

    public function test_a_supervisor_only_sees_the_hostesses_of_the_sites_followed()
    {
        $supervisor = User::factory()->supervisor()->create(['company_id' => $this->company->id]);
        $this->company->affectations()->create(['site_id' => $this->odza->id, 'user_id' => $supervisor->id, 'assigned_by' => $this->manager->id, 'starts_on' => '2026-12-01', 'status' => AffectationStatus::Active]);
        $this->day($this->mahi, $this->odza, '2026-12-22 09:15', '2026-12-22 21:07', 13500);
        $this->day($this->sorelle, $this->mvan, '2026-12-23 09:15', '2026-12-23 21:07', 99000);

        $data = (new ActivityReport($this->company, $this->period(), $supervisor))->build();

        $this->assertSame(['Mahi Lagrâce'], $data['hostesses']->pluck('name')->all());
        $this->assertSame(13500.0, $data['totals']['revenue']);
        $this->pdf($this->actingAs($supervisor)->get(route('reports.activity')), 'activite-');
    }

    public function test_the_hostess_and_the_commercial_download_their_own_report()
    {
        $this->day($this->mahi, $this->odza, '2026-12-22 09:15', '2026-12-22 21:07', 13500);
        $data = (new PersonalActivity($this->mahi, $this->period()))->build();
        $this->assertSame([1, 13500.0, 712], [$data['daysWorked'], $data['totals']['revenue'], $data['minutes']]);

        $this->pdf($this->actingAs($this->mahi)->get(route('terrain.activity.pdf')), 'activite-mahi-lagrace-2026-12-22-au-2026-12-28');
        $this->actingAs($this->mahi)->get(route('reports.activity'))->assertForbidden();

        $commercial = User::factory()->create(['company_id' => $this->company->id, 'role' => 'commercial', 'name' => 'Armel Sikati']);
        $this->company->affectations()->create(['site_id' => $this->odza->id, 'user_id' => $commercial->id, 'assigned_by' => $this->manager->id, 'starts_on' => '2026-12-01', 'status' => AffectationStatus::Active]);
        $this->company->affectations()->create(['site_id' => $this->mvan->id, 'user_id' => $commercial->id, 'assigned_by' => $this->manager->id, 'starts_on' => '2026-12-01', 'status' => AffectationStatus::Active]);
        ControlVisit::create(['company_id' => $this->company->id, 'site_id' => $this->odza->id, 'user_id' => $commercial->id, 'checked_in_at' => CarbonImmutable::parse('2026-12-23 10:00', self::TZ), 'checked_out_at' => CarbonImmutable::parse('2026-12-23 10:40', self::TZ), 'status' => 'completed']);

        $data = (new PersonalActivity($commercial, $this->period()))->build();
        $this->assertSame([1, 1, 2, 40, ['Santa Lucia Mvan']], [$data['passages']->count(), $data['stores'], $data['portfolio'], $data['minutes'], $data['notVisited']->all()]);
        $this->pdf($this->actingAs($commercial)->get(route('commercial.activity.pdf', ['period' => 'month'])), 'activite-armel-sikati-2026-12-01-au-2026-12-31');

        $team = (new ActivityReport($this->company, $this->period(), $this->manager))->build();
        $this->assertSame(1, $team['commercials']->firstWhere('name', 'Armel Sikati')['passages']);
    }

    public function test_the_activity_reports_come_with_the_reporting_module()
    {
        $this->company->setPlan(Plan::Starter);

        $this->withoutVite();
        $this->actingAs($this->manager->fresh())->get(route('reports.activity'))->assertInertia(fn ($page) => $page->component('module-locked'));
        $this->actingAs($this->mahi->fresh())->get(route('terrain.activity.pdf'))->assertInertia(fn ($page) => $page->component('module-locked'));
    }

    private function pdf(TestResponse $response, string $name): void
    {
        $response->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString($name, (string) $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }
}
