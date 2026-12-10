<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * Mensagens fixas por status: as das exceções do Symfony vêm em inglês e
     * algumas expõem o caminho da rota.
     */
    private const HTTP_MESSAGES = [
        401 => 'Não autenticado.',
        403 => 'Acesso negado.',
        404 => 'Endpoint não encontrado.',
        405 => 'Método não permitido para este endpoint.',
        429 => 'Muitas requisições. Tente novamente em instantes.',
        500 => 'Erro interno do servidor.',
        503 => 'Serviço indisponível. Tente novamente em instantes.',
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }

    /**
     * Erros da API no mesmo formato do CRM central: {"error": "...", "message": "..."}.
     */
    public function render($request, Throwable $e)
    {
        if (!$this->isApiRequest($request)) {
            return parent::render($request, $e);
        }

        if ($e instanceof ModelNotFoundException) {
            $ids = implode(', ', $e->getIds());

            return $this->error('not_found', class_basename($e->getModel()) . " {$ids} não encontrado.", 404);
        }

        if ($e instanceof ValidationException) {
            return $this->error('validation_error', 'Os dados enviados são inválidos.', $e->status, [
                'errors' => $e->errors(),
            ]);
        }

        if ($e instanceof AuthenticationException) {
            return $this->error('unauthorized', 'Não autenticado.', 401);
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return $this->error(
                Str::snake(strtolower($this->statusText($status))),
                self::HTTP_MESSAGES[$status] ?? 'Não foi possível processar a requisição.',
                $status,
                [],
                $e->getHeaders()
            );
        }

        // Com APP_DEBUG=true mantém a página de erro do Laravel para depurar
        if (config('app.debug') || method_exists($e, 'render')) {
            return parent::render($request, $e);
        }

        return $this->error('internal_error', 'Erro interno do servidor.', 500);
    }

    private function isApiRequest(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    private function statusText(int $status): string
    {
        return Response::$statusTexts[$status] ?? 'Error';
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    private function error(string $code, string $message, int $status, array $extra = [], array $headers = []): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message] + $extra, $status, $headers);
    }
}
