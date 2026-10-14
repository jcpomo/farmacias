<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Consulta del registro de auditoría (hito 6C, §3.4). Con audit.view se ve todo el cliente, sin filtro de visibilidad.
 * Sin endpoints de escritura.
 */
class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = ListQuery::filter($request, 'subject_type');

        if ($type !== null && ! in_array($type, AuditLog::SUBJECT_TYPES, true)) {
            throw ValidationException::withMessages(['filter.subject_type' => ['El tipo de ficha no es válido.']]);
        }

        $actorId = self::integer(ListQuery::filter($request, 'actor_id'));
        $subjectId = self::integer(ListQuery::filter($request, 'subject_id'));
        $event = ListQuery::filter($request, 'event');
        $from = self::day(ListQuery::filter($request, 'from'));
        $to = self::day(ListQuery::filter($request, 'to'));
        $search = ListQuery::stringParam($request, 'search');

        $query = AuditLog::query()
            ->when($actorId !== null, fn (Builder $q) => $q->where('actor_id', $actorId))
            ->when($type !== null, fn (Builder $q) => $q->where('subject_type', $type))
            // El id de ficha solo tiene sentido con su tipo.
            ->when($type !== null && $subjectId !== null, fn (Builder $q) => $q->where('subject_id', $subjectId))
            ->when($event !== null, fn (Builder $q) => $q->where('event', $event))
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $from?->copy()->utc()))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<', $to?->copy()->addDay()->utc()))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like((string) $search);
                $q->where(fn (Builder $w) => $w->where('subject_label', 'like', $term)->orWhere('actor_name', 'like', $term));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), AuditLogResource::class);
    }

    /**
     * Usuarios del cliente que aparecen como autor (también los borrados), para el filtro de la web.
     */
    public function actors(): JsonResponse
    {
        $ids = AuditLog::query()->whereNotNull('actor_id')->distinct()->pluck('actor_id');

        $users = User::withTrashed()->inCurrentTenant()->whereKey($ids)
            ->orderBy('name')->orderBy('last_name')->orderBy('id')
            ->get();

        return response()->json(['data' => $users->map(fn (User $user): array => [
            'id' => $user->id,
            'name' => Audit::personName($user),
            'deleted' => $user->trashed(),
        ])->values()->all()]);
    }

    private static function integer(?string $value): ?int
    {
        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * Medianoche del día YYYY-MM-DD en display_timezone, o null si no es una fecha válida (el filtro se ignora).
     */
    private static function day(?string $value): ?Carbon
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return Carbon::parse($value, (string) config('gesfar.app.display_timezone'))->startOfDay();
    }
}
