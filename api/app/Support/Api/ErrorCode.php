<?php

declare(strict_types=1);

namespace App\Support\Api;

enum ErrorCode: string
{
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case NotFound = 'NOT_FOUND';
    case ValidationFailed = 'VALIDATION_FAILED';
    case InvalidTransition = 'INVALID_TRANSITION';
    case TenantSuspended = 'TENANT_SUSPENDED';
    case UserDisabled = 'USER_DISABLED';
    case InvalidCredentials = 'INVALID_CREDENTIALS';
    case LastOwner = 'LAST_OWNER';
    case ResourceInUse = 'RESOURCE_IN_USE';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case HttpError = 'HTTP_ERROR';
    case ServerError = 'SERVER_ERROR';
}
