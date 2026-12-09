<?php

namespace Tests\Feature;

use App\Models\Affectation;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pas de lien vers une page « Accès non autorisé » : un nom de membre n'est un lien que vers une fiche
 * que l'utilisateur peut ouvrir, et Modifier / Supprimer n'apparaissent que là où l'action est permise.
 */
class ForbiddenLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $supervisor;

    private User $colleague;

    private User $hostess;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->manager = User::factory()->create();
        $company = ['company_id' => $this->manager->company_id];
        $this->supervisor = User::factory()->supervisor()->create($company);
        $this->colleague = User::factory()->supervisor()->create($company);
        $this->hostess = User::factory()->fieldAgent()->create($company);
        $this->site = $this->manager->company->sites()->create(['name' => 'Akwa', 'type' => 'autre', 'city' => 'Douala', 'created_by' => $this->manager->id]);

        // Deux superviseurs et une hôtesse sur le même point de vente
        foreach ([$this->supervisor, $this->colleague, $this->hostess] as $member) {
            $this->actingAs($this->manager)->post(route('affectations.store'), [
                'user_id' => $member->id,
                'site_ids' => [$this->site->id],
                'starts_on' => today()->toDateString(),
            ])->assertSessionHasNoErrors();
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function props(User $viewer, string $url, string $key): array
    {
        $rows = [];
        $this->actingAs($viewer)->get($url)->assertOk()
            ->assertInertia(function ($page) use ($key, &$rows) {
                $rows = data_get($page->toArray()['props'], $key);
            });

        return $rows;
    }

    /** Chaque lien affiché ouvre bien la fiche, et chaque fiche refusée n'a pas de lien. */
    private function assertLinksOpen(User $viewer, array $rows, string $uuidKey, string $flagKey): void
    {
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $status = $this->actingAs($viewer)->get(route('personnel.show', $row[$uuidKey]))->getStatusCode();
            $this->assertSame($row[$flagKey] ? 200 : 403, $status, "Lien vers la fiche de {$row[$uuidKey]}");
        }
    }

    public function test_the_supervisor_only_sees_links_and_actions_he_is_allowed_to_use_on_assignments()
    {
        $rows = collect($this->props($this->supervisor, route('affectations.index'), 'affectations.data'))->keyBy('agent_id');

        // Sa propre affectation et celle d'un collègue superviseur : ni fiche, ni modification
        foreach ([$this->supervisor, $this->colleague] as $member) {
            $this->assertFalse($rows[$member->id]['agent_can_open']);
            $this->assertFalse($rows[$member->id]['can_edit']);
        }
        $this->assertTrue($rows[$this->hostess->id]['agent_can_open']);
        $this->assertTrue($rows[$this->hostess->id]['can_edit']);
        $this->assertLinksOpen($this->supervisor, $rows->all(), 'agent_uuid', 'agent_can_open');

        // Les boutons cachés correspondent bien à des actions refusées
        foreach ($rows as $row) {
            $edit = $this->actingAs($this->supervisor)->get(route('affectations.edit', $row['uuid']))->getStatusCode();
            $this->assertSame($row['can_edit'] ? 200 : 403, $edit);
        }
        $colleagueAffectation = Affectation::where('user_id', $this->colleague->id)->first();
        $this->actingAs($this->supervisor)->delete(route('affectations.destroy', $colleagueAffectation))->assertForbidden();
    }

    public function test_the_manager_keeps_every_link_and_action()
    {
        $rows = $this->props($this->manager, route('affectations.index'), 'affectations.data');

        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertTrue($row['agent_can_open']);
            $this->assertTrue($row['can_edit']);
        }
        $this->assertLinksOpen($this->manager, $rows, 'agent_uuid', 'agent_can_open');
    }

    public function test_the_point_of_sale_team_only_links_to_profiles_the_viewer_can_open()
    {
        $url = route('sites.show', $this->site);

        $team = collect($this->props($this->supervisor, $url, 'affectations'))->keyBy('agent_id');
        $this->assertFalse($team[$this->colleague->id]['can_edit']);
        $this->assertTrue($team[$this->hostess->id]['can_edit']);
        $this->assertLinksOpen($this->supervisor, $team->all(), 'agent_uuid', 'agent_can_open');
        $this->assertLinksOpen($this->supervisor, $this->props($this->supervisor, $url, 'hostess_history'), 'agent_uuid', 'agent_can_open');

        $this->assertLinksOpen($this->manager, $this->props($this->manager, $url, 'hostess_history'), 'agent_uuid', 'agent_can_open');
    }

    public function test_the_accountant_sees_names_without_links()
    {
        $accountant = User::factory()->accountant()->create(['company_id' => $this->manager->company_id]);

        $history = $this->props($accountant, route('sites.show', $this->site), 'hostess_history');
        $this->assertCount(3, $history);
        $this->assertFalse(collect($history)->contains('agent_can_open', true));
    }
}
