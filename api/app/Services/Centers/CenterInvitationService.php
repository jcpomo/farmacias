<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Enums\CenterInvitationStatus;
use App\Exceptions\ApiException;
use App\Models\CenterInvitation;
use App\Models\User;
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

    public function __construct(private readonly TenantContext $context) {}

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

            $token = $locked->issueToken();
            $locked->save();

            return [$locked, $token];
        });

        $this->sendEmail($fresh, $token);

        return [$fresh, $token];
    }

    public function url(string $token): string
    {
        return config('gesfar.app.front_url').'/invitacion-centro/'.$token;
    }

    private function lockFresh(CenterInvitation $invitation): CenterInvitation
    {
        return CenterInvitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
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
