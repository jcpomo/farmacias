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
    case LastPharmacy = 'LAST_PHARMACY';
    case UserExistsInactive = 'USER_EXISTS_INACTIVE';
    case RoleProtected = 'ROLE_PROTECTED';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case SubscriptionRequired = 'SUBSCRIPTION_REQUIRED';
    case PlanLimitReached = 'PLAN_LIMIT_REACHED';
    case PlanBelowUsage = 'PLAN_BELOW_USAGE';
    case GeocoderUnavailable = 'GEOCODER_UNAVAILABLE';
    case InvitationExpired = 'INVITATION_EXPIRED';
    case TwoFactorRequired = 'TWO_FACTOR_REQUIRED';
    case TwoFactorChallengeExpired = 'TWO_FACTOR_CHALLENGE_EXPIRED';
    case CaptchaUnavailable = 'CAPTCHA_UNAVAILABLE';
    case ExportFailed = 'EXPORT_FAILED';
    case PaymentProviderError = 'PAYMENT_PROVIDER_ERROR';
    case PaymentProviderUnavailable = 'PAYMENT_PROVIDER_UNAVAILABLE';
    case HttpError = 'HTTP_ERROR';
    case ServerError = 'SERVER_ERROR';
}
