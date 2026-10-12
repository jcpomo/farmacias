<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Incidents\IncidentAbilities;
use App\Support\Incidents\IncidentStateMachine;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

it('la técnica solo ve las incidencias de sus centros; el farmacéutico y la Titular, todas', function () {
    $s = incidentScenario();
    $mine = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $other = makeIncident($s['tenant'], $s['otherCenter'], $s['pharmacist']);

    inTenant($s['tenant'], function () use ($s, $mine, $other): void {
        $ids = fn (User $user): array => Incident::query()->visibleTo($user)->orderBy('id')->pluck('id')->all();

        expect($ids($s['technician']))->toBe([$mine->id])
            ->and($ids($s['outsider']))->toBe([$other->id])
            ->and($ids($s['pharmacist']))->toBe([$mine->id, $other->id])
            ->and($ids($s['owner']))->toBe([$mine->id, $other->id])
            ->and($mine->isVisibleTo($s['technician']))->toBeTrue()
            ->and($mine->isVisibleTo($s['outsider']))->toBeFalse();
    });
});

it('sin incidents.view no se ve ninguna, y las de un centro borrado dejan de verse', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);

    inTenant($s['tenant'], function () use ($s, $incident, $driver): void {
        expect(Incident::query()->visibleTo($driver)->count())->toBe(0)
            ->and($incident->isVisibleTo($driver))->toBeFalse();

        $s['center']->delete();

        expect($incident->isVisibleTo($s['owner']))->toBeFalse()
            ->and(Incident::query()->visibleTo($s['owner'])->count())->toBe(0);
    });
});

dataset('transiciones válidas', [
    'abierta → en curso' => ['start', 'open', 'in_progress'],
    'abierta → resuelta' => ['resolve', 'open', 'resolved'],
    'en curso → resuelta' => ['resolve', 'in_progress', 'resolved'],
    'resuelta → abierta' => ['reopen', 'resolved', 'open'],
]);

it('IncidentStateMachine conoce las transiciones válidas', function (string $action, string $from, string $to) {
    expect(IncidentStateMachine::can($action, $from))->toBeTrue()
        ->and(IncidentStateMachine::target($action, $from))->toBe($to);
})->with('transiciones válidas');

it('una transición no válida es 422 INVALID_TRANSITION con el motivo', function (string $action, string $from, string $message) {
    try {
        IncidentStateMachine::target($action, $from);
        $this->fail('Debería haber lanzado ApiException');
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidTransition)
            ->and($e->status)->toBe(422)
            ->and($e->getMessage())->toBe($message);
    }
})->with([
    'en curso → en curso' => ['start', 'in_progress', 'No se puede pasar a «En curso» una incidencia en estado «En curso».'],
    'resuelta → en curso' => ['start', 'resolved', 'No se puede pasar a «En curso» una incidencia en estado «Resuelta».'],
    'resolver una resuelta' => ['resolve', 'resolved', 'No se puede resolver una incidencia en estado «Resuelta».'],
    'reabrir una abierta' => ['reopen', 'open', 'No se puede reabrir una incidencia en estado «Abierta».'],
    'reabrir una en curso' => ['reopen', 'in_progress', 'No se puede reabrir una incidencia en estado «En curso».'],
]);

it('una acción desconocida es un error de programación, no un 422', function () {
    expect(fn () => IncidentStateMachine::target('archive', 'open'))->toThrow(LogicException::class, 'Acción de incidencia desconocida: archive.');
});

it('assertNotResolved deja pasar abiertas y en curso y para las resueltas con 422', function () {
    IncidentStateMachine::assertNotResolved('open');
    IncidentStateMachine::assertNotResolved('in_progress');

    expect(fn () => IncidentStateMachine::assertNotResolved('resolved'))
        ->toThrow(ApiException::class, IncidentStateMachine::RESOLVED);
});

dataset('abilities por persona y estado', [
    'técnica creadora, abierta' => ['technician', 'technician', 'open', ['update' => true, 'start' => true, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'técnica creadora, en curso' => ['technician', 'technician', 'in_progress', ['update' => true, 'start' => false, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'técnica creadora, resuelta' => ['technician', 'technician', 'resolved', ['update' => false, 'start' => false, 'resolve' => false, 'reopen' => false, 'comment' => false, 'delete' => false]],
    'técnica que no la creó, abierta' => ['pharmacist', 'technician', 'open', ['update' => false, 'start' => false, 'resolve' => false, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'farmacéutico, abierta' => ['technician', 'pharmacist', 'open', ['update' => true, 'start' => true, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => false]],
    'farmacéutico, resuelta' => ['technician', 'pharmacist', 'resolved', ['update' => false, 'start' => false, 'resolve' => false, 'reopen' => true, 'comment' => false, 'delete' => false]],
    'Titular, en curso' => ['technician', 'owner', 'in_progress', ['update' => true, 'start' => false, 'resolve' => true, 'reopen' => false, 'comment' => true, 'delete' => true]],
]);

it('IncidentAbilities combina permiso, autoría y estado', function (string $creator, string $viewer, string $status, array $expected) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s[$creator], ['status' => $status]);

    expect(inTenant($s['tenant'], fn () => IncidentAbilities::for($incident, $s[$viewer])))->toBe($expected);
})->with('abilities por persona y estado');

it('el autor edita o borra su comentario durante 15 minutos; después, solo con incidents.update', function () {
    $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC'));
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $denial = fn (User $user): ?string => inTenant($s['tenant'], fn () => IncidentAbilities::commentDenial($user, $comment));

    expect($denial($s['technician']))->toBeNull()
        ->and($denial($s['outsider']))->toBe(IncidentAbilities::NOT_COMMENT_AUTHOR)
        ->and($denial($s['pharmacist']))->toBeNull();

    $this->travelTo(Carbon::parse('2026-10-12 10:14:59', 'UTC'));
    expect($denial($s['technician']))->toBeNull();

    $this->travelTo(Carbon::parse('2026-10-12 10:15:00', 'UTC'));
    expect($denial($s['technician']))->toBe(IncidentAbilities::COMMENT_WINDOW_EXPIRED)
        ->and($denial($s['pharmacist']))->toBeNull();
});

it('can_edit y can_delete solo en comentarios de incidencias sin resolver', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $status = makeIncidentComment($incident, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null]);

    inTenant($s['tenant'], function () use ($s, $incident, $comment, $status): void {
        expect(IncidentAbilities::forEntry($comment, $incident, $s['technician']))->toBe(['can_edit' => true, 'can_delete' => true])
            ->and(IncidentAbilities::forEntry($status, $incident, $s['pharmacist']))->toBe(['can_edit' => false, 'can_delete' => false]);

        $incident->status = Incident::STATUS_RESOLVED;

        expect(IncidentAbilities::forEntry($comment, $incident, $s['pharmacist']))->toBe(['can_edit' => false, 'can_delete' => false]);
    });
});

it('la Policy responde 404 si no se ve, 403 si falta el permiso y da el motivo de los 15 minutos', function () {
    $this->travelTo(Carbon::parse('2026-10-12 10:00:00', 'UTC'));
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['pharmacist']);
    $comment = makeIncidentComment($incident, $s['technician']);

    inTenant($s['tenant'], function () use ($s, $incident, $comment): void {
        $inspect = fn (string $who, string $ability, array $extra = []) => Gate::forUser($s[$who])->inspect($ability, [$incident, ...$extra]);

        expect($inspect('outsider', 'view')->status())->toBe(404)
            ->and($inspect('outsider', 'comment')->status())->toBe(404)
            ->and($inspect('technician', 'view')->allowed())->toBeTrue()
            ->and($inspect('technician', 'comment')->allowed())->toBeTrue()
            ->and($inspect('technician', 'update')->allowed())->toBeFalse()
            ->and($inspect('technician', 'update')->status())->toBeNull()
            ->and($inspect('technician', 'start')->allowed())->toBeFalse()
            ->and($inspect('technician', 'reopen')->allowed())->toBeFalse()
            ->and($inspect('technician', 'addAttachments')->allowed())->toBeFalse()
            ->and($inspect('pharmacist', 'update')->allowed())->toBeTrue()
            ->and($inspect('pharmacist', 'reopen')->allowed())->toBeTrue()
            ->and($inspect('pharmacist', 'delete')->allowed())->toBeFalse()
            ->and($inspect('owner', 'delete')->allowed())->toBeTrue()
            ->and($inspect('technician', 'updateComment', [$comment])->allowed())->toBeTrue()
            ->and($inspect('outsider', 'deleteComment', [$comment])->status())->toBe(404)
            ->and(Gate::forUser($s['technician'])->allows('viewAny', Incident::class))->toBeTrue()
            ->and(Gate::forUser($s['technician'])->allows('create', Incident::class))->toBeTrue();
    });

    // Crear exige también incidents.view (no se puede crear lo que no se va a ver).
    $creatorOnly = makeTenantUser($s['tenant'], ['incidents.create', 'pharmacies.access_all']);
    expect(inTenant($s['tenant'], fn () => Gate::forUser($creatorOnly)->allows('create', Incident::class)))->toBeFalse();

    $this->travelTo(Carbon::parse('2026-10-12 10:16:00', 'UTC'));

    inTenant($s['tenant'], function () use ($s, $incident, $comment): void {
        $response = Gate::forUser($s['technician'])->inspect('deleteComment', [$incident, $comment]);

        expect($response->allowed())->toBeFalse()
            ->and($response->message())->toBe(IncidentAbilities::COMMENT_WINDOW_EXPIRED)
            ->and($response->code())->toBe(ErrorCode::Forbidden->value)
            ->and(Gate::forUser($s['pharmacist'])->inspect('updateComment', [$incident, $comment])->allowed())->toBeTrue();
    });
});
