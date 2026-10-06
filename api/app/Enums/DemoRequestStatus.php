<?php

declare(strict_types=1);

namespace App\Enums;

enum DemoRequestStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Converted = 'converted';
    case Discarded = 'discarded';
}
