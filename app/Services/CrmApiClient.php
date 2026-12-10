<?php

namespace App\Services;

use App\Exceptions\CrmUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CrmApiClient
{
    public function getLeads(): array
    {
        $response = Http::withToken(config('services.crm_api.token'))
            ->acceptJson()
            ->get(config('services.crm_api.url') . '/leads', [
                'per_page' => 100,
            ]);

        if ($response->failed()) {
            return [];
        }

        return $response->json()['data'];
    }

    public function getSources(): array
    {
        return $this->lookup('sources');
    }

    public function getStatuses(): array
    {
        return $this->lookup('statuses');
    }

    /**
     * Códigos de uma tabela de apoio do CRM central (origens, status), com cache.
     *
     * - Dentro do TTL: responde do cache, sem chamar o CRM.
     * - TTL vencido: busca no CRM e guarda também uma cópia sem expiração (last_good).
     * - CRM fora do ar: usa a last_good. Sem ela, lança CrmUnavailableException (503).
     * - Falhas nunca vão para o cache.
     */
    private function lookup(string $resource): array
    {
        $key = "crm.lookup.{$resource}";
        $lastGoodKey = "{$key}.last_good";

        try {
            return Cache::remember($key, config('services.crm_api.lookup_cache_ttl'), function () use ($resource, $lastGoodKey) {
                $codes = $this->fetchCodes($resource);

                Cache::forever($lastGoodKey, $codes);

                return $codes;
            });
        } catch (ConnectionException|RequestException|CrmUnavailableException $e) {
            $lastGood = Cache::get($lastGoodKey);

            if ($lastGood !== null) {
                Log::warning("CRM central indisponível; usando a última cópia de {$resource}", [
                    'error' => $e->getMessage(),
                ]);

                return $lastGood;
            }

            Log::error("CRM central indisponível e sem cópia em cache de {$resource}", [
                'error' => $e->getMessage(),
            ]);

            throw new CrmUnavailableException("CRM central indisponível ao consultar {$resource}", 0, $e);
        }
    }

    private function fetchCodes(string $resource): array
    {
        $response = Http::withToken(config('services.crm_api.token'))
            ->acceptJson()
            ->timeout(config('services.crm_api.timeout'))
            ->get(config('services.crm_api.url') . '/' . $resource)
            ->throw();

        $codes = collect($response->json('data'))->pluck('code')->filter()->values()->all();

        // Uma lista vazia invalidaria toda origem/status: tratar como falha, não cachear
        if (empty($codes)) {
            throw new CrmUnavailableException("CRM central retornou {$resource} vazio");
        }

        return $codes;
    }
}
