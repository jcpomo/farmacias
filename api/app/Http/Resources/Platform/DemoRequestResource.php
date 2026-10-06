<?php

declare(strict_types=1);

namespace App\Http\Resources\Platform;

use App\Models\DemoRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DemoRequest
 */
class DemoRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'contact_name' => $this->contact_name,
            'pharmacy_name' => $this->pharmacy_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'province' => $this->province,
            'num_pharmacies' => $this->num_pharmacies,
            'message' => $this->message,
            'status' => $this->status->value,
            'internal_notes' => $this->internal_notes,
            'tenant_id' => $this->tenant_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
