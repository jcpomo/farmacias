<?php

declare(strict_types=1);

namespace App\Enums;

enum BillingStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Expired = 'expired';
    case Complimentary = 'complimentary';

    public function allowsAccess(): bool
    {
        return $this !== self::Expired;
    }
}
