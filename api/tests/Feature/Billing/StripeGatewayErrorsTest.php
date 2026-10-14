<?php

declare(strict_types=1);

use App\Contracts\BillingGateway;
use App\Exceptions\ApiException;
use App\Exceptions\TenantHasLiveSubscription;
use App\Services\Billing\StripeBillingGateway;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;

/**
 * Sustituye el cliente HTTP de stripe-php: ninguna prueba sale a Internet.
 *
 * @param  Closure(string, string): array{0: string, 1: int, 2: CaseInsensitiveArray}  $handler  (método, URL) → respuesta
 */
function stripeHttpFake(Closure $handler): void
{
    ApiRequestor::setHttpClient(new class($handler) implements ClientInterface
    {
        public function __construct(private readonly Closure $handler) {}

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            return ($this->handler)($method, $absUrl);
        }
    });
}

/**
 * @param  array<string, mixed>  $body
 * @return array{0: string, 1: int, 2: CaseInsensitiveArray}
 */
function stripeHttpJson(int $status, array $body): array
{
    return [json_encode($body, JSON_THROW_ON_ERROR), $status, new CaseInsensitiveArray([])];
}

beforeEach(function () {
    config(['cashier.secret' => 'sk_test_gesfar']);
    Exceptions::fake();
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

it('sin conexión con Stripe lanza 503 PAYMENT_PROVIDER_UNAVAILABLE y lo registra', function () {
    stripeHttpFake(fn () => throw new ApiConnectionException('Could not connect to Stripe'));

    expect(fn () => app(StripeBillingGateway::class)->prices())->toThrow(function (ApiException $e): void {
        expect($e->status)->toBe(503)->and($e->errorCode)->toBe(ErrorCode::PaymentProviderUnavailable);
    });
    Exceptions::assertReported(ApiConnectionException::class);
});

it('el límite de uso de Stripe también es 503', function () {
    stripeHttpFake(fn () => stripeHttpJson(429, ['error' => ['type' => 'invalid_request_error', 'code' => 'rate_limit', 'message' => 'Too many requests']]));

    expect(fn () => app(StripeBillingGateway::class)->prices())->toThrow(function (ApiException $e): void {
        expect($e->status)->toBe(503)->and($e->errorCode)->toBe(ErrorCode::PaymentProviderUnavailable);
    });
});

it('un error de la API de Stripe lanza 502 PAYMENT_PROVIDER_ERROR', function () {
    stripeHttpFake(fn () => stripeHttpJson(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'No such price: price_pharmacy']]));

    expect(fn () => app(StripeBillingGateway::class)->prices())->toThrow(function (ApiException $e): void {
        expect($e->status)->toBe(502)->and($e->errorCode)->toBe(ErrorCode::PaymentProviderError);
    });
    Exceptions::assertReported(InvalidRequestException::class);
});

it('el portal de facturación responde 502 en JSON sin el mensaje de Stripe', function () {
    stripeHttpFake(fn () => stripeHttpJson(400, ['error' => ['type' => 'invalid_request_error', 'message' => 'No configuration provided']]));
    $this->app->instance(BillingGateway::class, app(StripeBillingGateway::class));
    $tenant = makeTenant(['billing_status' => 'active']);
    $tenant->forceFill(['stripe_id' => 'cus_A'])->save();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->postJson('/api/billing/portal')
        ->assertStatus(502)
        ->assertExactJson([
            'message' => 'El servicio de pagos ha rechazado la operación. Inténtalo de nuevo o contacta con soporte.',
            'code' => 'PAYMENT_PROVIDER_ERROR',
        ]);
});

it('una suscripción viva al preparar la purga sigue siendo TenantHasLiveSubscription', function () {
    stripeHttpFake(fn (string $method, string $url): array => str_contains($url, '/v1/subscriptions')
        ? stripeHttpJson(200, ['object' => 'list', 'url' => '/v1/subscriptions', 'has_more' => false, 'data' => [['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active']]])
        : stripeHttpJson(200, ['object' => 'list', 'url' => '/v1/checkout/sessions', 'has_more' => false, 'data' => []]));
    $tenant = makeTenant();
    $tenant->forceFill(['stripe_id' => 'cus_A'])->save();

    expect(fn () => app(StripeBillingGateway::class)->prepareForPurge($tenant))->toThrow(TenantHasLiveSubscription::class);
});
