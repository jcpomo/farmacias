<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CenterInvitationStatus;
use App\Support\Tenancy\BelongsToTenant;
use App\Support\Tenancy\TenantScope;
use Database\Factories\CenterInvitationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Invitación pública para que un centro rellene su ficha (spec del hito 4, §3.5).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $token_hash
 * @property list<int> $pharmacy_ids
 * @property string|null $email
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $revoked_at
 * @property int|null $created_by
 * @property int|null $center_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CenterInvitation extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CenterInvitationFactory> */
    use HasFactory;

    public const TTL_DAYS = 14;

    protected $fillable = ['pharmacy_ids', 'email'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'pharmacy_ids' => 'array',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'created_by' => 'integer',
            'center_id' => 'integer',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Busca por el token en claro SIN el scope de cliente: la ruta pública aún no sabe de qué cliente es.
     * Es el único acceso a esta tabla sin scope; lo que siga se ejecuta en TenantContext::runAs($invitation->tenant).
     */
    public static function findByPlainToken(string $token): ?self
    {
        return static::query()->withoutGlobalScope(TenantScope::class)->where('token_hash', self::hashToken($token))->first();
    }

    /**
     * Genera un token nuevo, lo devuelve en claro (una sola vez) y reinicia la caducidad. No guarda.
     */
    public function issueToken(): string
    {
        $token = Str::random(64);
        $this->token_hash = self::hashToken($token);
        $this->expires_at = now()->addDays(self::TTL_DAYS);

        return $token;
    }

    public function status(): CenterInvitationStatus
    {
        return match (true) {
            $this->revoked_at !== null => CenterInvitationStatus::Revoked,
            $this->used_at !== null => CenterInvitationStatus::Used,
            $this->expires_at->isPast() => CenterInvitationStatus::Expired,
            default => CenterInvitationStatus::Pending,
        };
    }

    /**
     * La misma regla que status(), en SQL.
     *
     * @param  Builder<CenterInvitation>  $query
     */
    public function scopeWithStatus(Builder $query, CenterInvitationStatus $status): void
    {
        if ($status === CenterInvitationStatus::Revoked) {
            $query->whereNotNull('revoked_at');

            return;
        }

        $query->whereNull('revoked_at');

        if ($status === CenterInvitationStatus::Used) {
            $query->whereNotNull('used_at');

            return;
        }

        $query->whereNull('used_at')->where('expires_at', $status === CenterInvitationStatus::Expired ? '<' : '>=', now());
    }

    /**
     * Visibles (§3.5): todas con pharmacies.access_all; si no, las creadas por usuarios que quien consulta ve.
     *
     * @param  Builder<CenterInvitation>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->hasAllPharmacies()) {
            return;
        }

        $query->whereIn($this->qualifyColumn('created_by'), User::query()->visibleTo($user)->select('users.id'));
    }

    /**
     * Farmacias de la invitación que siguen vivas, por nombre.
     *
     * @return Collection<int, Pharmacy>
     */
    public function livePharmacies(): Collection
    {
        return Pharmacy::query()->whereIn('id', $this->pharmacy_ids)->orderBy('name')->get(['id', 'name', 'city']);
    }

    /**
     * @return list<int>
     */
    public function livePharmacyIds(): array
    {
        return $this->livePharmacies()->pluck('id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all();
    }

    /**
     * Carga en cada invitación la relación `pharmacies` con sus farmacias vivas que ve $viewer, en una sola consulta.
     *
     * @param  iterable<CenterInvitation>  $invitations
     */
    public static function hydratePharmacies(iterable $invitations, User $viewer): void
    {
        $list = collect($invitations);
        $ids = $list->flatMap(fn (self $invitation): array => $invitation->pharmacy_ids)->unique()->values()->all();
        $pharmacies = Pharmacy::query()->visibleTo($viewer)->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);

        $list->each(fn (self $invitation) => $invitation->setRelation('pharmacies', $pharmacies->only($invitation->pharmacy_ids)->values()));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    /**
     * @return BelongsTo<Center, $this>
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }
}
