<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Shipment;
use App\Support\Api\ErrorCode;
use App\Support\Shipments\ShipmentStateMachine;

it('conoce las transiciones de la especificación y nada más', function () {
    $allowed = [];

    foreach (['publish', 'depart', 'deliver', 'fail', 'return', 'cancel'] as $action) {
        foreach (array_keys(Shipment::STATUS_LABELS) as $status) {
            if (ShipmentStateMachine::can($action, $status)) {
                $allowed[] = "{$action}:{$status}→".ShipmentStateMachine::target($action, $status);
            }
        }
    }

    expect($allowed)->toBe([
        'publish:draft→pending',
        'depart:pending→in_transit',
        'deliver:in_transit→delivered',
        'fail:in_transit→failed',
        'return:in_transit→returned',
        'cancel:draft→cancelled',
        'cancel:pending→cancelled',
    ]);
});

it('una transición no permitida es un 422 INVALID_TRANSITION con el estado en español', function () {
    try {
        ShipmentStateMachine::target('publish', Shipment::STATUS_IN_TRANSIT);
        $this->fail('Debía lanzar ApiException.');
    } catch (ApiException $e) {
        expect($e->errorCode)->toBe(ErrorCode::InvalidTransition)
            ->and($e->status)->toBe(422)
            ->and($e->getMessage())->toBe('No se puede publicar un albarán en estado «En ruta».');
    }
});

it('solo se editan borradores y pendientes; los cuatro cierres son finales', function () {
    expect(ShipmentStateMachine::isEditable('draft'))->toBeTrue()
        ->and(ShipmentStateMachine::isEditable('pending'))->toBeTrue()
        ->and(ShipmentStateMachine::isEditable('in_transit'))->toBeFalse()
        ->and(array_values(array_filter(array_keys(Shipment::STATUS_LABELS), ShipmentStateMachine::isFinal(...))))
        ->toBe(['delivered', 'failed', 'cancelled', 'returned']);

    expect(fn () => ShipmentStateMachine::assertEditable('delivered'))
        ->toThrow(ApiException::class, 'Solo se pueden editar albaranes en borrador o pendientes.');
});
