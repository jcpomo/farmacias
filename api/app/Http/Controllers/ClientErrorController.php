<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Public\StoreClientErrorRequest;
use App\Models\User;
use App\Services\Monitoring\ErrorReporter;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * POST /client-errors (hito 8, §3.3): errores del navegador y del servidor de Next. Ruta pública con su limitador; con
 * un token de Sanctum válido añade `user_id`/`tenant_id`, y uno inválido o caducado no hace fallar la petición (se
 * registra como anónimo). Responde siempre 204 una vez validado: ErrorReporter nunca lanza.
 */
final class ClientErrorController extends Controller
{
    public function __invoke(StoreClientErrorRequest $request, ErrorReporter $reporter): Response
    {
        /** @var array{source: string, message: string, stack?: string|null, path: string, release?: string|null} $data */
        $data = $request->validated();
        $user = $this->tokenUser();

        $reporter->captureClient([
            'source' => $data['source'],
            'message' => $data['message'],
            'stack' => $data['stack'] ?? null,
            'path' => $data['path'],
            'release' => $data['release'] ?? null,
            'user_id' => $user?->id,
            'tenant_id' => $user?->tenant_id,
            'user_agent' => $request->userAgent(),
        ]);

        return response()->noContent();
    }

    /** Usuario del token de Sanctum de la cabecera, si es válido; nunca lanza. */
    private function tokenUser(): ?User
    {
        try {
            $user = Auth::guard('sanctum')->user();
        } catch (Throwable) {
            return null;
        }

        return $user instanceof User ? $user : null;
    }
}
