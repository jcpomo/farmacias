<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Soporte (hito 7, §4.1): restablece la verificación en dos pasos de cualquier usuario, también del Super-administrador.
 * En los usuarios de cliente queda en su auditoría con autor «Sistema».
 */
class ResetTwoFactor extends Command
{
    protected $signature = 'gesfar:reset-two-factor {email : email del usuario}';

    protected $description = 'Restablece la verificación en dos pasos de un usuario y cierra sus sesiones';

    public function handle(TwoFactorAuthenticator $twoFactor): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No existe ningún usuario con el email {$email}.");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled()) {
            $this->warn("El usuario {$email} no tiene activada la verificación en dos pasos. No se ha cambiado nada.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($user, $twoFactor): void {
            // Orden de bloqueo (ver TwoFactorChallenges): primero el usuario, después sus retos.
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $twoFactor->reset($locked);
            Audit::recordForUserTenant('user.two_factor_reset', $locked, null, Audit::SYSTEM_ACTOR);
        });

        $this->info("Verificación en dos pasos restablecida para {$email}. Sus sesiones se han cerrado.");

        return self::SUCCESS;
    }
}
