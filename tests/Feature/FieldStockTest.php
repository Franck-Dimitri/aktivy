<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Enums\Plan;
use App\Models\DailyReport;
use App\Models\Product;
use App\Models\SiteProduct;
use App\Models\User;
use App\Notifications\LiveNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Stock géré par le gérant, l'hôtesse et le commercial, et rapport du jour qui suit en direct :
 * réassorts, corrections et produits ajoutés pendant le service comptent, le stock final reste juste.
 */
class FieldStockTest extends TestCase
{
    use RefreshDatabase;

    /** Un gérant, une hôtesse affectée à Akwa (Savon : 10) ; en service avec son rapport ouvert, sauf $checkIn = false. */
    private function shift(bool $checkIn = true): array
    {
        config(['inertia.ssr.enabled' => false]);
        $this->withoutVite();
        $manager = User::factory()->create();
        $manager->company->setPlan(Plan::Business);
        $agent = User::factory()->fieldAgent()->create(['company_id' => $manager->company_id]);
        $site = $manager->company->sites()->create(['name' => 'Akwa', 'type' => 'supermarche', 'city' => 'Douala', 'created_by' => $manager->id]);
        $product = $manager->company->products()->create(['name' => 'Savon', 'unit' => 'pièce', 'price' => 500]);
        $stock = SiteProduct::create(['company_id' => $manager->company_id, 'site_id' => $site->id, 'product_id' => $product->id, 'current_stock' => 10]);
        $affectation = $manager->company->affectations()->create([
            'site_id' => $site->id, 'user_id' => $agent->id, 'assigned_by' => $manager->id,
            'starts_on' => now()->toDateString(), 'status' => AffectationStatus::Active,
        ]);
        if (! $checkIn) {
            return [$manager, $agent, $site, $stock, null];
        }
        $this->actingAs($agent)->post(route('terrain.visit.store'), ['affectation_id' => $affectation->id]);

        return [$manager, $agent, $site, $stock, DailyReport::where('user_id', $agent->id)->with('lines')->firstOrFail()];
    }

    private function submitSales(User $agent, DailyReport $report, int $units, array $count = []): TestResponse
    {
        return $this->actingAs($agent)->post(route('terrain.report.submit', $report->visit), [
            'lines' => [['id' => $report->lines()->first()->id, 'units_sold' => $units, ...$count]],
        ]);
    }

    public function test_a_correction_during_the_shift_counts_in_the_open_report_and_the_stock_stays_right()
    {
        [$manager, $agent, $site, $stock, $report] = $this->shift();

        $this->actingAs($manager)->put(route('sites.inventory.update', [$site, $stock]), ['current_stock' => 15, 'alert_threshold' => 10, 'critical_threshold' => 5])
            ->assertSessionHasNoErrors();

        // L'écran de l'hôtesse reçoit les 5 unités en plus
        $this->actingAs($agent)->get(route('terrain.report.show', $report->visit))
            ->assertInertia(fn ($p) => $p->where('report.lines.0.opening_stock', 15));

        $this->actingAs($agent)->post(route('terrain.report.submit', $report->visit), [
            'lines' => [['id' => $report->lines->first()->id, 'units_sold' => 14]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $stock->fresh()->current_stock);
    }

    public function test_a_product_added_during_the_shift_enters_the_open_report()
    {
        [$manager, $agent, $site, , $report] = $this->shift();
        $biscuit = $manager->company->products()->create(['name' => 'Biscuit', 'unit' => 'paquet', 'price' => 200]);

        $this->actingAs($manager)->post(route('sites.inventory.store', $site), ['product_id' => $biscuit->id, 'current_stock' => 8, 'alert_threshold' => 3, 'critical_threshold' => 1])
            ->assertSessionHasNoErrors();

        $line = $report->lines()->where('product_name', 'Biscuit')->firstOrFail();
        $this->assertSame(8, $line->opening_stock);

        $this->actingAs($agent)->post(route('terrain.report.submit', $report->visit), [
            'lines' => [['id' => $line->id, 'units_sold' => 3]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(5, SiteProduct::where('product_id', $biscuit->id)->value('current_stock'));
    }

    /** Dix unités, quatre vendues et pas encore envoyées, six comptées en rayon : il en reste six après l'envoi. */
    public function test_a_count_after_unsent_sales_does_not_deduct_them_twice()
    {
        [, $agent, , $stock, $report] = $this->shift();

        $this->actingAs($agent)->patch(route('terrain.stock.update', $stock), ['current_stock' => 6, 'unsent_units' => 4])->assertSessionHasNoErrors();
        $this->assertSame(10, $stock->fresh()->current_stock);

        $this->submitSales($agent, $report, 4)->assertSessionHasNoErrors();
        $this->assertSame(6, $stock->fresh()->current_stock);
    }

    public function test_a_real_loss_is_removed_once_next_to_unsent_sales()
    {
        [$manager, $agent, $site, $stock, $report] = $this->shift();

        // 10 − 4 vendues − 1 cassée : 5 en rayon
        $this->actingAs($manager)->put(route('sites.inventory.update', [$site, $stock]), ['current_stock' => 5, 'unsent_units' => 4, 'alert_threshold' => 10, 'critical_threshold' => 5])
            ->assertSessionHasNoErrors();
        $this->submitSales($agent, $report, 4)->assertSessionHasNoErrors();

        $this->assertSame(5, $stock->fresh()->current_stock);
        $this->assertSame(5, $report->lines()->first()->closing_stock);
    }

    /** Correction faite sans connaître les ventes : l'hôtesse envoie quand même, et son comptage rétablit le stock. */
    public function test_a_lower_correction_never_blocks_the_report()
    {
        [$manager, $agent, $site, $stock, $report] = $this->shift();
        $this->actingAs($manager)->put(route('sites.inventory.update', [$site, $stock]), ['current_stock' => 3, 'alert_threshold' => 10, 'critical_threshold' => 5]);

        $this->actingAs($agent)->get(route('terrain.report.show', $report->visit))
            ->assertInertia(fn ($p) => $p->where('report.lines.0.opening_stock', 3)->where('report.lines.0.lowered', -7));

        // La limite reste celle du stock présent au départ
        $this->submitSales($agent, $report, 11)->assertSessionHasErrors('lines');
        $this->submitSales($agent, $report, 7, ['counted_stock' => 3, 'gap_reason' => 'Recompté'])->assertSessionHasNoErrors();

        $this->assertSame('submitted', $report->fresh()->status);
        $this->assertSame(3, $stock->fresh()->current_stock);
    }

    public function test_a_stale_correction_after_the_report_does_not_add_the_sales_back()
    {
        [, $agent, , $stock, $report] = $this->shift();
        $this->submitSales($agent, $report, 4)->assertSessionHasNoErrors();

        $this->actingAs($agent)->patch(route('terrain.stock.update', $stock), ['current_stock' => 6, 'unsent_units' => 4])->assertSessionHasNoErrors();
        $this->assertSame(6, $stock->fresh()->current_stock);
    }

    public function test_the_screens_know_the_unsent_sales()
    {
        [$manager, $agent, $site, , $report] = $this->shift();
        $line = $report->lines->first();
        $this->actingAs($agent)->put(route('terrain.report.update', $report->visit), ['lines' => [['id' => $line->id, 'units_sold' => 4]]])->assertSessionHasNoErrors();

        $this->actingAs($agent)->get(route('terrain.stock'))->assertInertia(fn ($p) => $p
            ->where('sites.0.products.0.unsent', 4)
            ->where('sites.0.products.0.own_line', ['id' => $line->id, 'visit' => $report->visit->uuid, 'units_sold' => 4])
            ->missing('catalogue'));
        $this->actingAs($manager)->get(route('sites.show', $site))->assertInertia(fn ($p) => $p->where('inventory.0.unsent_units', 4));

        $this->submitSales($agent, $report, 4);
        $this->actingAs($agent)->get(route('terrain.stock'))->assertInertia(fn ($p) => $p->where('sites.0.products.0.unsent', null));
    }

    /** L'hôtesse corrige et réassortit ; ajouter ou retirer un produit revient au gérant et au commercial. */
    public function test_the_hostess_corrects_and_restocks_but_does_not_add_or_remove_products()
    {
        [, $agent, $site, $stock] = $this->shift();

        $this->actingAs($agent)->patch(route('terrain.stock.update', $stock), ['current_stock' => 9])->assertSessionHasNoErrors();
        $this->assertSame(9, $stock->fresh()->current_stock);
        $this->actingAs($agent)->post(route('terrain.stock.restock', $stock), ['quantity' => 3])->assertSessionHasNoErrors();
        $this->assertSame(12, $stock->fresh()->current_stock);

        $this->assertFalse(Route::has('terrain.stock.store'));
        $this->assertFalse(Route::has('terrain.stock.destroy'));
        $new = ['mode' => 'new', 'name' => 'Jus Top', 'unit' => 'bouteille', 'current_stock' => 12];
        $this->actingAs($agent)->post(route('commercial.stock.store', $site), $new);
        $this->actingAs($agent)->delete(route('commercial.stock.destroy', $stock));
        $this->assertSame(0, Product::where('name', 'Jus Top')->count());
        $this->assertNotNull($stock->fresh());
    }

    public function test_a_sold_product_can_not_be_removed_and_other_sites_are_off_limits()
    {
        [$manager, $agent, $site, $stock, $report] = $this->shift();
        $this->actingAs($agent)->post(route('terrain.report.submit', $report->visit), [
            'lines' => [['id' => $report->lines->first()->id, 'units_sold' => 2]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($manager)->delete(route('sites.inventory.destroy', [$site, $stock]))->assertSessionHasErrors('inventory');
        $this->assertNotNull($stock->fresh());

        $elsewhere = $manager->company->sites()->create(['name' => 'Bastos', 'type' => 'supermarche', 'city' => 'Yaoundé', 'created_by' => $manager->id]);
        $other = SiteProduct::create(['company_id' => $manager->company_id, 'site_id' => $elsewhere->id, 'product_id' => $stock->product_id, 'current_stock' => 4]);
        $this->actingAs($agent)->patch(route('terrain.stock.update', $other), ['current_stock' => 0])->assertForbidden();
        $this->assertSame(4, $other->fresh()->current_stock);
    }

    public function test_the_commercial_manages_the_stock_of_the_portfolio_only()
    {
        [$manager, , $site, $stock] = $this->shift();
        $commercial = User::factory()->create(['company_id' => $manager->company_id, 'role' => 'commercial']);
        $manager->company->affectations()->create(['site_id' => $site->id, 'user_id' => $commercial->id, 'assigned_by' => $manager->id, 'starts_on' => now()->toDateString(), 'status' => AffectationStatus::Active]);
        $lait = $manager->company->products()->create(['name' => 'Lait', 'unit' => 'boîte', 'price' => 3200]);

        $this->actingAs($commercial)->post(route('commercial.stock.store', $site), ['mode' => 'existing', 'product_id' => $lait->id, 'current_stock' => 6])->assertSessionHasNoErrors();
        $this->actingAs($commercial)->patch(route('commercial.stock.update', $stock), ['current_stock' => 7])->assertSessionHasNoErrors();
        $this->assertSame(7, $stock->fresh()->current_stock);
        $this->assertSame(6, SiteProduct::where('product_id', $lait->id)->value('current_stock'));

        // Même nom qu'au catalogue : pas de doublon. Un produit d'aucun rapport se retire, pas celui d'un rapport ouvert.
        $this->actingAs($commercial)->post(route('commercial.stock.store', $site), ['mode' => 'new', 'name' => 'lait', 'unit' => 'boîte', 'current_stock' => 1])->assertSessionHasErrors('product_id');
        $this->assertSame(1, Product::whereRaw("LOWER(name) = 'lait'")->count());
        $this->actingAs($commercial)->delete(route('commercial.stock.destroy', $stock))->assertSessionHasErrors('inventory');
        $encre = $manager->company->products()->create(['name' => 'Encre', 'unit' => 'pièce', 'price' => 100]);
        $free = SiteProduct::create(['company_id' => $manager->company_id, 'site_id' => $site->id, 'product_id' => $encre->id, 'current_stock' => 2]);
        $this->actingAs($commercial)->delete(route('commercial.stock.destroy', $free))->assertSessionHasNoErrors();
        $this->assertNull(SiteProduct::find($free->id));

        $this->actingAs($commercial)->get(route('commercial.stock'))->assertInertia(fn ($p) => $p
            ->has('sites.0.products', 2)->where('can_restock', true)->has('catalogue', 3));

        $elsewhere = $manager->company->sites()->create(['name' => 'Bastos', 'type' => 'supermarche', 'city' => 'Yaoundé', 'created_by' => $manager->id]);
        $this->actingAs($commercial)->post(route('commercial.stock.store', $elsewhere), ['mode' => 'existing', 'product_id' => $lait->id, 'current_stock' => 1])->assertForbidden();
    }

    public function test_the_hostesses_and_managers_are_told_when_the_stock_changes()
    {
        [$manager, $agent, $site, $stock] = $this->shift();
        Notification::fake();

        $this->actingAs($manager)->put(route('sites.inventory.update', [$site, $stock]), ['current_stock' => 20, 'alert_threshold' => 10, 'critical_threshold' => 5]);
        Notification::assertSentTo($agent, LiveNotification::class, fn ($n) => $n->type === 'stock_updated');

        $this->actingAs($agent)->patch(route('terrain.stock.update', $stock), ['current_stock' => 18]);
        Notification::assertSentTo($manager, LiveNotification::class, fn ($n) => $n->type === 'stock_updated');
    }
}
