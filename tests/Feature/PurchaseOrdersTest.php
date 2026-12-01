<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Notifications\PurchaseOrderSent;
use App\Notifications\ReminderNotification;
use App\Support\Reminders\ReminderEngine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bons de commande : demandés à l'hôtesse quand le stock passe sous son seuil, envoyés au gérant,
 * automatiques sans réponse, puis livrés.
 */
class PurchaseOrdersTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $hostess;

    private Site $site;

    private SiteProduct $vanille;

    private SiteProduct $sweet;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Douala'));

        $this->manager = User::factory()->create();
        $this->manager->company->forceFill(['reminder_settings' => ['purchase_orders' => true, 'purchase_orders_hours' => 24]])->save();
        $this->hostess = User::factory()->fieldAgent()->create(['company_id' => $this->manager->company_id, 'name' => 'Awa']);
        $this->site = $this->manager->company->sites()->create(['name' => 'Mokolo', 'type' => 'autre', 'city' => 'Yaoundé', 'created_by' => $this->manager->id]);
        $this->assign($this->hostess, $this->site);
        $this->vanille = $this->stock('Vanille', 3);
        $this->sweet = $this->stock('Sweet', 40);
    }

    private function assign(User $user, Site $site): void
    {
        $user->company->affectations()->create(['site_id' => $site->id, 'user_id' => $user->id, 'assigned_by' => $this->manager->id, 'starts_on' => '2026-11-01', 'status' => AffectationStatus::Active]);
    }

    private function stock(string $name, int $current): SiteProduct
    {
        $product = $this->manager->company->products()->create(['name' => $name, 'unit' => 'boîte', 'price' => 1500, 'is_active' => true, 'created_by' => $this->manager->id]);

        return SiteProduct::create(['company_id' => $this->manager->company_id, 'site_id' => $this->site->id, 'product_id' => $product->id, 'current_stock' => $current, 'alert_threshold' => 10, 'critical_threshold' => 5]);
    }

    private function runAt(string $at): void
    {
        $time = CarbonImmutable::parse($at, 'Africa/Douala');
        $this->travelTo($time);
        (new ReminderEngine)->run($time);
    }

    private function reminders(User $to, string $type): int
    {
        return Notification::sent($to, ReminderNotification::class)->filter(fn ($n) => $n->type === $type)->count();
    }

    public function test_a_low_stock_asks_the_hostess_once_and_only_for_low_products()
    {
        $this->runAt('2026-12-01 10:00');
        $this->runAt('2026-12-01 10:01');

        $order = PurchaseOrder::sole();
        $this->assertSame('pending', $order->status);
        $this->assertSame(['Vanille'], $order->lines->pluck('product_name')->all());
        $this->assertSame(17, $order->lines[0]->suggested); // 2 × 10 − 3
        $this->assertSame(1, $this->reminders($this->hostess, 'purchase_order_requested'));
        Notification::assertNotSentTo($this->manager, PurchaseOrderSent::class);
    }

    public function test_nothing_happens_when_the_company_has_not_enabled_it()
    {
        $this->manager->company->forceFill(['reminder_settings' => ['purchase_orders' => false]])->save();
        $this->runAt('2026-12-01 10:00');

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_the_hostess_sends_her_quantities_to_the_manager_with_a_one_week_deadline()
    {
        $this->runAt('2026-12-01 10:00');
        $this->actingAs($this->hostess)->get(route('terrain.orders.index'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('terrain/commandes')->where('sites.0.products.0.suggested', 17));

        $this->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 25, $this->sweet->id => 4], 'notes' => 'Urgent'])
            ->assertSessionHasNoErrors();

        $order = PurchaseOrder::sole();
        $this->assertSame(['sent', 'BC-2026-0001', false, '2026-12-08'], [$order->status, $order->number, $order->is_automatic, $order->due_on->toDateString()]);
        $this->assertSame(29, (int) $order->lines()->sum('quantity'));
        Notification::assertSentTo($this->manager, PurchaseOrderSent::class);

        // Pas de nouvelle demande, ni d'envoi automatique, tant que le bon est en cours
        $this->runAt('2026-12-02 12:00');
        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_an_empty_order_is_refused()
    {
        $this->actingAs($this->hostess)->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 0]])
            ->assertSessionHasErrors('quantities');
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_without_an_answer_the_order_leaves_automatically_after_a_reminder()
    {
        $this->runAt('2026-12-01 10:00');
        $this->runAt('2026-12-01 20:59');
        $this->assertSame(0, $this->reminders($this->hostess, 'purchase_order_reminder'));
        $this->runAt('2026-12-02 08:00');
        $this->assertSame(1, $this->reminders($this->hostess, 'purchase_order_reminder'));
        Notification::assertNotSentTo($this->manager, PurchaseOrderSent::class);

        $this->runAt('2026-12-02 10:00');
        $order = PurchaseOrder::sole();
        $this->assertTrue($order->is_automatic);
        $this->assertSame(17, $order->lines()->sole()->quantity);
        Notification::assertSentToTimes($this->manager, PurchaseOrderSent::class, 1);
    }

    public function test_an_automatic_order_is_dropped_when_the_stock_is_back()
    {
        $this->runAt('2026-12-01 10:00');
        $this->vanille->update(['current_stock' => 50]);
        $this->runAt('2026-12-02 10:00');

        $this->assertSame(0, PurchaseOrder::count());
        Notification::assertNotSentTo($this->manager, PurchaseOrderSent::class);
    }

    public function test_a_site_without_a_hostess_orders_right_away()
    {
        $this->hostess->affectations()->delete();
        $this->runAt('2026-12-01 10:00');

        $this->assertTrue(PurchaseOrder::sole()->is_automatic);
        Notification::assertSentToTimes($this->manager, PurchaseOrderSent::class, 1);
    }

    public function test_the_delivery_adds_to_the_stock_once_and_a_late_one_is_reported_once()
    {
        $this->actingAs($this->hostess)->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 25]]);
        $order = PurchaseOrder::sole();

        $this->runAt('2026-12-08 12:00');
        $this->assertSame(0, $this->reminders($this->manager, 'purchase_order_late'));
        $this->runAt('2026-12-09 12:00');
        $this->runAt('2026-12-09 12:01');
        $this->assertSame(1, $this->reminders($this->manager, 'purchase_order_late'));

        $line = $order->lines()->sole();
        foreach ([1, 2] as $ignored) {
            $this->actingAs($this->manager)->post(route('purchase-orders.deliver', $order), ['delivered' => [$line->id => 20]])->assertRedirect();
        }
        $this->assertSame(23, $this->vanille->fresh()->current_stock);
        $this->assertSame(1, StockMovement::where('type', StockMovement::RESTOCK)->count());
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_a_cancelled_order_is_not_asked_again_for_three_days()
    {
        $this->runAt('2026-12-01 10:00');
        $this->actingAs($this->manager)->post(route('purchase-orders.cancel', PurchaseOrder::sole()))->assertRedirect();

        $this->runAt('2026-12-03 10:00');
        $this->assertSame(1, PurchaseOrder::count());
        $this->runAt('2026-12-04 10:01');
        $this->assertSame(2, PurchaseOrder::count());
    }

    public function test_the_pdf_is_generated_and_joined_to_the_email()
    {
        $this->actingAs($this->hostess)->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 25]]);
        $order = PurchaseOrder::sole();

        $response = $this->actingAs($this->manager)->get(route('purchase-orders.pdf', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());

        $mail = (new PurchaseOrderSent($order))->toMail($this->manager);
        $this->assertSame('bc-2026-0001-mokolo.pdf', $mail->rawAttachments[0]['name']);
    }

    public function test_a_product_without_a_price_can_be_ordered()
    {
        $this->vanille->product->update(['price' => null]);
        $this->runAt('2026-12-01 10:00');
        $this->runAt('2026-12-02 10:00');

        $this->actingAs($this->manager)->get(route('purchase-orders.pdf', PurchaseOrder::sole()))->assertOk();
    }

    public function test_it_is_on_by_default()
    {
        $this->manager->company->forceFill(['reminder_settings' => null])->save();
        $this->runAt('2026-12-01 10:00');

        $this->assertSame(1, PurchaseOrder::count());
    }

    public function test_a_photographed_paper_order_answers_the_request_and_reaches_the_manager()
    {
        Storage::fake('local');
        $this->runAt('2026-12-01 10:00');
        $this->actingAs($this->hostess)->post(route('terrain.orders.paper'), ['site' => $this->site->uuid, 'photos' => [UploadedFile::fake()->image('p1.jpg'), UploadedFile::fake()->image('p2.jpg')]])
            ->assertSessionHasNoErrors();

        $order = PurchaseOrder::sole();
        $this->assertSame(['sent', true, false, 'BC-2026-0001'], [$order->status, $order->is_paper, $order->is_automatic, $order->number]);
        $this->assertSame(2, $order->photos()->count());
        $this->assertSame(0, (int) $order->lines()->sum('quantity'));
        Storage::disk('local')->assertExists($order->photos()->first()->path);
        Notification::assertSentToTimes($this->manager, PurchaseOrderSent::class, 1);

        // Ni nouvelle demande ni bon automatique pour ce produit ; un autre qui baisse est demandé
        $this->runAt('2026-12-03 10:00');
        $this->assertSame(1, PurchaseOrder::count());
        $this->sweet->update(['current_stock' => 2]);
        $this->runAt('2026-12-03 10:01');
        $this->assertSame(['Sweet'], PurchaseOrder::where('status', 'pending')->sole()->lines->pluck('product_name')->all());

        // À la livraison, les quantités reçues se saisissent produit par produit
        $line = $order->lines()->where('product_name', 'Vanille')->sole();
        $this->actingAs($this->manager)->post(route('purchase-orders.deliver', $order), ['delivered' => [$line->id => 12]]);
        $this->assertSame(15, $this->vanille->fresh()->current_stock);

        $this->get(route('purchase-orders.pdf', $order))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_photo_can_be_added_to_a_sent_order_up_to_four()
    {
        Storage::fake('local');
        $this->actingAs($this->hostess)->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 25]]);
        $order = PurchaseOrder::sole();

        $this->post(route('terrain.orders.photos', $order), ['photos' => [UploadedFile::fake()->image('a.jpg')]])->assertSessionHasNoErrors();
        $this->assertSame(1, Notification::sent($this->manager, LiveNotification::class)->filter(fn ($n) => $n->type === 'purchase_order_photo')->count());
        $this->post(route('terrain.orders.photos', $order), ['photos' => array_fill(0, 4, UploadedFile::fake()->image('b.jpg'))])->assertSessionHasErrors('photos');
        $this->post(route('terrain.orders.photos', $order), ['photos' => [UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]])->assertSessionHasErrors('photos.0');
        $this->assertSame(1, $order->photos()->count());
        $this->assertSame(25, (int) $order->lines()->sum('quantity'));
    }

    public function test_only_the_site_team_and_its_managers_see_the_photo()
    {
        Storage::fake('local');
        $this->actingAs($this->hostess)->post(route('terrain.orders.paper'), ['site' => $this->site->uuid, 'photos' => [UploadedFile::fake()->image('a.jpg')]]);
        $photo = PurchaseOrder::sole()->photos()->sole();
        $colleague = User::factory()->fieldAgent()->create(['company_id' => $this->manager->company_id]);

        $this->get(route('purchase-order-photos.show', $photo))->assertOk();
        $this->actingAs($this->manager)->get(route('purchase-order-photos.show', $photo))->assertOk();
        $this->actingAs($colleague)->get(route('purchase-order-photos.show', $photo))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('purchase-order-photos.show', $photo))->assertForbidden();
        $this->actingAs($colleague)->post(route('terrain.orders.paper'), ['site' => $this->site->uuid, 'photos' => [UploadedFile::fake()->image('a.jpg')]])->assertNotFound();
    }

    public function test_access_is_limited_to_the_site_and_the_company()
    {
        $this->actingAs($this->hostess)->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 25]]);
        $order = PurchaseOrder::sole();
        $colleague = User::factory()->fieldAgent()->create(['company_id' => $this->manager->company_id]);
        $stranger = User::factory()->create();

        $this->actingAs($colleague)->get(route('terrain.orders.pdf', $order))->assertNotFound();
        $this->actingAs($colleague)->post(route('terrain.orders.store'), ['site' => $this->site->uuid, 'quantities' => [$this->vanille->id => 5]])->assertNotFound();
        $this->actingAs($stranger)->get(route('purchase-orders.pdf', $order))->assertNotFound();
        $this->actingAs($stranger)->post(route('purchase-orders.deliver', $order), ['delivered' => []])->assertNotFound();
        $this->actingAs($stranger)->post(route('purchase-orders.cancel', $order))->assertNotFound();
        $this->actingAs($this->hostess)->get(route('purchase-orders.index'))->assertForbidden();
        $this->assertSame('sent', $order->fresh()->status);
    }
}
