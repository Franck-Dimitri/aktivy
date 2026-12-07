<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Enums\Plan;
use App\Models\Company;
use App\Models\ControlVisit;
use App\Models\DailyReport;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Notifications\PurchaseOrderSent;
use App\Support\Stock\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Profil commercial, lot 3 : inventaire, correction du stock, ventes du jour, hors ligne, réassort, droits. */
class CommercialInventoryTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $manager;

    private User $commercial;

    private User $hostess;

    private Site $site;

    private SiteProduct $lait;

    private SiteProduct $savon;

    private ControlVisit $visit;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        Notification::fake();
        $this->travelTo(today()->setTime(9, 0));
        $this->company = Company::factory()->create();
        $this->company->setPlan(Plan::Business);
        $this->manager = $this->member('company_admin');
        $this->commercial = $this->member('commercial');
        $this->hostess = $this->member('field_agent');
        $this->site = $this->site('Magasin A');
        foreach ([$this->commercial, $this->hostess] as $user) {
            $this->assign($user, $this->site);
        }
        $this->lait = $this->stock($this->site, 'Lait', 50);
        $this->savon = $this->stock($this->site, 'Savon', 20);
        $this->visit = $this->visit($this->site);
    }

    private function member(string $role): User
    {
        return User::factory()->create(['company_id' => $this->company->id, 'role' => $role]);
    }

    private function site(string $name): Site
    {
        return $this->company->sites()->create(['name' => $name, 'type' => 'supermarche', 'city' => 'Douala', 'latitude' => 4.05, 'longitude' => 9.70, 'created_by' => $this->manager->id]);
    }

    private function assign(User $user, Site $site): void
    {
        $this->company->affectations()->create(['user_id' => $user->id, 'site_id' => $site->id, 'status' => AffectationStatus::Active, 'assigned_by' => $this->manager->id, 'starts_on' => today()->subDays(5)->toDateString()]);
    }

    private function stock(Site $site, string $name, int $current): SiteProduct
    {
        $product = $this->company->products()->create(['name' => $name, 'unit' => 'boîte', 'price' => 1000, 'is_active' => true, 'created_by' => $this->manager->id]);

        return SiteProduct::create(['company_id' => $this->company->id, 'site_id' => $site->id, 'product_id' => $product->id, 'current_stock' => $current, 'alert_threshold' => 10, 'critical_threshold' => 5]);
    }

    private function visit(Site $site): ControlVisit
    {
        return ControlVisit::create(['company_id' => $this->company->id, 'site_id' => $site->id, 'user_id' => $this->commercial->id, 'checked_in_at' => now()]);
    }

    private function inventory(array $lines, array $with = [], ?User $as = null)
    {
        return $this->actingAs(($as ?? $this->commercial)->fresh())->post("/commercial/visites/{$this->visit->uuid}/inventaire", ['uuid' => (string) Str::uuid(), 'lines' => $lines, ...$with]);
    }

    /** Service de l'hôtesse commencé : rapport en brouillon avec le stock d'ouverture. */
    private function shift(): DailyReport
    {
        $this->actingAs($this->hostess->fresh());
        $visit = $this->company->visits()->create(['site_id' => $this->site->id, 'user_id' => $this->hostess->id, 'checked_in_at' => now(), 'status' => 'in_progress',
            'affectation_id' => $this->hostess->affectations()->first()->id]);
        $report = DailyReport::create(['company_id' => $this->company->id, 'site_id' => $this->site->id, 'user_id' => $this->hostess->id, 'visit_id' => $visit->id, 'report_date' => today(), 'status' => 'draft']);
        foreach ([$this->lait, $this->savon] as $s) {
            $report->lines()->create(['site_product_id' => $s->id, 'product_name' => $s->product->name, 'unit' => 'boîte', 'unit_price' => 1000, 'opening_stock' => $s->current_stock, 'units_sold' => 0, 'closing_stock' => $s->current_stock, 'revenue' => 0]);
        }

        return $report;
    }

    private function submit(DailyReport $report, int $sold, ?int $counted = null)
    {
        $line = $report->lines()->where('site_product_id', $this->lait->id)->first();
        $other = $report->lines()->where('site_product_id', $this->savon->id)->first();

        return $this->actingAs($this->hostess->fresh())->post(route('terrain.report.submit', $report->visit), ['lines' => [
            ['id' => $line->id, 'units_sold' => $sold] + ($counted !== null ? ['counted_stock' => $counted] : []),
            ['id' => $other->id, 'units_sold' => 0],
        ]]);
    }

    public function test_the_count_corrects_the_stock_and_leaves_a_trace()
    {
        $this->inventory([['id' => $this->lait->id, 'counted' => 44], ['id' => $this->savon->id, 'counted' => 20]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(44, $this->lait->fresh()->current_stock);
        $this->assertSame(20, $this->savon->fresh()->current_stock);
        $movement = StockMovement::sole();
        $this->assertSame(['count', -6, 44, $this->commercial->id], [$movement->type, $movement->quantity, $movement->stock_after, $movement->user_id]);
        $this->assertSame(2, StockCount::sole()->lines()->count());
        Notification::assertSentTo($this->manager, LiveNotification::class, fn ($n) => $n->type === 'stock_count_alert');
        Notification::assertNotSentTo($this->commercial, LiveNotification::class, fn ($n) => $n->type === 'stock_count_alert');
    }

    public function test_a_small_gap_does_not_alert()
    {
        $this->inventory([['id' => $this->lait->id, 'counted' => 48]]);

        $this->assertSame(48, $this->lait->fresh()->current_stock);
        Notification::assertNotSentTo($this->manager, LiveNotification::class);
    }

    public function test_the_same_count_sent_twice_is_recorded_once()
    {
        $uuid = (string) Str::uuid();
        $this->inventory([['id' => $this->lait->id, 'counted' => 40]], ['uuid' => $uuid]);
        StockLedger::move($this->lait->id, 12, StockMovement::RESTOCK);
        $this->inventory([['id' => $this->lait->id, 'counted' => 40]], ['uuid' => $uuid])->assertSessionHasNoErrors();

        $this->assertSame(52, $this->lait->fresh()->current_stock);
        $this->assertSame(1, StockCount::count());
    }

    public function test_sales_of_the_day_are_not_deducted_twice()
    {
        $report = $this->shift();
        $this->travel(2)->hours();

        // 50 au départ, 8 vendues : 42 attendues, 40 comptées
        $this->inventory([['id' => $this->lait->id, 'counted' => 40, 'sold' => 8]])->assertSessionHasNoErrors();
        $this->assertSame(-2, StockCountLine::sole()->gap);
        $this->assertSame(48, $this->lait->fresh()->current_stock);

        // Le soir : 12 vendues en tout, l'hôtesse compte 36. Aucun nouvel écart.
        $this->travel(6)->hours();
        $this->submit($report, 12, 36)->assertSessionHasNoErrors();

        $line = $report->lines()->where('site_product_id', $this->lait->id)->first();
        $this->assertSame([0, 36], [$line->stock_gap, $line->closing_stock]);
        $this->assertSame(36, $this->lait->fresh()->current_stock);
    }

    public function test_a_lower_count_never_blocks_the_hostess_report()
    {
        $report = $this->shift();
        $this->inventory([['id' => $this->lait->id, 'counted' => 5]]);

        $this->submit($report, 12)->assertSessionHasNoErrors();
        $this->assertSame('submitted', $report->fresh()->status);
        $this->assertSame(0, $this->lait->fresh()->current_stock);
    }

    public function test_the_report_page_shows_the_corrected_stock()
    {
        $report = $this->shift();
        $this->inventory([['id' => $this->lait->id, 'counted' => 45]]);

        $this->actingAs($this->hostess->fresh())->get(route('terrain.report.show', $report->visit))->assertOk()
            ->assertInertia(fn ($page) => $page->where('report.lines.0.restocked', -5)->where('report.lines.0.inventory', -5));
    }

    public function test_the_next_shift_opens_with_the_counted_stock()
    {
        $this->inventory([['id' => $this->lait->id, 'counted' => 31]]);
        $this->lait->refresh();

        $this->assertSame(31, (int) $this->shift()->lines()->where('site_product_id', $this->lait->id)->value('opening_stock'));
    }

    public function test_an_offline_count_received_later_takes_the_stock_of_its_hour()
    {
        $counted = now()->toIso8601String();
        $this->travel(3)->hours();
        StockLedger::move($this->lait->id, 24, StockMovement::RESTOCK);

        $this->inventory([['id' => $this->lait->id, 'counted' => 47]], ['counted_at' => $counted])->assertSessionHasNoErrors();

        $line = StockCountLine::sole();
        $this->assertSame([50, -3, true], [$line->stock_before, $line->gap, $line->applied]);
        $this->assertSame(71, $this->lait->fresh()->current_stock);
    }

    public function test_an_offline_count_never_overrides_a_more_recent_one()
    {
        $counted = now()->toIso8601String();
        $this->travel(3)->hours();
        StockLedger::set($this->lait, 45, StockMovement::ADJUSTMENT, $this->manager);

        $this->inventory([['id' => $this->lait->id, 'counted' => 47]], ['counted_at' => $counted])->assertSessionHasNoErrors();

        $this->assertFalse(StockCountLine::sole()->applied);
        $this->assertSame(45, $this->lait->fresh()->current_stock);
    }

    public function test_two_offline_counts_sent_together_keep_the_last()
    {
        $first = now()->toIso8601String();
        $second = now()->addMinutes(10)->toIso8601String();
        $this->travel(3)->hours();

        $this->inventory([['id' => $this->lait->id, 'counted' => 30]], ['counted_at' => $first]);
        $this->travel(1)->seconds();
        $this->inventory([['id' => $this->lait->id, 'counted' => 48]], ['counted_at' => $second]);

        $this->assertSame(48, $this->lait->fresh()->current_stock);
        $this->assertSame(18, StockCountLine::latest('id')->first()->gap);
    }

    public function test_a_restock_request_sends_a_purchase_order_in_the_commercial_name()
    {
        $this->inventory([['id' => $this->savon->id, 'counted' => 4], ['id' => $this->lait->id, 'counted' => 50]], ['restock' => true])->assertSessionHasNoErrors();

        $order = PurchaseOrder::sole();
        $this->assertSame([PurchaseOrder::SENT, $this->commercial->id, false], [$order->status, $order->user_id, (bool) $order->is_automatic]);
        $this->assertSame([$this->savon->id], $order->lines()->pluck('site_product_id')->all());
        $this->assertSame(16, (int) $order->lines()->value('quantity'));
        Notification::assertSentTo($this->manager, PurchaseOrderSent::class);

        // Rien n'est redemandé tant que le bon n'est pas livré
        $this->inventory([['id' => $this->savon->id, 'counted' => 4]], ['restock' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_no_restock_without_asking()
    {
        $this->inventory([['id' => $this->savon->id, 'counted' => 4]]);
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_only_the_products_of_the_visited_store_count()
    {
        $other = $this->stock($this->site('Magasin B'), 'Thé', 30);

        $this->inventory([['id' => $other->id, 'counted' => 1]])->assertStatus(422);
        $this->inventory([['id' => $other->id, 'counted' => 1], ['id' => $this->lait->id, 'counted' => 50]])->assertSessionHasNoErrors();
        $this->assertSame(30, $other->fresh()->current_stock);
        $this->assertSame(1, StockCountLine::count());
        $this->inventory([])->assertSessionHasErrors('lines');
        $this->inventory([['id' => $this->lait->id, 'counted' => -1]])->assertSessionHasErrors('lines.0.counted');
    }

    public function test_only_the_commercial_of_the_visit_can_count()
    {
        $this->inventory([['id' => $this->lait->id, 'counted' => 1]], as: $this->member('commercial'))->assertNotFound();
        $this->inventory([['id' => $this->lait->id, 'counted' => 1]], as: $this->hostess)->assertForbidden();
        $this->inventory([['id' => $this->lait->id, 'counted' => 1]], as: $this->manager)->assertForbidden();
        $this->assertSame(50, $this->lait->fresh()->current_stock);
    }

    public function test_the_tour_lists_products_without_their_stock()
    {
        $report = $this->shift();
        $report->lines()->where('site_product_id', $this->lait->id)->update(['units_sold' => 7]);

        $this->actingAs($this->commercial->fresh())->get('/commercial')->assertOk()->assertInertia(fn ($page) => $page
            ->has('sites.0.products', 2)
            ->where('sites.0.products.0.name', 'Lait')->where('sites.0.products.0.sold', 7)
            ->missing('sites.0.products.0.stock')
            ->where('sites.0.hostesses.0.report_sent', false));

        $this->inventory([['id' => $this->lait->id, 'counted' => 40], ['id' => $this->savon->id, 'counted' => 20]]);
        $this->actingAs($this->commercial->fresh())->get('/commercial')->assertInertia(fn ($page) => $page
            ->where('current.inventory', ['products' => 2, 'gaps' => 1]));
        $this->visit($this->site);
        $this->get('/commercial/visites')->assertOk()->assertInertia(fn ($page) => $page->has('visits.data', 2));
    }

    public function test_managers_see_the_gaps_of_their_stores_only()
    {
        $this->inventory([['id' => $this->lait->id, 'counted' => 40], ['id' => $this->savon->id, 'counted' => 22]]);
        $far = $this->site('Magasin B');
        $tea = $this->stock($far, 'Thé', 30);
        $this->visit = $this->visit($far);
        $this->inventory([['id' => $tea->id, 'counted' => 25]]);
        $supervisor = $this->member('supervisor');
        $this->assign($supervisor, $this->site);

        $this->actingAs($this->manager->fresh())->get('/controles/inventaires')->assertOk()->assertInertia(fn ($page) => $page
            ->component('controls/inventories')->has('counts.data', 2)
            ->where('summary.missing', 15)->where('summary.missing_value', 15000)->where('summary.gaps', 3)
            ->where('by_product.0.name', 'Lait')->where('by_product.0.gap', -10));
        $this->get('/controles/inventaires?produit=Thé')->assertInertia(fn ($page) => $page->has('counts.data', 1));

        $this->actingAs($supervisor->fresh())->get('/controles/inventaires')->assertInertia(fn ($page) => $page
            ->has('counts.data', 1)->where('summary.missing', 10)->has('options.sites', 1));
        $this->actingAs($this->commercial->fresh())->get('/controles/inventaires')->assertForbidden();
        $this->actingAs($this->hostess->fresh())->get('/controles/inventaires')->assertForbidden();

        $foreign = User::factory()->create();
        $this->actingAs($foreign)->get('/controles/inventaires')->assertInertia(fn ($page) => $page->has('counts.data', 0));
    }
}
