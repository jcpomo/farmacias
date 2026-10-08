<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as GateResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ApiErrorRenderer
{
    public static function render(Throwable $e): ?Response
    {
        // Laravel convierte la denegación de una política en una HttpException; se recupera la original.
        if ($e instanceof HttpExceptionInterface && $e->getPrevious() instanceof AuthorizationException) {
            $e = $e->getPrevious();
        }

        return match (true) {
            $e instanceof HttpResponseException => $e->getResponse(),
            $e instanceof ApiException => self::json($e->getMessage(), $e->errorCode, $e->status, $e->errors),
            $e instanceof ValidationException => self::json('Los datos enviados no son válidos.', ErrorCode::ValidationFailed, 422, $e->errors()),
            $e instanceof AuthenticationException => self::forStatus(401),
            $e instanceof AuthorizationException => self::forAuthorization($e),
            $e instanceof ModelNotFoundException => self::forStatus(404),
            // El código depende del estado HTTP, nunca de la clase ni del mensaje del framework.
            $e instanceof HttpExceptionInterface => self::forStatus($e->getStatusCode(), $e->getHeaders()),
            default => config('app.debug') ? null : self::json('Error interno del servidor.', ErrorCode::ServerError, 500),
        };
    }

    /**
     * Una política que niega con `Response::deny('mensaje', ErrorCode::Forbidden->value)` muestra su mensaje
     * (en español) al usuario; cualquier otra denegación usa el texto genérico de su estado.
     */
    private static function forAuthorization(AuthorizationException $e): JsonResponse
    {
        $status = $e->hasStatus() ? (int) $e->status() : 403;

        // Una AuthorizationException lanzada a mano no trae Response de la política, aunque el PHPDoc lo diga.
        /** @var GateResponse|null $response */
        $response = $e->response();

        if ($status === 403 && $response?->code() === ErrorCode::Forbidden->value) {
            return self::json($e->getMessage(), ErrorCode::Forbidden, 403);
        }

        return self::forStatus($status);
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private static function forStatus(int $status, array $headers = []): JsonResponse
    {
        [$code, $message] = match ($status) {
            401 => [ErrorCode::Unauthenticated, 'No autenticado.'],
            403 => [ErrorCode::Forbidden, 'No tienes permiso para realizar esta acción.'],
            404 => [ErrorCode::NotFound, 'Recurso no encontrado.'],
            429 => [ErrorCode::TooManyRequests, 'Demasiadas peticiones. Inténtalo de nuevo en un momento.'],
            default => [ErrorCode::HttpError, 'No se ha podido procesar la petición.'],
        };

        return self::json($message, $code, $status)->withHeaders($headers);
    }

    /**
     * @param  array<string, mixed>|null  $errors
     */
    private static function json(string $message, ErrorCode $code, int $status, ?array $errors = null): JsonResponse
    {
        $body = ['message' => $message, 'code' => $code->value];

        if ($errors !== null) {
            $body['errors'] = $errors;
        }

        return response()->json($body, $status);
    }
}
