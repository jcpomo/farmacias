<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\StagingDemoSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

const STAGING_TEST_PASSWORD = 'staging-demo-password';

beforeEach(function () {
    config(['gesfar.app.staging_demo_password' => STAGING_TEST_PASSWORD]);
});

function stagingSeed(): void
{
    test()->artisan('db:seed', ['--class' => StagingDemoSeeder::class, '--force' => true])->assertSuccessful();
}

it('crea dos clientes de cortesía con farmacias, centros, usuarios de cada rol, albaranes e incidencias', function () {
    Notification::fake();
    Mail::fake();

    stagingSeed();

    $tenants = Tenant::query()->orderBy('id')->get();
    expect($tenants->pluck('name')->all())->toBe(['Farmacias Demo Norte', 'Farmacias Demo Sur']);

    $year = now()->timezone((string) config('gesfar.app.display_timezone'))->year;

    foreach ($tenants as $index => $tenant) {
        $slug = StagingDemoSeeder::TENANTS[$index]['slug'];
        expect($tenant->billing_status)->toBe(BillingStatus::Complimentary)
            ->and($tenant->max_users)->toBe(10);

        inTenant($tenant, function () use ($slug, $year): void {
            $pharmacyIds = Pharmacy::query()->pluck('id')->all();
            expect($pharmacyIds)->toHaveCount(2)
                ->and(Center::query()->count())->toBe(2)
                ->and(Shipment::query()->orderBy('id')->pluck('code')->all())->toBe(["ALB-{$year}-0001", "ALB-{$year}-0002"])
                ->and(Shipment::query()->orderBy('id')->pluck('status')->all())->toBe([Shipment::STATUS_DRAFT, Shipment::STATUS_PENDING])
                ->and(Shipment::query()->whereNotIn('pharmacy_id', $pharmacyIds)->count())->toBe(0)
                ->and(Incident::query()->pluck('code')->all())->toBe(["INC-{$year}-0001"])
                ->and(Incident::query()->firstOrFail()->description)->toContain('no enfría')
                ->and(IncidentComment::query()->count())->toBe(1);

            $users = User::inCurrentTenant()->orderBy('id')->get();
            expect($users->pluck('email')->all())->toBe(array_map(
                fn (string $handle): string => StagingDemoSeeder::email($slug, $handle),
                ['titular', 'farmaceutico', 'tecnico', 'conductor'],
            ))
                ->and($users->map(fn (User $user): array => $user->getRoleNames()->all())->all())
                ->toBe([['Titular'], ['Farmacéutico'], ['Técnico'], ['Conductor']])
                ->and($users[2]->centers()->count())->toBe(1);

            foreach ($users as $user) {
                expect(Hash::check(STAGING_TEST_PASSWORD, $user->password))->toBeTrue()
                    ->and($user->password_set_at)->not->toBeNull()
                    ->and($user->active)->toBeTrue();
            }
        });
    }

    Notification::assertNothingSent();
    Mail::assertNothingSent();
});

it('no duplica nada si se ejecuta otra vez', function () {
    stagingSeed();
    stagingSeed();

    expect(Tenant::query()->count())->toBe(2)
        ->and(User::query()->count())->toBe(8);
});

it('se niega a ejecutarse fuera de staging', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => $this->artisan('db:seed', ['--class' => StagingDemoSeeder::class, '--force' => true])->run())
        ->toThrow(RuntimeException::class, 'StagingDemoSeeder solo puede ejecutarse en staging.');
    expect(Tenant::query()->count())->toBe(0);
});

it('exige STAGING_DEMO_PASSWORD de 12 caracteres como mínimo', function (?string $password) {
    config(['gesfar.app.staging_demo_password' => $password]);

    expect(fn () => $this->artisan('db:seed', ['--class' => StagingDemoSeeder::class, '--force' => true])->run())
        ->toThrow(RuntimeException::class, 'STAGING_DEMO_PASSWORD');
    expect(Tenant::query()->count())->toBe(0);
})->with([null, 'corta']);

it('los centros de demostración solo llevan emails de dominios reservados', function () {
    stagingSeed();

    foreach (Tenant::query()->get() as $tenant) {
        inTenant($tenant, function (): void {
            foreach (Center::query()->get() as $center) {
                preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+/', (string) json_encode($center->getAttributes()), $matches);
                expect($matches[0])->not->toBeEmpty();
                foreach ($matches[0] as $email) {
                    expect($email)->toMatch('/\.(test|invalid)$/');
                }
            }
        });
    }
});

it('la comprobación de idempotencia es por cliente: crea el que falta', function () {
    makeTenant(['name' => 'Farmacias Demo Norte', 'contact_email' => StagingDemoSeeder::email('norte', 'contacto')]);

    stagingSeed();

    expect(Tenant::query()->orderBy('id')->pluck('name')->all())->toBe(['Farmacias Demo Norte', 'Farmacias Demo Sur'])
        ->and(User::query()->count())->toBe(4)
        ->and(User::query()->where('email', StagingDemoSeeder::email('sur', 'titular'))->exists())->toBeTrue();
});
