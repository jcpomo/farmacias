<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TenantStatus;
use App\Support\Tenancy\TenantScope;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property TenantStatus $status
 * @property Carbon|null $suspended_at
 * @property Carbon|null $cancelled_at
 */
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    protected $fillable = ['name', 'cif', 'contact_email', 'contact_phone', 'notes'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'suspended_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    /**
     * Uso exclusivo de la plataforma: quita el scope de cliente porque la FK ya limita los resultados.
     *
     * @return HasMany<Pharmacy, $this>
     */
    public function pharmacies(): HasMany
    {
        return $this->hasMany(Pharmacy::class)->withoutGlobalScope(TenantScope::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
