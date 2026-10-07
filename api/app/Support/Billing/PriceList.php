<?php

declare(strict_types=1);

namespace App\Support\Billing;

final class PriceList
{
    public function __construct(
        public readonly int $pharmacies,
        public readonly int $centers,
        public readonly int $users,
        public readonly string $currency,
    ) {}

    public function get(string $resource): int
    {
        return (new PlanQuantities($this->pharmacies, $this->centers, $this->users))->get($resource);
    }

    /**
     * @return array{pharmacies: int, centers: int, users: int}
     */
    public function toArray(): array
    {
        return ['pharmacies' => $this->pharmacies, 'centers' => $this->centers, 'users' => $this->users];
    }
}
