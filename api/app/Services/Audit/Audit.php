<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\AuditLog;
use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Http\ClientIp;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/**
 * Registro de auditoría (hito 6C, §3.2). Se llama DENTRO de la transacción de cada acción: si se deshace, no queda
 * registro. El tipo de ficha es el prefijo del evento (pharmacy.updated → pharmacy) y el nombre del autor y de la ficha
 * se copian en el momento (los usuarios se borran de forma lógica y las fichas pueden desaparecer).
 */
final class Audit
{
    public const PUBLIC_ACTOR = 'Invitación pública';

    public const UNKNOWN_ACTOR = 'Desconocido';

    /** Acciones de soporte o automáticas sin usuario (comandos de consola: restablecer la verificación, exportar). */
    public const SYSTEM_ACTOR = 'Sistema';

    /**
     * @param  array<string, mixed>  $changes  formato de AuditDiff; [] = sin cambios (null en la tabla)
     * @param  User|null  $actor  null: el usuario de la petición; si no hay, «Invitación pública»
     * @param  string|null  $subjectLabel  null: el nombre o código de $subject (labelOf)
     * @param  string|null  $actorName  registro sin autor con este nombre (login fallido): no se mira la sesión
     */
    public static function record(
        string $event,
        ?Model $subject,
        array $changes = [],
        ?User $actor = null,
        ?string $subjectLabel = null,
        ?string $actorName = null,
    ): AuditLog {
        $type = self::subjectType($event);

        if ($actorName === null) {
            $actor ??= self::currentUser();
        }

        $subjectId = $subject?->getKey();
        $label = $subjectLabel ?? ($subject !== null ? self::labelOf($subject) : '');

        return AuditLog::query()->create([
            'actor_id' => $actor?->id,
            'actor_name' => $actor !== null ? self::personName($actor) : ($actorName ?? self::PUBLIC_ACTOR),
            'event' => $event,
            'subject_type' => $type,
            'subject_id' => is_int($subjectId) ? $subjectId : null,
            'subject_label' => Str::limit($label, 250, '…'),
            'changes' => $changes === [] ? null : $changes,
            'ip' => ClientIp::for(request()),
        ]);
    }

    /**
     * Para rutas sin cliente en el contexto (login, restablecer la contraseña): registra en el cliente del usuario,
     * con el usuario como ficha. Los usuarios sin cliente (Super-administrador) no se auditan (§1).
     */
    public static function recordForUserTenant(string $event, User $user, ?User $actor = null, ?string $actorName = null): void
    {
        if ($user->tenant_id === null) {
            return;
        }

        $tenant = Tenant::query()->find($user->tenant_id);

        if (! $tenant instanceof Tenant) {
            return;
        }

        app(TenantContext::class)->runAs($tenant, fn (): AuditLog => self::record($event, $user, [], $actor, null, $actorName));
    }

    public static function labelOf(Model $subject): string
    {
        return match (true) {
            $subject instanceof Pharmacy => $subject->name,
            $subject instanceof User => self::personName($subject),
            $subject instanceof Role => (string) $subject->name,
            $subject instanceof Center => $subject->nombre_centro,
            $subject instanceof Shipment => $subject->code,
            $subject instanceof Incident => $subject->code,
            $subject instanceof Tenant => $subject->name,
            default => throw new LogicException('Ficha de auditoría no prevista: '.$subject::class),
        };
    }

    public static function personName(User $user): string
    {
        return trim($user->name.' '.$user->last_name);
    }

    private static function subjectType(string $event): string
    {
        if (! array_key_exists($event, (array) config('gesfar.audit.events'))) {
            throw new LogicException("El evento de auditoría «{$event}» no tiene etiqueta en config/gesfar/audit.php.");
        }

        $type = Str::before($event, '.');

        if (! in_array($type, AuditLog::SUBJECT_TYPES, true)) {
            throw new LogicException("El evento de auditoría «{$event}» no empieza por un tipo de ficha.");
        }

        return $type;
    }

    private static function currentUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
