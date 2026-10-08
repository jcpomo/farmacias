<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin File
 */
class FileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $uploader = $this->uploader;

        return [
            'id' => $this->id,
            'category' => $this->category,
            'original_name' => $this->original_name,
            'mime' => $this->mime,
            'size' => $this->size,
            'uploaded_by' => $uploader === null ? null : [
                'id' => $uploader->id,
                'name' => trim($uploader->name.' '.$uploader->last_name),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
