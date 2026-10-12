<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentAttachments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FileController extends Controller
{
    public function __construct(private readonly FileStorage $storage) {}

    public function url(File $file): JsonResponse
    {
        return response()->json(['data' => $this->storage->temporaryUrl($file)]);
    }

    /**
     * Los adjuntos de incidencias se borran con la incidencia bloqueada y las reglas revalidadas (IncidentAttachments);
     * el resto, directamente.
     */
    public function destroy(Request $request, File $file, IncidentAttachments $attachments): Response
    {
        if (IncidentAttachments::owns($file)) {
            $actor = $request->user();
            assert($actor instanceof User);
            $attachments->delete($file, $actor);
        } else {
            $this->storage->delete($file);
        }

        return response()->noContent();
    }
}
