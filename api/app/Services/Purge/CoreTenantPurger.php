<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\TenantDataPurger;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos del hito 1/2: usuarios, tokens, roles del team, farmacias, consentimientos, avisos y suscripciones.
 */
final class CoreTenantPurger implements TenantDataPurger
{
    public function purge(Tenant $tenant): void
    {
        $id = $tenant->id;
        $userIds = DB::table('users')->where('tenant_id', $id)->pluck('id');
        $emails = DB::table('users')->whereIn('id', $userIds)->pluck('email');

        DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->whereIn('tokenable_id', $userIds)->delete();
        DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        DB::table('password_set_tokens')->whereIn('email', $emails)->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->whereIn('user_id', $userIds)->delete();
        }
        DB::table('model_has_roles')->where('team_id', $id)->delete();
        DB::table('model_has_permissions')->where('team_id', $id)->delete();
        DB::table('roles')->where('team_id', $id)->delete();
        DB::table('pharmacy_user')->whereIn('user_id', $userIds)->delete();
        DB::table('pharmacies')->where('tenant_id', $id)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        DB::table('tenant_consents')->where('tenant_id', $id)->delete();
        DB::table('tenant_notices')->where('tenant_id', $id)->delete();

        $subscriptionIds = DB::table('subscriptions')->where('tenant_id', $id)->pluck('id');
        DB::table('subscription_items')->whereIn('subscription_id', $subscriptionIds)->delete();
        DB::table('subscriptions')->whereIn('id', $subscriptionIds)->delete();
    }
}
