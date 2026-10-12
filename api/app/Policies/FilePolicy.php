<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Api\ErrorCode;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Un archivo se autoriza con la Policy de su ficha dueña (los adjuntos de un comentario, con la de su incidencia). Si la ficha no existe o está borrada, 404.
 */
final class FilePolicy
{
    public function view(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            $owner instanceof Pharmacy => $this->ownerAbility($user, 'view', $owner),
            // Documentos y foto del centro: los ve quien ve el centro.
            $owner instanceof Center => $this->ownerAbility($user, 'view', $owner),
            // Firma y fotos de un albarán: las ve quien ve el albarán (no en la papelera: fileable es null → 404).
            $owner instanceof Shipment => $this->ownerAbility($user, 'view', $owner),
            // Adjuntos de una incidencia o de sus comentarios: los ve quien ve la incidencia.
            $owner instanceof Incident => $this->ownerAbility($user, 'view', $owner),
            $owner instanceof IncidentComment => $this->incidentCommentAbility($user, 'view', $owner),
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR && $owner->is($user) => Response::allow(),
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR => $this->ownerAbility($user, 'view', $owner),
            $owner instanceof User => $this->ownerAbility($user, 'viewFiles', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    public function delete(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            // Regla de editar la incidencia o el comentario del que cuelgan (hito 6B, §3.4). El estado (sin resolver) lo
            // revalida IncidentAttachments::delete con la incidencia bloqueada.
            $owner instanceof Incident => $this->ownerAbility($user, 'update', $owner),
            $owner instanceof IncidentComment => $this->incidentCommentAbility($user, 'updateComment', $owner),
            $owner instanceof Pharmacy => $this->ownerAbility($user, 'update', $owner),
            $owner instanceof Center && $file->category === File::CATEGORY_AVATAR => $this->centerAvatarDeletion($user, $owner),
            $owner instanceof Center => $this->ownerAbility($user, 'manageDocuments', $owner),
            $owner instanceof Shipment => $this->shipmentFileDeletion($user, $owner),
            // El avatar solo se cambia o se borra desde el perfil (/me/avatar).
            $owner instanceof User && $file->category === File::CATEGORY_AVATAR => Response::deny(),
            $owner instanceof User => $this->ownerAbility($user, 'update', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    /**
     * La foto del centro solo se cambia o se borra desde /centers/{id}/avatar: 403 si se ve el centro, 404 si no.
     */
    private function centerAvatarDeletion(User $user, Center $center): Response
    {
        $view = $this->ownerAbility($user, 'view', $center);

        return $view->allowed() ? Response::deny() : $view;
    }

    /**
     * La firma y las fotos de un albarán son prueba de la entrega: no se borran (403 si se ve el albarán, 404 si no).
     * Solo desaparecen con el borrado definitivo del albarán.
     */
    private function shipmentFileDeletion(User $user, Shipment $shipment): Response
    {
        $view = $this->ownerAbility($user, 'view', $shipment);

        return $view->allowed()
            ? Response::deny('La firma y las fotos de un albarán no se pueden borrar.', ErrorCode::Forbidden->value)
            : $view;
    }

    private function ownerAbility(User $user, string $ability, Pharmacy|User|Center|Shipment|Incident $owner): Response
    {
        return Gate::forUser($user)->inspect($ability, $owner);
    }

    /**
     * Un comentario se autoriza con IncidentPolicy sobre su incidencia: `view` (ver la incidencia) o `updateComment`
     * (autor en 15 minutos o incidents.update).
     */
    private function incidentCommentAbility(User $user, string $ability, IncidentComment $comment): Response
    {
        $incident = $comment->incident;

        if (! $incident instanceof Incident) {
            return Response::denyAsNotFound();
        }

        return $ability === 'view'
            ? Gate::forUser($user)->inspect('view', $incident)
            : Gate::forUser($user)->inspect($ability, [$incident, $comment]);
    }
}
