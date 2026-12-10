<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CheckApiKey
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure(\Illuminate\Http\Request): (\Illuminate\Http\Response|\Illuminate\Http\RedirectResponse)  $next
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function handle(Request $request, Closure $next)
    {
        $expected_api_key = config('app.api_key');
        $given_api_key = $request->header('X-Api-Key');

        if (empty($expected_api_key) || !is_string($given_api_key) || !hash_equals($expected_api_key, $given_api_key)) {
            return response()->json([
                'error' => 'unauthorized',
                'message' => 'API key inválida ou não informada.',
            ], 401);
        }

        return $next($request);
    }
}
