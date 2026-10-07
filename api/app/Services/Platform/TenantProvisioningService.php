<?php

declare(strict_types=1);

namespace App\Services\Platform;

use App\Enums\BillingStatus;
use App\Enums\DemoRequestStatus;
use App\Enums\TenantStatus;
use App\Models\DemoRequest;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\PasswordLinks;
use App\Support\Billing\PlanQuantities;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\TenantRoleProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TenantProvisioningService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantRoleProvisioner $roles,
        private readonly PasswordLinks $passwordLinks,
    ) {}

    /**
     * @param  array{tenant: array<string, mixed>, pharmacy: array<string, mixed>, owner: array<string, mixed>, plan: array{pharmacies: int, centers: int, users: int}, mode: string, demo_request_id?: int|null}  $data
     */
    public function provision(array $data): Tenant
    {
        /** @var array{0: Tenant, 1: User} $result */
        $result = DB::transaction(function () use ($data): array {
            $plan = PlanQuantities::fromArray($data['plan']);
            $complimentary = $data['mode'] === 'complimentary';

            $tenant = new Tenant($data['tenant']);
            $tenant->status = TenantStatus::Active;
            $tenant->forceFill([
                'billing_status' => $complimentary ? BillingStatus::Complimentary : BillingStatus::Trialing,
                'trial_ends_at' => $complimentary ? null : now()->addDays((int) config('gesfar.billing.trial_days')),
                'max_pharmacies' => $plan->pharmacies,
                'max_centers' => $plan->centers,
                'max_users' => $plan->users,
            ]);
            $tenant->save();

            $owner = $this->context->runAs($tenant, function () use ($tenant, $data): User {
                $this->roles->provision($tenant);

                $pharmacy = Pharmacy::query()->create($data['pharmacy']);

                $owner = new User($data['owner']);
                $owner->tenant_id = $tenant->id;
                $owner->password = Hash::make(Str::random(64));
                $owner->save();

                $owner->assignRole(BaseRole::OWNER);
                $owner->pharmacies()->attach($pharmacy->id);

                return $owner;
            });

            if (! empty($data['demo_request_id'])) {
                $updated = DemoRequest::query()
                    ->whereKey($data['demo_request_id'])
                    ->where('status', '!=', DemoRequestStatus::Converted->value)
                    ->update([
                        'status' => DemoRequestStatus::Converted->value,
                        'tenant_id' => $tenant->id,
                    ]);

                if ($updated === 0) {
                    throw ValidationException::withMessages(['demo_request_id' => ['La solicitud de demo ya se ha convertido en cliente.']]);
                }
            }

            return [$tenant, $owner];
        });

        [$tenant, $owner] = $result;
        $this->passwordLinks->sendSetPasswordLink($owner);

        return $tenant;
    }
}
