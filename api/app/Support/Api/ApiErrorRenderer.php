<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Exceptions\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

final class ApiErrorRenderer
{
    public static function render(Throwable $e): ?JsonResponse
    {
        return match (true) {
            $e instanceof ApiException => self::json($e->getMessage(), $e->errorCode, $e->status),
            $e instanceof ValidationException => self::json('Los datos enviados no son válidos.', ErrorCode::ValidationFailed, 422, $e->errors()),
            $e instanceof AuthenticationException => self::json('No autenticado.', ErrorCode::Unauthenticated, 401),
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => self::json('No tienes permiso para realizar esta acción.', ErrorCode::Forbidden, 403),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => self::json('Recurso no encontrado.', ErrorCode::NotFound, 404),
            $e instanceof ThrottleRequestsException => self::json('Demasiadas peticiones. Inténtalo de nuevo en un momento.', ErrorCode::TooManyRequests, 429),
            $e instanceof HttpExceptionInterface => self::json($e->getMessage() !== '' ? $e->getMessage() : 'Error en la petición.', ErrorCode::HttpError, $e->getStatusCode()),
            default => config('app.debug') ? null : self::json('Error interno del servidor.', ErrorCode::ServerError, 500),
        };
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
