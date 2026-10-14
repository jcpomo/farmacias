<?php

declare(strict_types=1);

namespace Tests;

use App\Contracts\BillingGateway;
use App\Contracts\CaptchaVerifier;
use App\Contracts\Geocoder;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeBillingGateway;
use Tests\Support\FakeCaptchaVerifier;
use Tests\Support\FakeGeocoder;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(BillingGateway::class, new FakeBillingGateway);

        // Ninguna prueba llama a Nominatim.
        $this->app->instance(Geocoder::class, new FakeGeocoder);

        // Ninguna prueba llama a Cloudflare Turnstile.
        $this->app->instance(CaptchaVerifier::class, new FakeCaptchaVerifier);

        // Ninguna prueba toca el disco real de archivos: podría borrar ficheros locales de desarrollo.
        Storage::fake('files');

        if (in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->app->make(PermissionCatalog::class)->sync();
        }

        $this->app->make(TenantContext::class)->clear();
    }
}
