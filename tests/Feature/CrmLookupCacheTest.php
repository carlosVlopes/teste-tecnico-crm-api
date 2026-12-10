<?php

namespace Tests\Feature;

use App\Exceptions\CrmUnavailableException;
use App\Services\CrmApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class CrmLookupCacheTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCES = ['data' => [
        ['code' => 'WEBSITE', 'label' => 'Site'],
        ['code' => 'INSTAGRAM', 'label' => 'Instagram'],
    ]];

    private const STATUSES = ['data' => [
        ['code' => 'NEW', 'label' => 'Novo', 'order' => 1, 'final' => false],
        ['code' => 'WON', 'label' => 'Ganho', 'order' => 2, 'final' => true],
    ]];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.crm_api.lookup_cache_ttl' => 60]);
    }

    public function test_lookup_is_served_from_cache_within_ttl()
    {
        Http::fake(['*/sources' => Http::response(self::SOURCES)]);

        $client = new CrmApiClient();
        $client->getSources();
        $sources = $client->getSources();

        $this->assertSame(['WEBSITE', 'INSTAGRAM'], $sources);
        Http::assertSentCount(1);
    }

    public function test_lookup_is_refreshed_after_ttl()
    {
        Http::fake(['*/sources' => Http::sequence()
            ->push(self::SOURCES)
            ->push(['data' => [['code' => 'WHATSAPP', 'label' => 'WhatsApp']]]),
        ]);

        $client = new CrmApiClient();
        $client->getSources();

        $this->travel(61)->seconds();

        $this->assertSame(['WHATSAPP'], $client->getSources());
        Http::assertSentCount(2);
    }

    public function test_uses_last_good_copy_when_crm_is_down_after_ttl()
    {
        Log::spy();
        Http::fake(['*/sources' => Http::sequence()
            ->push(self::SOURCES)
            ->pushStatus(500),
        ]);

        $client = new CrmApiClient();
        $client->getSources();

        $this->travel(61)->seconds();

        $this->assertSame(['WEBSITE', 'INSTAGRAM'], $client->getSources());
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_crm_failure_is_not_cached()
    {
        Http::fake(['*/sources' => Http::sequence()
            ->pushStatus(500)
            ->push(self::SOURCES),
        ]);

        $client = new CrmApiClient();

        try {
            $client->getSources();
            $this->fail('Deveria lançar CrmUnavailableException');
        } catch (CrmUnavailableException $e) {
            // esperado: primeira chamada falha e não há cópia
        }

        // A falha não ficou no cache: a próxima chamada vai ao CRM de novo
        $this->assertSame(['WEBSITE', 'INSTAGRAM'], $client->getSources());
        Http::assertSentCount(2);
    }

    public function test_empty_crm_response_is_treated_as_failure()
    {
        Http::fake(['*/sources' => Http::sequence()
            ->push(['data' => []])
            ->push(self::SOURCES),
        ]);

        $client = new CrmApiClient();

        $this->expectException(CrmUnavailableException::class);

        try {
            $client->getSources();
        } finally {
            $this->assertSame(['WEBSITE', 'INSTAGRAM'], $client->getSources());
        }
    }

    public function test_create_lead_returns_503_when_crm_is_down_and_nothing_is_cached()
    {
        Http::fake(['*' => Http::response(['error' => 'internal_error'], 500)]);

        $response = $this->withHeader('X-Api-Key', 'test-key')->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
        ]);

        $response->assertStatus(503);
        $response->assertJson(['error' => 'crm_unavailable']);
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_create_lead_keeps_working_with_cached_lookups_when_crm_goes_down()
    {
        Http::fake([
            '*/sources' => Http::sequence()->push(self::SOURCES)->pushStatus(500),
            '*/statuses' => Http::sequence()->push(self::STATUSES)->pushStatus(500),
        ]);

        $this->withHeader('X-Api-Key', 'test-key');

        $this->postJson('/api/leads', [
            'name' => 'Ana Costa',
            'email' => 'ana.costa@example.com',
            'source' => 'WEBSITE',
        ])->assertStatus(201);

        $this->travel(61)->seconds();

        // CRM fora do ar e TTL vencido: a validação usa a última cópia boa
        $this->postJson('/api/leads', [
            'name' => 'Bruno Lima',
            'email' => 'bruno.lima@example.com',
            'source' => 'INSTAGRAM',
        ])->assertStatus(201);

        $this->assertDatabaseCount('leads', 2);
    }
}
