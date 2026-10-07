<?php

declare(strict_types=1);

namespace App\Services\Purge;

enum PurgeResult
{
    case Purged;
    case StateChanged;
    case LiveSubscription;
}
