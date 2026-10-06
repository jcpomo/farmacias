<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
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
        return match (true) {
            $e instanceof HttpResponseException => $e->getResponse(),
            $e instanceof ApiException => self::json($e->getMessage(), $e->errorCode, $e->status),
            $e instanceof ValidationException => self::json('Los datos enviados no son válidos.', ErrorCode::ValidationFailed, 422, $e->errors()),
            $e instanceof AuthenticationException => self::forStatus(401),
            $e instanceof AuthorizationException => self::forStatus($e->hasStatus() ? (int) $e->status() : 403),
            $e instanceof ModelNotFoundException => self::forStatus(404),
            // El código depende del estado HTTP, nunca de la clase ni del mensaje del framework.
            $e instanceof HttpExceptionInterface => self::forStatus($e->getStatusCode(), $e->getHeaders()),
            default => config('app.debug') ? null : self::json('Error interno del servidor.', ErrorCode::ServerError, 500),
        };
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
     * @param  array<string, array<int, string>>|null  $errors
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
