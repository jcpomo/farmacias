<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Un archivo se autoriza con la Policy de su ficha dueña. Si la ficha no existe o está borrada, 404.
 */
final class FilePolicy
{
    public function view(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            $owner instanceof Pharmacy => Gate::forUser($user)->inspect('view', $owner),
            default => Response::denyAsNotFound(),
        };
    }

    public function delete(User $user, File $file): Response
    {
        $owner = $file->fileable;

        return match (true) {
            $owner instanceof Pharmacy => Gate::forUser($user)->inspect('update', $owner),
            default => Response::denyAsNotFound(),
        };
    }
}
