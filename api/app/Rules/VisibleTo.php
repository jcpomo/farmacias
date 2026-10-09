<?php

declare(strict_types=1);

namespace App\Rules;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use LogicException;

/**
 * El id debe ser visible para quien guarda (scope visibleTo del modelo). Va DESPUÉS de TenantExists: un id de otro
 * cliente o fuera del alcance de quien guarda se trata igual, como inexistente.
 */
final class VisibleTo implements ValidationRule
{
    /**
     * @param  class-string<Pharmacy|User|Center>  $model
     */
    public function __construct(private readonly string $model, private readonly User $viewer) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            $fail('validation.exists')->translate();

            return;
        }

        $query = match ($this->model) {
            Pharmacy::class => Pharmacy::query()->visibleTo($this->viewer),
            User::class => User::query()->visibleTo($this->viewer),
            Center::class => Center::query()->visibleTo($this->viewer),
            default => throw new LogicException("VisibleTo no admite {$this->model}."),
        };

        if (! $query->whereKey((int) $value)->exists()) {
            $fail('validation.exists')->translate();
        }
    }
}
