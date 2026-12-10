<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * Todos os erros da API seguem o formato do CRM central: {"error": "...", "message": "..."}.
 */
class ErrorFormatTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @dataProvider leadRoutesProvider
     */
    public function test_missing_lead_returns_not_found_like_crm_central(string $method)
    {
        $response = $this->withHeaders(['X-Api-Key' => 'test-key'])
            ->json($method, '/api/leads/999', ['notes' => 'x']);

        $response->assertStatus(404);
        $response->assertExactJson([
            'error' => 'not_found',
            'message' => 'Lead 999 não encontrado.',
        ]);
    }

    public function leadRoutesProvider(): array
    {
        return [
            'GET' => ['GET'],
            'PUT' => ['PUT'],
            'DELETE' => ['DELETE'],
        ];
    }

    public function test_unknown_endpoint_returns_not_found_like_crm_central()
    {
        $response = $this->getJson('/api/nope');

        $response->assertStatus(404);
        $response->assertExactJson([
            'error' => 'not_found',
            'message' => 'Endpoint não encontrado.',
        ]);
    }

    public function test_unknown_endpoint_returns_json_even_without_accept_header()
    {
        $response = $this->get('/api/nope');

        $response->assertStatus(404);
        $response->assertJsonPath('error', 'not_found');
    }

    public function test_method_not_allowed_returns_standard_error()
    {
        $response = $this->patchJson('/api/leads');

        $response->assertStatus(405);
        $response->assertExactJson([
            'error' => 'method_not_allowed',
            'message' => 'Método não permitido para este endpoint.',
        ]);
    }

    public function test_missing_api_key_returns_standard_error()
    {
        $response = $this->postJson('/api/leads', []);

        $response->assertStatus(401);
        $response->assertExactJson([
            'error' => 'unauthorized',
            'message' => 'API key inválida ou não informada.',
        ]);
    }

    public function test_validation_error_keeps_field_errors()
    {
        $lead = Lead::factory()->create();

        $response = $this->withHeaders(['X-Api-Key' => 'test-key'])
            ->putJson('/api/leads/' . $lead->id, ['email' => 'not-an-email']);

        $response->assertStatus(422);
        $response->assertJsonPath('error', 'validation_error');
        $response->assertJsonPath('message', 'Os dados enviados são inválidos.');
        $response->assertJsonValidationErrors(['email']);
    }

    public function test_closed_lead_returns_standard_error()
    {
        $lead = Lead::factory()->create(['status' => 'WON']);

        $response = $this->withHeaders(['X-Api-Key' => 'test-key'])
            ->putJson('/api/leads/' . $lead->id, ['name' => 'Outro nome']);

        $response->assertStatus(400);
        $response->assertJsonPath('error', 'lead_closed');
        $response->assertJsonPath('fields', ['name']);
        $response->assertJsonStructure(['error', 'message', 'fields']);
    }

    public function test_unexpected_error_hides_details_when_debug_is_off()
    {
        config(['app.debug' => false]);
        Route::get('/api/test-boom', fn () => throw new RuntimeException('SQLSTATE detalhe interno'));

        $response = $this->getJson('/api/test-boom');

        $response->assertStatus(500);
        $response->assertExactJson([
            'error' => 'internal_error',
            'message' => 'Erro interno do servidor.',
        ]);
    }
}
