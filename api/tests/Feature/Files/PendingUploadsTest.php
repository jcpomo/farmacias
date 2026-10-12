<?php

declare(strict_types=1);

use App\Models\File;
use App\Models\Incident;
use App\Services\Files\FileStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('put sube el fichero sin fila y con una ruta que no depende del dueño; attach crea la fila; discard lo borra', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $storage = app(FileStorage::class);
    $tenantId = $s['tenant']->id;

    $pending = inTenant($s['tenant'], fn () => $storage->put('incidents', pdfUpload('parte.pdf')));

    expect($pending->path)->toMatch("#^tenants/{$tenantId}/incidents/[0-9a-f-]{36}\\.pdf$#")
        ->and($pending->originalName)->toBe('parte.pdf')
        ->and($pending->mime)->toBe('application/pdf')
        ->and(Storage::disk('files')->exists($pending->path))->toBeTrue()
        ->and(DB::table('files')->count())->toBe(0);

    $file = inTenant($s['tenant'], fn (): File => $storage->attach($incident, $pending, File::CATEGORY_ATTACHMENT, $s['technician']));

    expect($file->path)->toBe($pending->path)
        ->and($file->tenant_id)->toBe($tenantId)
        ->and($file->fileable_type)->toBe(Incident::class)
        ->and($file->fileable_id)->toBe($incident->id)
        ->and($file->size)->toBe($pending->size)
        ->and($file->uploaded_by)->toBe($s['technician']->id);

    $orphan = inTenant($s['tenant'], fn () => $storage->put('incidents', pdfUpload('huérfano.pdf')));
    $storage->discard([$orphan]);

    expect(Storage::disk('files')->exists($orphan->path))->toBeFalse()
        ->and(Storage::disk('files')->exists($file->path))->toBeTrue();
});
