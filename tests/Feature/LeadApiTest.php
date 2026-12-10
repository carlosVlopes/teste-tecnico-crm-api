<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LeadApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-Api-Key', 'test-key');
    }

    /**
     * Simula as tabelas de apoio do CRM central (origens e status do funil),
     * consultadas pelo StoreLeadRequest na validação.
     */
    private function fakeCrmLookups()
    {
        Http::fake([
            '*/sources' => Http::response([
                'data' => [
                    ['code' => 'WEBSITE', 'label' => 'Site'],
                    ['code' => 'INSTAGRAM', 'label' => 'Instagram'],
                    ['code' => 'WHATSAPP', 'label' => 'WhatsApp'],
                ],
            ]),
            '*/statuses' => Http::response([
                'data' => [
                    ['code' => 'NEW', 'label' => 'Novo', 'order' => 1, 'final' => false],
                    ['code' => 'CONTACTED', 'label' => 'Contatado', 'order' => 2, 'final' => false],
                    ['code' => 'QUALIFIED', 'label' => 'Qualificado', 'order' => 3, 'final' => false],
                    ['code' => 'PROPOSAL', 'label' => 'Proposta enviada', 'order' => 4, 'final' => false],
                    ['code' => 'WON', 'label' => 'Ganho', 'order' => 5, 'final' => true],
                    ['code' => 'LOST', 'label' => 'Perdido', 'order' => 6, 'final' => true],
                ],
            ]),
        ]);
    }

    public function test_post_routes_are_blocked_when_api_key_is_not_configured()
    {
        config(['app.api_key' => null]);

        $response = $this->withHeaders(['X-Api-Key' => ''])
            ->postJson('/api/leads', [
                'name' => 'Sem Chave',
                'email' => 'sem.chave@example.com',
                'source' => 'WEBSITE',
            ]);

        $response->assertStatus(401);
    }

    public function test_can_list_leads()
    {
        Lead::factory()->count(3)->create();

        $response = $this->getJson('/api/leads');

        $response->assertStatus(200);
        $response->assertJsonCount(3, 'data');
    }

    public function test_list_leads_is_paginated_like_crm_central()
    {
        Lead::factory()->count(60)->create();

        $response = $this->getJson('/api/leads');

        $response->assertStatus(200);
        $response->assertJsonCount(50, 'data');
        $response->assertJsonPath('meta', [
            'current_page' => 1,
            'per_page' => 50,
            'total' => 60,
            'last_page' => 2,
        ]);
        $response->assertJsonPath('total', 60);
        $response->assertJsonStructure(['data', 'meta', 'total', 'summary']);
    }

    public function test_list_leads_accepts_page_and_per_page()
    {
        Lead::factory()->count(5)->create();

        $response = $this->getJson('/api/leads?per_page=2&page=3');

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('meta.current_page', 3);
        $response->assertJsonPath('meta.per_page', 2);
        $response->assertJsonPath('meta.last_page', 3);
    }

    public function test_list_leads_breaks_created_at_ties_by_id_across_pages()
    {
        // Mesmo created_at em todos: sem desempate por id a ordem entre páginas não é garantida
        $ids = Lead::factory()->count(5)->create(['created_at' => now()])->pluck('id');

        $pages = collect([1, 2, 3])
            ->flatMap(fn ($page) => $this->getJson("/api/leads?per_page=2&page={$page}")->json('data.*.id'));

        $this->assertSame($ids->sortDesc()->values()->all(), $pages->all());
    }

    /**
     * @dataProvider perPageProvider
     */
    public function test_list_leads_normalizes_per_page_like_crm_central($perPage, int $expected)
    {
        Lead::factory()->create();

        $response = $this->getJson('/api/leads?per_page=' . $perPage);

        $response->assertStatus(200);
        $response->assertJsonPath('meta.per_page', $expected);
    }

    public function perPageProvider(): array
    {
        return [
            'acima do máximo' => [500, 100],
            'zero' => [0, 50],
            'texto' => ['abc', 50],
            'negativo' => [-5, 1],
        ];
    }

    public function test_list_leads_invalid_page_falls_back_to_first_page()
    {
        Lead::factory()->count(3)->create();

        $response = $this->getJson('/api/leads?page=abc');

        $response->assertStatus(200);
        $response->assertJsonCount(3, 'data');
        $response->assertJsonPath('meta.current_page', 1);
    }

    public function test_list_leads_page_beyond_last_returns_empty_data()
    {
        Lead::factory()->count(3)->create();

        $response = $this->getJson('/api/leads?page=99');

        $response->assertStatus(200);
        $response->assertJsonCount(0, 'data');
        $response->assertJsonPath('meta.current_page', 99);
        $response->assertJsonPath('meta.total', 3);
        $response->assertJsonPath('meta.last_page', 1);
    }

    public function test_list_leads_meta_total_respects_filters()
    {
        Lead::factory()->count(3)->create(['status' => 'WON']);
        Lead::factory()->count(2)->create(['status' => 'NEW']);

        $response = $this->getJson('/api/leads?status=WON&per_page=2');

        $response->assertJsonCount(2, 'data');
        $response->assertJsonPath('meta.total', 3);
        $response->assertJsonPath('meta.last_page', 2);
    }

    public function test_can_filter_leads_by_status()
    {
        Lead::factory()->count(2)->create(['status' => 'QUALIFIED']);
        Lead::factory()->count(3)->create(['status' => 'NEW']);

        $response = $this->getJson('/api/leads?status=QUALIFIED');

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data');
    }

    public function test_can_filter_leads_by_status_and_source()
    {
        Lead::factory()->create(['status' => 'QUALIFIED', 'source' => 'INSTAGRAM']);
        Lead::factory()->create(['status' => 'QUALIFIED', 'source' => 'WEBSITE']);
        Lead::factory()->create(['status' => 'NEW', 'source' => 'INSTAGRAM']);

        $response = $this->getJson('/api/leads?status=QUALIFIED&source=INSTAGRAM');

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
    }

    public function test_can_search_leads()
    {
        $this->searchableLead('João Pereira', 'lead1@example.com', 'Loja 1');
        $this->searchableLead('Maria Souza', 'lead2@example.com', 'Loja 2');

        $response = $this->getJson('/api/leads?search=João');

        $response->assertStatus(200);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.name', 'João Pereira');
    }

    public function test_search_matches_name_email_or_company()
    {
        $this->searchableLead('Ana Quasimodo', 'ana@example.com', 'Loja A');
        $this->searchableLead('Bruno Lima', 'bruno.quasimodo@example.com', 'Loja B');
        $this->searchableLead('Carla Rocha', 'carla@example.com', 'Quasimodo & Filhos');
        $this->searchableLead('Diego Alves', 'diego@example.com', 'Loja D');

        $response = $this->getJson('/api/leads?search=Quasimodo');

        $response->assertJsonCount(3, 'data');
        $response->assertJsonPath('meta.total', 3);
    }

    public function test_search_does_not_override_status_and_source_filters()
    {
        $byName = $this->searchableLead('Ana Quasimodo', 'ana@example.com', 'Loja A', 'WON', 'WEBSITE');
        $byEmail = $this->searchableLead('Diego Alves', 'quasimodo@example.com', 'Loja D', 'WON', 'WEBSITE');
        $this->searchableLead('Bruno Quasimodo', 'bruno@example.com', 'Loja B', 'NEW', 'WEBSITE');
        $this->searchableLead('Carla Quasimodo', 'carla@example.com', 'Loja C', 'WON', 'INSTAGRAM');
        $this->searchableLead('Eva Rocha', 'eva@example.com', 'Loja E', 'WON', 'WEBSITE');
        // Bate pela empresa, mas o status e a source são outros: o OR solto trazia este lead
        $this->searchableLead('Fabio Nunes', 'fabio@example.com', 'Quasimodo Ltda', 'LOST', 'INSTAGRAM');

        $response = $this->getJson('/api/leads?status=WON&source=WEBSITE&search=Quasimodo');

        $response->assertJsonPath('meta.total', 2);
        $this->assertEqualsCanonicalizing([$byName->id, $byEmail->id], $response->json('data.*.id'));
    }

    /**
     * Fixa todos os campos que a busca lê: a factory usa pt_BR e pode gerar o termo buscado por acaso.
     */
    private function searchableLead(string $name, string $email, string $company, string $status = 'NEW', string $source = 'WEBSITE'): Lead
    {
        return Lead::factory()->create(compact('name', 'email', 'company', 'status', 'source'));
    }

    public function test_empty_filters_are_ignored()
    {
        Lead::factory()->count(3)->create();

        $response = $this->getJson('/api/leads?status=&source=');

        $response->assertJsonCount(3, 'data');
    }

    public function test_can_show_lead()
    {
        $lead = Lead::factory()->create();

        $response = $this->getJson('/api/leads/' . $lead->id);

        $response->assertStatus(200);
        $response->assertJsonFragment(['email' => $lead->email]);
    }

    public function test_show_returns_404_when_lead_does_not_exist()
    {
        $response = $this->getJson('/api/leads/999');

        $response->assertStatus(404);
    }

    public function test_can_create_lead()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Carlos Lima',
            'email' => 'carlos.lima@example.com',
            'phone' => '(11) 91234-5678',
            'company' => 'Empresa Teste',
            'source' => 'WEBSITE',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('leads', [
            'email' => 'carlos.lima@example.com',
            'phone' => '11912345678',
        ]);
    }

    public function test_create_lead_requires_name()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'email' => 'sem.nome@example.com',
            'source' => 'WEBSITE',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name' => 'O campo name é obrigatório.']);
    }

    public function test_create_lead_requires_valid_source()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'TELEGRAM',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'source' => 'O valor informado em source é inválido. Valores aceitos: WEBSITE, INSTAGRAM, WHATSAPP.',
        ]);
    }

    public function test_can_update_lead()
    {
        $this->fakeCrmLookups();

        $lead = Lead::factory()->create(['status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'status' => 'CONTACTED',
            'notes' => 'Primeiro contato realizado por telefone.',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'status' => 'CONTACTED',
        ]);
    }

    public function test_can_delete_lead()
    {
        $lead = Lead::factory()->create();

        $response = $this->deleteJson('/api/leads/' . $lead->id);

        $response->assertStatus(200);
    }

    public function test_create_ignores_fields_controlled_by_sync()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Intruso',
            'email' => 'intruso@example.com',
            'source' => 'WEBSITE',
            'external_id' => 10,
            'raw_payload' => 'payload forjado',
            'synced_at' => '2026-01-01 00:00:00',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('leads', [
            'email' => 'intruso@example.com',
            'external_id' => null,
            'raw_payload' => null,
            'synced_at' => null,
        ]);
    }

    public function test_update_ignores_fields_controlled_by_sync()
    {
        $lead = Lead::factory()->create(['external_id' => 10, 'status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'notes' => 'Atualização legítima',
            'external_id' => 999,
            'raw_payload' => 'payload forjado',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'notes' => 'Atualização legítima',
            'external_id' => 10,
            'raw_payload' => null,
        ]);
    }

    public function test_create_lead_rejects_invalid_status()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
            'status' => 'BANANA',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'status' => 'O valor informado em status é inválido. Valores aceitos: NEW, CONTACTED, QUALIFIED, PROPOSAL, WON, LOST.',
        ]);
    }

    public function test_create_lead_with_valid_status()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
            'status' => 'QUALIFIED',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('leads', ['email' => 'ana.costa@example.com', 'status' => 'QUALIFIED']);
    }

    public function test_create_lead_accepts_status_defined_only_in_crm()
    {
        Http::fake([
            '*/sources' => Http::response(['data' => [['code' => 'WEBSITE', 'label' => 'Site']]]),
            '*/statuses' => Http::response(['data' => [
                ['code' => 'NEW', 'label' => 'Novo', 'order' => 1, 'final' => false],
                ['code' => 'NEGOTIATION', 'label' => 'Em negociação', 'order' => 2, 'final' => false],
            ]]),
        ]);

        $response = $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
            'status' => 'NEGOTIATION',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('leads', ['email' => 'ana.costa@example.com', 'status' => 'NEGOTIATION']);
    }

    public function test_create_lead_with_null_status_defaults_to_new()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
            'status' => null,
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('leads', ['email' => 'ana.costa@example.com', 'status' => 'NEW']);
    }

    public function test_create_lead_without_status_defaults_to_new()
    {
        $this->fakeCrmLookups();

        $response = $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
        ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('leads', ['email' => 'ana.costa@example.com', 'status' => 'NEW']);
    }

    public function test_update_accepts_the_lead_own_email()
    {
        $this->fakeCrmLookups();

        $lead = Lead::factory()->create(['email' => 'mesmo@example.com', 'status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'email' => 'mesmo@example.com',
            'status' => 'CONTACTED',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => 'CONTACTED']);
    }

    public function test_update_rejects_email_of_another_lead()
    {
        Lead::factory()->create(['email' => 'ocupado@example.com']);
        $lead = Lead::factory()->create(['status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'email' => 'ocupado@example.com',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors('email');
    }

    public function test_update_rejects_invalid_status()
    {
        $this->fakeCrmLookups();
        $lead = Lead::factory()->create(['status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'status' => 'BANANA',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'status' => 'O valor informado em status é inválido. Valores aceitos: NEW, CONTACTED, QUALIFIED, PROPOSAL, WON, LOST.',
        ]);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => 'NEW']);
    }

    public function test_update_accepts_status_defined_only_in_crm()
    {
        Http::fake([
            '*/statuses' => Http::response(['data' => [
                ['code' => 'NEW', 'label' => 'Novo', 'order' => 1, 'final' => false],
                ['code' => 'NEGOTIATION', 'label' => 'Em negociação', 'order' => 2, 'final' => false],
            ]]),
        ]);
        $lead = Lead::factory()->create(['status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'status' => 'NEGOTIATION',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => 'NEGOTIATION']);
    }

    public function test_update_without_status_does_not_call_crm()
    {
        Http::fake();
        $lead = Lead::factory()->create(['status' => 'NEW']);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'notes' => 'Só uma anotação',
        ]);

        $response->assertStatus(200);
        Http::assertNothingSent();
    }

    public static function closedStatusProvider(): array
    {
        return [
            'won' => ['WON'],
            'lost' => ['LOST'],
        ];
    }

    /**
     * @dataProvider closedStatusProvider
     */
    public function test_closed_lead_cannot_change_status(string $closedStatus)
    {
        $this->fakeCrmLookups();

        $lead = Lead::factory()->create(['status' => $closedStatus]);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'status' => 'CONTACTED',
        ]);

        $response->assertStatus(400);
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => $closedStatus]);
    }

    /**
     * @dataProvider closedStatusProvider
     */
    public function test_closed_lead_accepts_update_without_status(string $closedStatus)
    {
        $lead = Lead::factory()->create(['status' => $closedStatus]);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'notes' => 'Cliente pediu segunda via do contrato',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'status' => $closedStatus,
            'notes' => 'Cliente pediu segunda via do contrato',
        ]);
    }

    /**
     * @dataProvider closedStatusProvider
     */
    public function test_closed_lead_accepts_update_resending_same_status(string $closedStatus)
    {
        $this->fakeCrmLookups();

        $lead = Lead::factory()->create(['status' => $closedStatus]);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'status' => $closedStatus,
            'notes' => 'Payload completo reenviado pelo dashboard',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'notes' => 'Payload completo reenviado pelo dashboard',
        ]);
    }

    /**
     * @dataProvider closedStatusProvider
     */
    public function test_closed_lead_cannot_change_fields_other_than_notes(string $closedStatus)
    {
        $lead = Lead::factory()->create([
            'status' => $closedStatus,
            'name' => 'Nome Original',
            'company' => 'Empresa Original',
        ]);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'name' => 'Nome Novo',
            'company' => 'Empresa Nova',
            'notes' => 'Tentando mudar junto',
        ]);

        $response->assertStatus(400);
        $response->assertJsonPath('fields', ['name', 'company']);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'name' => 'Nome Original',
            'company' => 'Empresa Original',
            'notes' => $lead->notes,
        ]);
    }

    /**
     * @dataProvider closedStatusProvider
     */
    public function test_closed_lead_accepts_full_payload_with_unchanged_values(string $closedStatus)
    {
        $this->fakeCrmLookups();

        $lead = Lead::factory()->create([
            'status' => $closedStatus,
            'phone' => '(11) 98765-4321',
        ]);

        $response = $this->putJson('/api/leads/' . $lead->id, [
            'name' => $lead->name,
            'email' => $lead->email,
            'phone' => '(11) 98765-4321',
            'company' => $lead->company,
            'source' => $lead->source,
            'status' => $closedStatus,
            'notes' => 'Pós-venda: cliente pediu nota fiscal',
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'notes' => 'Pós-venda: cliente pediu nota fiscal',
        ]);
    }

    public function test_sync_command_imports_leads_from_crm()
    {
        Http::fake([
            '*/leads*' => Http::response([
                'data' => [
                    [
                        'id' => 10,
                        'name' => 'Fernanda Alves',
                        'email' => 'fernanda.alves@example.com',
                        'phone' => '11988887777',
                        'company' => null,
                        'source' => 'INSTAGRAM',
                        'status' => 'NEW',
                        'notes' => null,
                        'created_at' => '2026-05-10T14:00:00Z',
                    ],
                    [
                        'id' => 11,
                        'name' => 'Rafael Gomes',
                        'email' => 'rafael.gomes@example.com',
                        'phone' => '(21) 3333-4444',
                        'company' => 'Gomes Engenharia',
                        'source' => 'REFERRAL',
                        'status' => 'QUALIFIED',
                        'notes' => 'Indicado pelo cliente Padaria Pão Dourado.',
                        'created_at' => '2026-05-12T09:30:00Z',
                    ],
                ],
            ]),
        ]);

        $this->artisan('leads:sync')->assertExitCode(0);

        $this->assertDatabaseCount('leads', 2);
        $this->assertDatabaseHas('leads', ['external_id' => 11, 'email' => 'rafael.gomes@example.com']);
    }

    public function test_sync_keeps_status_and_notes_maintained_locally()
    {
        $lead = Lead::factory()->create([
            'external_id' => 10,
            'status' => 'PROPOSAL',
            'notes' => 'Proposta enviada em reunião.',
        ]);

        Http::fake([
            '*/leads*' => Http::response([
                'data' => [
                    [
                        'id' => 10,
                        'name' => 'Fernanda Alves',
                        'email' => 'fernanda.alves@example.com',
                        'phone' => '11988887777',
                        'company' => 'Alves Consultoria',
                        'source' => 'INSTAGRAM',
                        'status' => 'NEW',
                        'notes' => null,
                        'created_at' => '2026-05-10T14:00:00Z',
                    ],
                ],
            ]),
        ]);

        $this->artisan('leads:sync')->assertExitCode(0);

        $lead->refresh();
        $this->assertEquals('PROPOSAL', $lead->status);
        $this->assertEquals('Proposta enviada em reunião.', $lead->notes);
        $this->assertEquals('Alves Consultoria', $lead->company);
        $this->assertDatabaseCount('leads', 1);
    }

    public function test_sync_command_does_not_fail_when_crm_is_unavailable()
    {
        Http::fake([
            '*' => Http::response(['error' => 'internal_error'], 500),
        ]);

        $this->artisan('leads:sync')->assertExitCode(0);

        $this->assertDatabaseCount('leads', 0);
    }
}
