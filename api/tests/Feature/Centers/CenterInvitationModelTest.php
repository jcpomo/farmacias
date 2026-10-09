<?php

declare(strict_types=1);

use App\Enums\CenterInvitationStatus;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\MissingTenantContextException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('deriva el estado: revocada, usada, caducada o pendiente, en ese orden', function () {
    inTenant(makeTenant(), function (): void {
        expect(CenterInvitation::factory()->create()->status())->toBe(CenterInvitationStatus::Pending)
            ->and(CenterInvitation::factory()->expired()->create()->status())->toBe(CenterInvitationStatus::Expired)
            ->and(CenterInvitation::factory()->expired()->used()->create()->status())->toBe(CenterInvitationStatus::Used)
            ->and(CenterInvitation::factory()->used()->revoked()->create()->status())->toBe(CenterInvitationStatus::Revoked);
    });
});

it('filtra por estado con la misma regla que status()', function () {
    inTenant(makeTenant(), function (): void {
        $pending = CenterInvitation::factory()->create();
        $expired = CenterInvitation::factory()->expired()->create();
        $used = CenterInvitation::factory()->expired()->used()->create();
        $revoked = CenterInvitation::factory()->used()->revoked()->create();
        $ids = fn (CenterInvitationStatus $status): array => CenterInvitation::query()->withStatus($status)->pluck('id')->all();

        expect($ids(CenterInvitationStatus::Pending))->toBe([$pending->id])
            ->and($ids(CenterInvitationStatus::Expired))->toBe([$expired->id])
            ->and($ids(CenterInvitationStatus::Used))->toBe([$used->id])
            ->and($ids(CenterInvitationStatus::Revoked))->toBe([$revoked->id]);
    });
});

it('genera tokens de 64 caracteres, guarda solo su hash y caduca a los 14 días', function () {
    $this->travelTo(now()->startOfSecond());
    $tenant = makeTenant();

    [$invitation, $token] = inTenant($tenant, function (): array {
        $invitation = new CenterInvitation(['pharmacy_ids' => [], 'email' => null]);
        $token = $invitation->issueToken();
        $invitation->save();

        return [$invitation, $token];
    });

    expect($token)->toMatch('/^[A-Za-z0-9]{64}$/')
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->expires_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($invitation->toArray())->not->toHaveKey('token_hash')
        ->and(DB::table('center_invitations')->where('token_hash', $token)->exists())->toBeFalse();
});

it('usar o revocar la invitación no cambia su caducidad', function () {
    $tenant = makeTenant();
    $invitation = inTenant($tenant, fn () => CenterInvitation::factory()->create(['expires_at' => now()->addDays(3)->startOfSecond()]));
    $expiresAt = DB::table('center_invitations')->where('id', $invitation->id)->value('expires_at');

    $this->travel(1)->hours();
    inTenant($tenant, fn () => $invitation->forceFill(['used_at' => now()])->save());

    expect(DB::table('center_invitations')->where('id', $invitation->id)->value('expires_at'))->toBe($expiresAt);
});

it('encuentra la invitación por token sin contexto de cliente y en cualquier cliente', function () {
    inTenant(makeTenant(), fn () => CenterInvitation::factory()->create());
    $invitation = inTenant(makeTenant(), fn () => CenterInvitation::factory()->withToken(str_repeat('x', 64))->create());

    expect(CenterInvitation::findByPlainToken(str_repeat('x', 64))?->id)->toBe($invitation->id)
        ->and(CenterInvitation::findByPlainToken(str_repeat('y', 64)))->toBeNull()
        ->and(fn () => CenterInvitation::query()->count())->toThrow(MissingTenantContextException::class);
});

it('las farmacias vivas excluyen las borradas', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    inTenant($tenant, function () use ($owner): void {
        $a = Pharmacy::factory()->create(['name' => 'Farmacia B']);
        $b = Pharmacy::factory()->create(['name' => 'Farmacia A']);
        $gone = Pharmacy::factory()->create();
        $gone->delete();
        $invitation = CenterInvitation::factory()->create(['pharmacy_ids' => [$a->id, $b->id, $gone->id]]);

        expect($invitation->livePharmacies()->pluck('name')->all())->toBe(['Farmacia A', 'Farmacia B'])
            ->and($invitation->livePharmacyIds())->toBe([$a->id, $b->id]);

        CenterInvitation::hydratePharmacies([$invitation], $owner);
        expect($invitation->getRelation('pharmacies')->pluck('id')->all())->toBe([$b->id, $a->id]);
    });
});

it('enlaza centro e invitación en los dos sentidos y una invitación crea como mucho un centro', function () {
    inTenant(makeTenant(), function (): void {
        $invitation = CenterInvitation::factory()->used()->create();
        $center = Center::factory()->create();
        $center->forceFill(['center_invitation_id' => $invitation->id])->save();
        $invitation->forceFill(['center_id' => $center->id])->save();

        $other = Center::factory()->create();
        expect(fn () => $other->forceFill(['center_invitation_id' => $invitation->id])->save())->toThrow(QueryException::class);

        // Borrar en firme la invitación deja el centro sin referencia.
        DB::table('center_invitations')->where('id', $invitation->id)->delete();
        expect($center->fresh()?->center_invitation_id)->toBeNull();
    });
});

it('borrar en firme el centro deja la invitación sin centro', function () {
    inTenant(makeTenant(), function (): void {
        $center = Center::factory()->create();
        $invitation = CenterInvitation::factory()->used()->create(['center_id' => $center->id]);

        $center->forceDelete();

        expect($invitation->fresh()?->center_id)->toBeNull();
    });
});
