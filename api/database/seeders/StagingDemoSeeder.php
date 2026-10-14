<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BillingStatus;
use App\Enums\TenantStatus;
use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Incidents\IncidentCodes;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Shipments\ShipmentCodes;
use App\Support\Tenancy\TenantContext;
use Database\Factories\CenterFactory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Datos ficticios para staging (spec del hito 7, §6): dos clientes con farmacias, centros, usuarios de cada rol base,
 * albaranes e incidencias. Nunca datos de producción. Sin Faker (la imagen se construye sin dependencias de desarrollo).
 * Idempotente por cliente: se salta cada cliente de demostración que ya existe (por su email de contacto) y crea el
 * que falte. Todos los emails van a dominios reservados (`.test`), también los de las fichas de los centros.
 */
class StagingDemoSeeder extends Seeder
{
    public const DOMAIN = 'demo.gesfar.test';

    /** @var list<array{slug: string, name: string, city: string}> */
    public const TENANTS = [
        ['slug' => 'norte', 'name' => 'Farmacias Demo Norte', 'city' => 'Valencia'],
        ['slug' => 'sur', 'name' => 'Farmacias Demo Sur', 'city' => 'Alicante'],
    ];

    public function run(PermissionCatalog $catalog, TenantRoleProvisioner $roles, TenantContext $context): void
    {
        if (! app()->environment(['staging', 'testing'])) {
            throw new RuntimeException('StagingDemoSeeder solo puede ejecutarse en staging.');
        }

        $password = (string) config('gesfar.app.staging_demo_password');
        if (mb_strlen($password) < 12) {
            throw new RuntimeException('Define STAGING_DEMO_PASSWORD (12 caracteres como mínimo) antes de sembrar staging.');
        }

        $catalog->sync();

        foreach (self::TENANTS as $definition) {
            if (Tenant::query()->where('contact_email', self::email($definition['slug'], 'contacto'))->exists()) {
                $this->command->info("El cliente de demostración {$definition['name']} ya existe: no se cambia.");

                continue;
            }

            DB::transaction(function () use ($definition, $password, $roles, $context): void {
                $tenant = new Tenant(['name' => $definition['name'], 'contact_email' => self::email($definition['slug'], 'contacto')]);
                $tenant->status = TenantStatus::Active;
                $tenant->forceFill([
                    'billing_status' => BillingStatus::Complimentary,
                    'trial_ends_at' => null,
                    'max_pharmacies' => 5,
                    'max_centers' => 5,
                    'max_users' => 10,
                ]);
                $tenant->save();

                $roles->provision($tenant);
                $context->runAs($tenant, function () use ($definition, $password): void {
                    $this->seedTenant($definition, $password);
                });
            });
        }

        $this->command->info('Clientes de demostración creados. Usuarios: titular|farmaceutico|tecnico|conductor.{norte|sur}@'.self::DOMAIN);
    }

    public static function email(string $tenantSlug, string $user): string
    {
        return "{$user}.{$tenantSlug}@".self::DOMAIN;
    }

    /**
     * @param  array{slug: string, name: string, city: string}  $definition
     */
    private function seedTenant(array $definition, string $password): void
    {
        $slug = $definition['slug'];
        $city = $definition['city'];

        $pharmacies = [
            Pharmacy::query()->create(['name' => "Farmacia {$city} Centro", 'city' => $city, 'province' => $city, 'zip_code' => '46001']),
            Pharmacy::query()->create(['name' => "Farmacia {$city} Puerto", 'city' => $city, 'province' => $city, 'zip_code' => '46002']),
        ];

        $owner = $this->user($slug, 'titular', 'Olga', BaseRole::OWNER, $password, $pharmacies);
        $this->user($slug, 'farmaceutico', 'Luis', BaseRole::PHARMACIST, $password, $pharmacies);
        $technician = $this->user($slug, 'tecnico', 'Ana', BaseRole::TECHNICIAN, $password, [$pharmacies[0]]);
        $driver = $this->user($slug, 'conductor', 'Pablo', BaseRole::DRIVER, $password, $pharmacies);

        $centers = [];
        foreach (['Los Olivos', 'El Pinar'] as $index => $name) {
            $center = Center::query()->create(array_replace(CenterFactory::payload(), [
                'nombre_centro' => "Residencia {$name} ({$city})",
                'ciudad' => $city,
                'provincia' => $city,
                ...self::centerContacts($slug, $index),
            ]));
            $center->forceFill(['created_by' => $owner->id])->save();
            $center->pharmacies()->attach($pharmacies[$index]->id);
            $centers[] = $center;
        }

        $technician->centers()->attach($centers[0]->id);

        $this->shipment($pharmacies[0], $centers[0], $owner, null, Shipment::STATUS_DRAFT);
        $this->shipment($pharmacies[1], $centers[1], $owner, $driver, Shipment::STATUS_PENDING);

        $incident = new Incident([
            'incident_date' => now()->toDateString(),
            'title' => 'Nevera de la planta 2 sin frío',
            'description' => '<p>La nevera de la planta 2 no enfría desde esta mañana.</p>',
        ]);
        $incident->forceFill([
            'code' => IncidentCodes::next(),
            'center_id' => $centers[0]->id,
            'status' => Incident::STATUS_OPEN,
            'created_by' => $technician->id,
            'updated_by' => $technician->id,
        ])->save();

        $incident->timeline()->create([
            'user_id' => $owner->id,
            'type' => IncidentComment::TYPE_COMMENT,
            'body' => '<p>Avisado el servicio técnico.</p>',
        ]);
    }

    /**
     * Contactos de la ficha del centro con emails de demostración (los de CenterFactory son de dominios reales).
     *
     * @return array<string, mixed>
     */
    private static function centerContacts(string $tenantSlug, int $index): array
    {
        $payload = CenterFactory::payload();
        $email = fn (string $handle): string => self::email($tenantSlug, "{$handle}.centro{$index}");

        return [
            'director' => [...$payload['director'], 'email' => $email('direccion')],
            'supervisor' => [...$payload['supervisor'], 'email' => $email('supervision')],
            'medicos' => array_map(
                fn (array $medico, int $position): array => [...$medico, 'email' => $email("medico{$position}")],
                $payload['medicos'],
                array_keys($payload['medicos']),
            ),
        ];
    }

    /**
     * @param  list<Pharmacy>  $pharmacies
     */
    private function user(string $tenantSlug, string $handle, string $name, string $role, string $password, array $pharmacies): User
    {
        $user = new User([
            'name' => $name,
            'last_name' => 'Demo '.Str::ucfirst($tenantSlug),
            'email' => self::email($tenantSlug, $handle),
        ]);
        $user->tenant_id = app(TenantContext::class)->id();
        $user->password = $password;
        $user->password_set_at = now();
        $user->save();

        $user->assignRole($role);
        $user->pharmacies()->attach(array_map(fn (Pharmacy $pharmacy): int => $pharmacy->id, $pharmacies));

        return $user;
    }

    private function shipment(Pharmacy $pharmacy, Center $center, User $creator, ?User $driver, string $status): void
    {
        $shipment = new Shipment([
            'type' => Shipment::TYPE_RESIDENCIA,
            'pharmacy_id' => $pharmacy->id,
            'center_id' => $center->id,
            'driver_id' => $driver?->id,
            'scheduled_at' => now()->addDay()->setTime(8, 0),
            'num_packages' => 2,
            'num_containers' => 1,
        ]);
        $shipment->forceFill([
            'uuid' => (string) Str::uuid(),
            'code' => ShipmentCodes::next(),
            'status' => $status,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
        ])->save();

        $shipment->items()->create([
            'position' => 1,
            'name' => 'Omeprazol 20 mg',
            'national_code' => '123456',
            'quantity' => 2,
        ]);
    }
}
