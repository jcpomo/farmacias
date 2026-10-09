<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterFloors;
use App\Support\Centers\CenterOptions;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ficha completa del centro (§3.3 del hito 4). Usar siempre CenterResource::detail(): las farmacias y los técnicos
 * dependen de quien consulta.
 *
 * @mixin Center
 */
class CenterResource extends JsonResource
{
    public static function detail(Center $center, User $viewer): self
    {
        $center->load([
            'avatar',
            'pharmacies' => fn ($q) => $q
                ->whereIn('pharmacies.id', Pharmacy::query()->visibleTo($viewer)->select('pharmacies.id'))
                ->orderBy('pharmacies.name'),
        ]);

        // Los emails son datos personales: los técnicos solo los ve quien puede ver usuarios.
        if ($viewer->checkPermissionTo('users.view')) {
            $center->load(['technicians' => fn ($q) => $q
                ->whereIn('users.id', User::query()->visibleTo($viewer)->select('users.id'))
                ->orderBy('users.name')->with('roles')]);
        } else {
            $center->setRelation('technicians', new Collection);
        }

        return new self($center);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        assert($viewer instanceof User);
        $center = $this->resource;
        assert($center instanceof Center);
        $avatar = $this->avatar;

        $fields = [];

        foreach (CenterFields::COLUMNS as $column) {
            $fields[$column] = self::present($column, $center->getAttribute($column));
        }

        return [
            'id' => $this->id,
            ...$fields,
            'consent_at' => $this->consent_at?->toIso8601String(),
            'latitude' => $this->latitude === null ? null : (float) $this->latitude,
            'longitude' => $this->longitude === null ? null : (float) $this->longitude,
            'avatar_url' => $avatar === null ? null : app(FileStorage::class)->temporaryUrl($avatar)['url'],
            'pharmacies' => $this->pharmacies->map(fn (Pharmacy $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            'technicians' => $this->technicians->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => trim($u->name.' '.$u->last_name),
                'email' => $u->email,
                'removable' => RoleCeiling::manageDenial($viewer, $u) === null,
            ])->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'can' => [
                'update' => $viewer->can('update', $center),
                'delete' => $viewer->can('delete', $center),
                'manage_documents' => $viewer->can('manageDocuments', $center),
                'download_report' => $viewer->can('downloadReport', $center),
            ],
        ];
    }

    /**
     * Listas siempre como array (nunca null); objetos como objeto JSON, con plantas y días en su orden.
     */
    private static function present(string $column, mixed $value): mixed
    {
        return match (true) {
            in_array($column, CenterFields::LISTS, true) => is_array($value) ? array_values($value) : [],
            $value === null => null,
            $column === 'camas_por_planta' => (object) CenterFloors::ordered((array) $value),
            $column === 'horario' => (object) CenterOptions::orderByList('dias_semana', (array) $value),
            in_array($column, CenterFields::OBJECTS, true) => (object) $value,
            default => $value,
        };
    }
}
