<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Enums\CenterInvitationStatus;
use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationCompletedMail;
use App\Notifications\Centers\CenterInvitationMail;
use App\Support\Api\ErrorCode;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Invitación pública de centros (spec del hito 4, §3.5). Las operaciones que cambian el estado bloquean la fila
 * de la invitación: revocar, reenviar y completar compiten entre sí.
 */
final class CenterInvitationService
{
    public const EXPIRED_MESSAGE = 'Esta invitación ya no es válida. Pide a la farmacia un enlace nuevo.';

    public static function notFound(): ApiException
    {
        return new ApiException(ErrorCode::NotFound, 'Esta invitación no existe o se ha anulado.', 404);
    }

    public static function expired(): ApiException
    {
        return new ApiException(ErrorCode::InvitationExpired, self::EXPIRED_MESSAGE, 410);
    }

    /**
     * Revocada → 404 (como si no existiera); usada o caducada → 410 (spec §3.5).
     */
    public function assertUsable(CenterInvitation $invitation): void
    {
        $status = $invitation->status();

        if ($status === CenterInvitationStatus::Revoked) {
            throw self::notFound();
        }

        if ($status !== CenterInvitationStatus::Pending) {
            throw self::expired();
        }
    }

    public function __construct(
        private readonly TenantContext $context,
        private readonly CenterService $centers,
    ) {}

    /**
     * @param  list<int>  $pharmacyIds
     * @return array{0: CenterInvitation, 1: string} la invitación y su token en claro (no se guarda)
     */
    public function create(array $pharmacyIds, ?string $email, User $actor): array
    {
        $invitation = new CenterInvitation(['pharmacy_ids' => $pharmacyIds, 'email' => $email]);
        $token = $invitation->issueToken();
        $invitation->created_by = $actor->id;
        $invitation->save();

        $this->sendEmail($invitation, $token);

        return [$invitation->refresh(), $token];
    }

    /**
     * Revocar es idempotente; una invitación usada ya no se puede revocar.
     */
    public function revoke(CenterInvitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $locked = $this->lockFresh($invitation);

            if ($locked->used_at !== null) {
                throw ApiException::invalidTransition('Esta invitación ya se ha usado y no se puede revocar.');
            }

            if ($locked->revoked_at === null) {
                $locked->revoked_at = now();
                $locked->save();
            }
        });
    }

    /**
     * Token y caducidad nuevos: el enlace anterior deja de servir.
     *
     * @return array{0: CenterInvitation, 1: string}
     */
    public function resend(CenterInvitation $invitation): array
    {
        [$fresh, $token] = DB::transaction(function () use ($invitation): array {
            $locked = $this->lockFresh($invitation);

            if (! in_array($locked->status(), [CenterInvitationStatus::Pending, CenterInvitationStatus::Expired], true)) {
                throw ApiException::invalidTransition('Solo se pueden reenviar las invitaciones pendientes o caducadas.');
            }

            if ($locked->livePharmacyIds() === []) {
                throw ApiException::invalidTransition('Las farmacias de esta invitación ya no existen: crea una invitación nueva.');
            }

            $token = $locked->issueToken();
            $locked->save();

            return [$locked, $token];
        });

        $this->sendEmail($fresh, $token);

        return [$fresh, $token];
    }

    /**
     * Crea el centro de la invitación pública (§3.5). Se llama dentro del cliente de la invitación.
     * Bloquea la invitación: de dos envíos simultáneos, el segundo la encuentra usada (410).
     *
     * @param  array<string, mixed>  $attributes  columnas de CenterRules::normalizeAll() con status pendiente y
     *                                            consentimiento aceptado (SubmitCenterInvitationRequest::centerAttributes)
     */
    public function complete(CenterInvitation $invitation, array $attributes): Center
    {
        $center = DB::transaction(function () use ($invitation, $attributes): Center {
            $locked = $this->lockFresh($invitation);

            // Un reenvío entre la resolución del token y el bloqueo lo sustituye: el enlace usado ya no vale.
            if (! hash_equals($locked->token_hash, $invitation->token_hash)) {
                throw self::notFound();
            }

            $this->assertUsable($locked);

            $pharmacyIds = $locked->livePharmacyIds();

            if ($pharmacyIds === []) {
                throw self::expired();
            }

            // Pendiente: no consume plaza del plan. Sin autor ($actor = null): created_by queda null.
            $center = $this->centers->create([...$attributes, 'status' => Center::STATUS_PENDING], $pharmacyIds, null);
            // Fuera de $fillable: solo los pone este flujo.
            $center->forceFill(['consent_at' => now(), 'center_invitation_id' => $locked->id])->save();
            $locked->forceFill(['used_at' => now(), 'center_id' => $center->id])->save();

            return $center;
        });

        $this->notifyCreator($invitation, $center);

        return $center;
    }

    public function url(string $token): string
    {
        return config('gesfar.app.front_url').'/invitacion-centro/'.$token;
    }

    private function lockFresh(CenterInvitation $invitation): CenterInvitation
    {
        return CenterInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
    }

    private function notifyCreator(CenterInvitation $invitation, Center $center): void
    {
        if ($invitation->created_by === null) {
            return;
        }

        // Sin borrados (scope de SoftDeletes) y solo si sigue activo.
        $creator = User::query()->inCurrentTenant()->whereKey($invitation->created_by)->where('active', true)->first();
        $creator?->notify(new CenterInvitationCompletedMail($center->id, $center->nombre_centro));
    }

    private function sendEmail(CenterInvitation $invitation, string $token): void
    {
        if ($invitation->email === null) {
            return;
        }

        Notification::route('mail', $invitation->email)->notify(new CenterInvitationMail(
            $invitation->tenant_id,
            $this->context->tenant()->name,
            $this->url($token),
            $invitation->expires_at,
        ));
    }
}
