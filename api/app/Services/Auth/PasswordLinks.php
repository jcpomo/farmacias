<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Password;

final class PasswordLinks
{
    public function sendSetPasswordLink(User $user): void
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker('new_users');
        $user->notify(new SetPasswordNotification($broker->createToken($user)));
    }
}
