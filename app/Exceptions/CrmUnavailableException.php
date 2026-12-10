<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * O CRM central não respondeu e não há cópia em cache para usar no lugar.
 */
class CrmUnavailableException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json([
            'error' => 'crm_unavailable',
            'message' => 'Não foi possível consultar o CRM central. Tente novamente em alguns minutos.',
        ], 503);
    }
}
