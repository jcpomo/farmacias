<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/**
 * Sustituye a `exists:` en los FormRequest de cliente: un id de otro cliente se trata como inexistente.
 * Filtra por `tenant_id` de forma explícita, así que también sirve para modelos sin scope global (User).
 */
final class TenantExists implements ValidationRule
{
    /**
     * @param  class-string<Model>  $model
     */
    public function __construct(private readonly string $model) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $tenantId = app(TenantContext::class)->id();

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            $fail('validation.exists')->translate();

            return;
        }

        $instance = new $this->model;
        $exists = $instance->newQuery()
            ->where($instance->qualifyColumn('tenant_id'), $tenantId)
            ->whereKey((int) $value)
            ->exists();

        if (! $exists) {
            $fail('validation.exists')->translate();
        }
    }
}
