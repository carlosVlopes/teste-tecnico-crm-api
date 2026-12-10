<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'crm_api' => [
        'url' => env('CRM_API_URL'),
        'token' => env('CRM_API_TOKEN'),

        // Tempo máximo (segundos) de espera por uma resposta do CRM central
        'timeout' => (int) env('CRM_API_TIMEOUT', 5),

        // Tempo (segundos) que origens e status do funil ficam em cache
        'lookup_cache_ttl' => (int) env('CRM_LOOKUP_CACHE_TTL', 3600),
    ],

];
