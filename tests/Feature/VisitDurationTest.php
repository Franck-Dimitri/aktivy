<?php

namespace Tests\Feature;

use App\Enums\AffectationStatus;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Durée d'une journée à la clôture : une journée oubliée puis clôturée des semaines plus tard
 * se clôture sans erreur, sans durée (elle fausserait les moyennes et dépassait la colonne).
 */
class VisitDurationTest extends TestCase
{
    use RefreshDatabase;

    private function checkedIn(): array
    {
        $this->withoutVite();
        $manager = User::factory()->create();
        $agent = User::factory()->fieldAgent()->create(['company_id' => $manager->company_id]);
        $site = $manager->company->sites()->create(['name' => 'Santa Lucia Essos', 'type' => 'supermarche', 'city' => 'Yaoundé', 'created_by' => $manager->id]);
        $affectation = $manager->company->affectations()->create([
            'site_id' => $site->id, 'user_id' => $agent->id, 'assigned_by' => $manager->id,
            'starts_on' => now()->toDateString(), 'status' => AffectationStatus::Active,
        ]);
        $this->actingAs($agent)->post(route('terrain.visit.store'), ['affectation_id' => $affectation->id])->assertSessionHasNoErrors();

        return [$agent, Visit::where('user_id', $agent->id)->sole()];
    }

    public function test_a_day_closed_the_same_evening_keeps_its_duration()
    {
        [$agent, $visit] = $this->checkedIn();
        $this->travel(9)->hours();

        $this->actingAs($agent)->patch(route('terrain.visit.checkout', $visit))->assertSessionHasNoErrors();

        $this->assertSame(540, $visit->fresh()->duration_minutes);
    }

    public function test_a_day_forgotten_for_weeks_closes_without_a_duration()
    {
        [$agent, $visit] = $this->checkedIn();
        // 49 jours : 70 560 minutes, au-delà de ce que la colonne pouvait contenir
        $this->travel(49)->days();

        $this->actingAs($agent)->patch(route('terrain.visit.checkout', $visit))->assertSessionHasNoErrors();

        $visit->refresh();
        $this->assertSame('completed', $visit->status->value);
        $this->assertNull($visit->duration_minutes);
        $this->assertNotNull($visit->checked_out_at);
    }
}
