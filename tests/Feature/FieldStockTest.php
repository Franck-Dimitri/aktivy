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

    public function test_the_hostess_manages_the_stock_of_her_point_of_sale()
    {
        [, $agent, $site, $stock, $report] = $this->shift();

        // Nouveau produit : créé au catalogue et ajouté au magasin
        $this->actingAs($agent)->post(route('terrain.stock.store', $site), ['mode' => 'new', 'name' => 'Jus Top', 'unit' => 'bouteille', 'price' => 1000, 'current_stock' => 12])
            ->assertSessionHasNoErrors();
        $jus = SiteProduct::whereHas('product', fn ($q) => $q->where('name', 'Jus Top'))->firstOrFail();
        $this->assertSame(12, $jus->current_stock);
        $this->assertSame(2, $report->lines()->count());

        // Même nom : pas de doublon au catalogue
        $this->actingAs($agent)->post(route('terrain.stock.store', $site), ['mode' => 'new', 'name' => 'jus top', 'unit' => 'bouteille', 'current_stock' => 1])
            ->assertSessionHasErrors('product_id');
        $this->assertSame(1, Product::where('name', 'Jus Top')->count());

        $this->actingAs($agent)->patch(route('terrain.stock.update', $stock), ['current_stock' => 9])->assertSessionHasNoErrors();
        $this->assertSame(9, $stock->fresh()->current_stock);

        $this->actingAs($agent)->post(route('terrain.stock.restock', $stock), ['quantity' => 3])->assertSessionHasNoErrors();
        $this->assertSame(12, $stock->fresh()->current_stock);

        // Dans le rapport en cours (des ventes peuvent attendre sur le téléphone) : pas de retrait
        $this->actingAs($agent)->delete(route('terrain.stock.destroy', $jus))->assertSessionHasErrors('inventory');
        $this->assertNotNull(SiteProduct::find($jus->id));
    }

    public function test_the_hostess_removes_a_product_that_is_in_no_report()
    {
        [, $agent, $site] = $this->shift(checkIn: false);

        $this->actingAs($agent)->post(route('terrain.stock.store', $site), ['mode' => 'new', 'name' => 'Erreur', 'unit' => 'pièce', 'current_stock' => 2])
            ->assertSessionHasNoErrors();
        $added = SiteProduct::whereHas('product', fn ($q) => $q->where('name', 'Erreur'))->firstOrFail();

        $this->actingAs($agent)->delete(route('terrain.stock.destroy', $added))->assertSessionHasNoErrors();
        $this->assertNull(SiteProduct::find($added->id));
    }

    public function test_a_sold_product_can_not_be_removed_and_other_sites_are_off_limits()
    {
        [$manager, $agent, , $stock, $report] = $this->shift();
        $this->actingAs($agent)->post(route('terrain.report.submit', $report->visit), [
            'lines' => [['id' => $report->lines->first()->id, 'units_sold' => 2]],
        ])->assertSessionHasNoErrors();

        $this->actingAs($agent)->delete(route('terrain.stock.destroy', $stock))->assertSessionHasErrors('inventory');
        $this->assertNotNull($stock->fresh());

        $elsewhere = $manager->company->sites()->create(['name' => 'Bastos', 'type' => 'supermarche', 'city' => 'Yaoundé', 'created_by' => $manager->id]);
        $other = SiteProduct::create(['company_id' => $manager->company_id, 'site_id' => $elsewhere->id, 'product_id' => $stock->product_id, 'current_stock' => 4]);
        $this->actingAs($agent)->patch(route('terrain.stock.update', $other), ['current_stock' => 0])->assertForbidden();
        $this->actingAs($agent)->post(route('terrain.stock.store', $elsewhere), ['mode' => 'new', 'name' => 'X', 'unit' => 'pièce', 'current_stock' => 1])->assertForbidden();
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

        $this->actingAs($commercial)->get(route('commercial.stock'))->assertInertia(fn ($p) => $p
            ->has('sites.0.products', 2)->where('can_restock', true)->has('catalogue', 2));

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
