<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\AvatarRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\Response;

/**
 * Foto del centro: un File de categoría avatar (JPG, PNG o WEBP de hasta 2 MB, validado por contenido).
 */
class CenterAvatarController extends Controller
{
    public function __construct(private readonly FileStorage $storage) {}

    public function store(AvatarRequest $request, Center $center): CenterResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $this->storage->replaceAvatar($center, $request->upload(), $actor);

        return CenterResource::detail($center, $actor);
    }

    public function destroy(Center $center): Response
    {
        $this->storage->deleteAvatar($center);

        return response()->noContent();
    }
}
