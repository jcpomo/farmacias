<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Shipment;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * 404 si el albarán no es visible (no se revela que existe), 403 si se ve pero falta el permiso (hito 5, §3.4).
 * Las acciones no comprueban quién es el conductor: la oficina puede registrarlas en su nombre. El estado lo valida
 * ShipmentWorkflow (422 INVALID_TRANSITION), no la Policy.
 */
final class ShipmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('shipments.view');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('shipments.create');
    }

    /**
     * Candidatos a conductor: quien crea o edita albaranes.
     */
    public function assignDriver(User $user): bool
    {
        return $user->checkPermissionTo('shipments.create') || $user->checkPermissionTo('shipments.update');
    }

    public function view(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.view');
    }

    public function update(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.update');
    }

    public function delete(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.delete');
    }

    public function restore(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.restore');
    }

    public function forceDelete(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.force_delete');
    }

    public function publish(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.publish');
    }

    public function depart(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.depart');
    }

    public function deliver(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.deliver');
    }

    public function fail(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.fail');
    }

    /**
     * Devolución (`return` es palabra reservada en PHP; la ability se llama registerReturn).
     */
    public function registerReturn(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.return');
    }

    public function cancel(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.cancel');
    }

    public function addTemperature(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.add_temperature');
    }

    public function addPhoto(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.add_photo');
    }

    public function downloadPdf(User $user, Shipment $shipment): Response
    {
        return $this->authorizeOn($user, $shipment, 'shipments.download_pdf');
    }

    private function authorizeOn(User $user, Shipment $shipment, string $permission): Response
    {
        if (! $shipment->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
