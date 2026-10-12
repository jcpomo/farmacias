<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\StoreIncidentAttachmentsRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\User;
use App\Services\Incidents\IncidentAttachments;

/**
 * Adjuntos añadidos a una incidencia ya creada. Responde 200 con la ficha. La descarga y el borrado van por /files.
 */
class IncidentAttachmentController extends Controller
{
    public function store(StoreIncidentAttachmentsRequest $request, Incident $incident, IncidentAttachments $attachments): IncidentResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        return IncidentResource::detail($attachments->add($incident, $request->uploads(), $actor));
    }
}
