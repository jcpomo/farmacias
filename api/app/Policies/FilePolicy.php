<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Center;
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
            $owner instanceof Pharmacy => $this->ownerAbility($user, 'view', $owner),
            // Documentos y foto del centro: los ve quien ve el centro.
            $owner instanceof Center => $this->ownerAbility($user, 'view', $owner),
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
            $owner instanceof Pharmacy => $this->ownerAbility($user, 'update', $owner),
            $owner instanceof Center && $file->category === File::CATEGORY_AVATAR => $this->centerAvatarDeletion($user, $owner),
            $owner instanceof Center => $this->ownerAbility($user, 'manageDocuments', $owner),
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

    private function ownerAbility(User $user, string $ability, Pharmacy|User|Center $owner): Response
    {
        return Gate::forUser($user)->inspect($ability, $owner);
    }
}
