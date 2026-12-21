<?php

namespace App\Providers;

use App\Contracts\BillingGateway;
use App\Contracts\CaptchaVerifier;
use App\Contracts\Geocoder;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Channels\TenantDatabaseChannel;
use App\Services\Billing\StripeBillingGateway;
use App\Services\Captcha\TurnstileVerifier;
use App\Services\Geocoding\NominatimGeocoder;
use App\Services\Purge\AuditPurger;
use App\Services\Purge\CentersPurger;
use App\Services\Purge\CoreTenantPurger;
use App\Services\Purge\FilesPurger;
use App\Services\Purge\IncidentsPurger;
use App\Services\Purge\NotificationsPurger;
use App\Services\Purge\ShipmentsPurger;
use App\Services\Purge\TenantPurger;
use App\Support\Billing\PlanUsage;
use App\Support\Http\ClientIp;
use App\Support\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Laravel\Cashier\Cashier;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);

        $this->app->bind(BillingGateway::class, StripeBillingGateway::class);
        $this->app->bind(Geocoder::class, NominatimGeocoder::class);
        $this->app->bind(CaptchaVerifier::class, TurnstileVerifier::class);
        // Canal database de los avisos (hito 6A): guarda tenant_id desde TenantContext. ChannelManager lo resuelve por esta clase.
        $this->app->bind(DatabaseChannel::class, TenantDatabaseChannel::class);

        // Los purgadores de módulos van en ESTE mismo array, ANTES de CoreTenantPurger (tag() añade al final).
        // ShipmentsPurger, el primero: la firma de un albarán apunta a files y los albaranes, a centros y farmacias.
        // IncidentsPurger, antes de CentersPurger: las incidencias apuntan a centros y a usuarios.
        // AuditPurger, justo antes de CoreTenantPurger: audit_logs apunta a tenants y a users.
        $this->app->tag([ShipmentsPurger::class, IncidentsPurger::class, FilesPurger::class, CentersPurger::class, NotificationsPurger::class, AuditPurger::class, CoreTenantPurger::class], 'gesfar.purgers');
        $this->app->when(TenantPurger::class)
            ->needs('$purgers')
            ->giveTagged('gesfar.purgers');

        Cashier::useCustomerModel(Tenant::class);
        Cashier::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Los textos de usuario interpolados en emails (nombres, mensajes) no pueden formar enlaces markdown.
        Markdown::withSecuredEncoding();

        // Política única de contraseña: alta, recuperación y cambio desde el perfil.
        PasswordRule::defaults(fn () => PasswordRule::min(8)->letters()->numbers());

        // Todos los limitadores por IP usan ClientIp::for(): el login y el segundo paso llegan desde el servidor de Next,
        // que reenvía la IP del navegador con INTERNAL_PROXY_SECRET (hito 8).
        // Login (hito 7, §4.2): 5 por minuto por email+IP y, sumando todos los emails, 30 por minuto y 200 por hora por IP.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(self::loginKey($request->input('email')).'|'.ClientIp::for($request)),
            Limit::perMinute(30)->by('login-ip|'.ClientIp::for($request)),
            Limit::perHour(200)->by('login-ip-hour|'.ClientIp::for($request)),
        ]);
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(5)->by((string) ClientIp::for($request)));
        RateLimiter::for('demo', fn (Request $request) => Limit::perMinute(5)->by((string) ClientIp::for($request)));
        RateLimiter::for('signup', fn (Request $request) => [
            Limit::perMinute(3)->by('signup-min|'.ClientIp::for($request)),
            Limit::perHour(10)->by('signup-hour|'.ClientIp::for($request)),
        ]);
        // Invitaciones a centros: 20 por hora y cliente entre altas y reenvíos (spec del hito 4, §3.5).
        // Sin centers.create la petición acaba en 403: no consume el cupo compartido del cliente.
        RateLimiter::for('center-invitations-create', fn (Request $request) => self::canCreateCenters($request)
            ? Limit::perHour(20)->by('center-invitations-create|'.self::tenantKey($request))
            : Limit::none());
        RateLimiter::for('center-invitation', fn (Request $request) => Limit::perMinute(30)->by('center-invitation|'.ClientIp::for($request)));
        // Comprobación de salud (hito 7, §3.4): el healthcheck de Docker (y un monitor futuro) van muy por debajo.
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by('health|'.ClientIp::for($request)));
        // Errores de la web (hito 8, §3.3): como mucho 5 por carga de página; esto frena a quien abuse de la ruta pública.
        // Las IPv6 cuentan por su /64: si no, cada dirección del mismo /64 tendría su propio cupo.
        RateLimiter::for('client-errors', fn (Request $request) => Limit::perMinute(10)->by('client-errors|'.ClientIp::bucket((string) ClientIp::for($request))));
        // Gestión de la propia verificación en dos pasos (hito 7, §4.1): frena la fuerza bruta del código al confirmar.
        RateLimiter::for('two-factor-manage', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perMinute(10)->by('two-factor-manage|'.($user instanceof User ? 'user:'.$user->id : 'ip:'.ClientIp::for($request)));
        });
        // Segundo paso del login (hito 7, §4.1): 5 por minuto por reto y por IP.
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('two-factor-challenge|'.hash('sha256', self::stringInput($request, 'challenge'))),
            Limit::perMinute(5)->by('two-factor-ip|'.ClientIp::for($request)),
        ]);

        PlanUsage::registerCounter('pharmacies', fn (): int => Pharmacy::query()->count());
        // Plazas de «trabajadores»: solo usuarios activos, incluido el Titular (hito 3, §2).
        PlanUsage::registerCounter('users', fn (): int => User::query()->inCurrentTenant()->where('active', true)->count());
        // Plazas de «centros»: solo los centros activos no borrados (hito 4, §2).
        PlanUsage::registerCounter('centers', fn (): int => Center::query()->where('status', Center::STATUS_ACTIVE)->count());
    }

    /**
     * El limitador corre antes que ResolveTenant: se fija el equipo de permisos de forma transitoria y se descartan
     * las relaciones cargadas para no dejar en el usuario roles de un equipo equivocado.
     */
    private static function canCreateCenters(Request $request): bool
    {
        $user = $request->user();

        if (! $user instanceof User || $user->tenant_id === null) {
            return false;
        }

        $previous = getPermissionsTeamId();
        setPermissionsTeamId($user->tenant_id);

        try {
            return $user->checkPermissionTo('centers.create');
        } finally {
            setPermissionsTeamId($previous);
            $user->unsetRelation('roles')->unsetRelation('permissions');
        }
    }

    private static function tenantKey(Request $request): string
    {
        $user = $request->user();

        return $user instanceof User && $user->tenant_id !== null ? 'tenant:'.$user->tenant_id : 'ip:'.ClientIp::for($request);
    }

    private static function stringInput(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    private static function loginKey(mixed $email): string
    {
        return is_string($email) ? Str::lower(trim($email)) : '';
    }
}
