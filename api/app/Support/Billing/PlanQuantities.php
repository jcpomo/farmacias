<?php

declare(strict_types=1);

namespace App\Support\Billing;

use InvalidArgumentException;

final class PlanQuantities
{
    public const RESOURCES = ['pharmacies', 'centers', 'users'];

    public function __construct(
        public readonly int $pharmacies,
        public readonly int $centers,
        public readonly int $users,
    ) {}

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        return new self((int) $values['pharmacies'], (int) $values['centers'], (int) $values['users']);
    }

    /**
     * @return array{pharmacies: int, centers: int, users: int}
     */
    public function toArray(): array
    {
        return ['pharmacies' => $this->pharmacies, 'centers' => $this->centers, 'users' => $this->users];
    }

    public function get(string $resource): int
    {
        return match ($resource) {
            'pharmacies' => $this->pharmacies,
            'centers' => $this->centers,
            'users' => $this->users,
            default => throw new InvalidArgumentException("Recurso de plan desconocido: {$resource}"),
        };
    }

    /**
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix = ''): array
    {
        $rules = [];

        foreach (self::RESOURCES as $resource) {
            $limits = config("gesfar.billing.limits.{$resource}");
            $rules[$prefix.$resource] = ['required', 'integer', 'min:'.$limits['min'], 'max:'.$limits['max']];
        }

        return $rules;
    }
}
