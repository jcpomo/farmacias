<?php

declare(strict_types=1);

namespace App\Enums;

enum CenterInvitationStatus: string
{
    case Pending = 'pending';
    case Used = 'used';
    case Expired = 'expired';
    case Revoked = 'revoked';
}
