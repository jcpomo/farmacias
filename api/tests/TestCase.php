<?php

declare(strict_types=1);

namespace Tests;

use App\Contracts\BillingGateway;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeBillingGateway;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(BillingGateway::class, new FakeBillingGateway);

        if (in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)) {
            $this->app->make(PermissionCatalog::class)->sync();
        }

        $this->app->make(TenantContext::class)->clear();
    }
}
