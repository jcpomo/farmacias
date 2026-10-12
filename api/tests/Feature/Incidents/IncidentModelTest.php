<?php

declare(strict_types=1);

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Support\Incidents\IncidentHtml;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('las tres tablas llevan tenant_id con FK a tenants y los índices de la especificación', function () {
    foreach (['incidents', 'incident_comments', 'incident_mentions'] as $table) {
        $foreign = collect(Schema::getForeignKeys($table))->firstWhere('columns', ['tenant_id']);
        expect($foreign['foreign_table'] ?? null)->toBe('tenants', "{$table}.tenant_id");
    }

    $indexes = collect(Schema::getIndexes('incidents'));
    expect($indexes->firstWhere('columns', ['tenant_id', 'code'])['unique'] ?? null)->toBeTrue()
        ->and($indexes->pluck('columns')->all())->toContain(['tenant_id', 'status'])
        ->toContain(['tenant_id', 'center_id'])
        ->toContain(['tenant_id', 'incident_date'])
        ->and(collect(Schema::getIndexes('incident_mentions'))->firstWhere('columns', ['incident_id', 'incident_comment_id', 'user_id'])['unique'] ?? null)->toBeTrue()
        ->and(Schema::hasColumns('incident_comments', ['incident_id', 'user_id', 'type', 'body', 'status_from', 'status_to', 'edited_at']))->toBeTrue();
});

it('descripción, notas y comentarios se guardan cifrados y se leen en claro', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician'], [
        'description' => '<p>Texto con datos de salud</p>',
        'resolution_notes' => '<p>Notas reservadas</p>',
    ]);
    makeIncidentComment($incident, $s['pharmacist'], '<p>Comentario reservado</p>');

    $raw = DB::table('incidents')->where('id', $incident->id)->first();
    $rawComment = (string) DB::table('incident_comments')->value('body');

    expect((string) $raw->description)->not->toContain('datos de salud')
        ->and(Crypt::decryptString((string) $raw->description))->toBe('<p>Texto con datos de salud</p>')
        ->and((string) $raw->resolution_notes)->not->toContain('reservadas')
        ->and($rawComment)->not->toContain('reservado')
        ->and(Crypt::decryptString($rawComment))->toBe('<p>Comentario reservado</p>')
        ->and((string) $raw->title)->toBe($incident->title)
        ->and(inTenant($s['tenant'], fn () => Incident::query()->findOrFail($incident->id)->description))->toBe('<p>Texto con datos de salud</p>');
});

it('relaciones: línea de tiempo en orden, comments solo con los comentarios y menciones', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $first = makeIncidentComment($incident, $s['pharmacist'], '<p>Uno</p>');
    $status = makeIncidentComment($incident, $s['pharmacist'], '', ['type' => IncidentComment::TYPE_STATUS_CHANGED, 'body' => null, 'status_from' => 'open', 'status_to' => 'in_progress']);
    $second = makeIncidentComment($incident, $s['technician'], '<p>Dos</p>');

    inTenant($s['tenant'], function () use ($incident, $first, $status, $second, $s): void {
        IncidentMention::query()->create(['incident_id' => $incident->id, 'incident_comment_id' => null, 'user_id' => $s['pharmacist']->id]);

        $fresh = Incident::query()->findOrFail($incident->id);
        expect($fresh->timeline->modelKeys())->toBe([$first->id, $status->id, $second->id])
            ->and($fresh->comments->modelKeys())->toBe([$first->id, $second->id])
            ->and($fresh->mentions->pluck('user_id')->all())->toBe([$s['pharmacist']->id])
            ->and($fresh->center?->is($s['center']))->toBeTrue()
            ->and($fresh->creator?->is($s['technician']))->toBeTrue()
            ->and($first->author?->is($s['pharmacist']))->toBeTrue()
            ->and($fresh->status)->toBe(Incident::STATUS_OPEN);
    });
});

dataset('html peligroso', [
    'script' => ['<p>Hola<script>alert(1)</script></p>', '<p>Hola</p>'],
    'atributos de evento' => ['<p onclick="alert(1)">Hola</p><img src="x" onerror="alert(1)">', '<p>Hola</p>'],
    'javascript:' => ['<p><a href="javascript:alert(1)">pulsa</a></p>', '<p><a target="_blank" rel="noopener noreferrer">pulsa</a></p>'],
    'style e iframe, con su contenido' => ['<style>p{}</style><iframe src="https://example.com">marco</iframe><p>queda</p>', '<p>queda</p>'],
]);

it('el saneado elimina lo peligroso con su contenido', function (string $input, string $expected) {
    expect(IncidentHtml::sanitize($input))->toBe($expected);
})->with('html peligroso');

it('los elementos de bloque y en línea no permitidos se quitan conservando su texto', function (string $input, string $expected) {
    expect(IncidentHtml::sanitize($input))->toBe($expected);
})->with([
    'título, cita, subrayado, tachado y separador' => ['<h1>Título</h1><blockquote>cita <u>sub</u> <s>tachado</s></blockquote><hr><p>queda</p>', 'Títulocita sub tachado<p>queda</p>'],
    'div y code' => ['<div><p>Dentro de <code>div</code></p></div>', '<p>Dentro de div</p>'],
    'span que no es mención' => ['<p><span data-type="link" data-id="abc" data-label="x">texto</span></p>', '<p>texto</p>'],
    'span con estilo alrededor de una mención' => [
        '<p><span style="x">a <span data-type="mention" data-id="3" data-label="Ana">@Ana</span> b</span></p>',
        '<p>a <span data-type="mention" data-id="3" data-label="Ana">&#64;Ana</span> b</p>',
    ],
]);

it('las notas de resolución no admiten menciones: la marca queda como texto', function () {
    $notes = IncidentHtml::sanitizeNotes('<p>Avisado <span data-type="mention" data-id="5" data-label="Luis Gil">@Luis Gil</span><script>x</script></p>');

    expect($notes)->toBe('<p>Avisado &#64;Luis Gil</p>')
        ->and(IncidentHtml::mentionIds($notes))->toBe([])
        ->and(IncidentHtml::sanitizeNotes('<p><strong>Hecho</strong></p>'))->toBe('<p><strong>Hecho</strong></p>');
});

it('el saneado conserva el formato básico, los enlaces http(s) y mailto (con target y rel forzados) y las menciones', function () {
    expect(IncidentHtml::sanitize('<p><strong>Negrita</strong> <em>cursiva</em><br></p><ul><li>uno</li></ul><ol><li>dos</li></ol>'))
        ->toBe('<p><strong>Negrita</strong> <em>cursiva</em><br /></p><ul><li>uno</li></ul><ol><li>dos</li></ol>')
        ->and(IncidentHtml::sanitize('<p><a href="https://example.com" target="_self" rel="opener">web</a> <a href="mailto:ana@example.com">correo</a></p>'))
        ->toBe('<p><a href="https://example.com" target="_blank" rel="noopener noreferrer">web</a> <a href="mailto:ana&#64;example.com" target="_blank" rel="noopener noreferrer">correo</a></p>')
        ->and(IncidentHtml::sanitize('<p>Hola <span data-type="mention" data-id="12" data-label="Luis Gil" class="m" style="color:red">@Luis Gil</span></p>'))
        ->toBe('<p>Hola <span data-type="mention" data-id="12" data-label="Luis Gil">&#64;Luis Gil</span></p>')
        ->and(IncidentHtml::sanitize(null))->toBe('');
});

it('un texto que queda sin contenido tras sanear cuenta como vacío', function (string $input, bool $blank) {
    expect(IncidentHtml::isBlank(IncidentHtml::sanitize($input)))->toBe($blank);
})->with([
    'espacios y nbsp' => ['<p>&nbsp;</p><p><br></p>', true],
    'solo script' => ['<script>alert(1)</script>', true],
    'solo un iframe' => ['<iframe>texto</iframe>', true],
    'solo un div con texto' => ['<div>texto</div>', false],
    'texto' => ['<p>a</p>', false],
    'solo una mención' => ['<span data-type="mention" data-id="3" data-label="Ana">@Ana</span>', false],
]);

it('extrae los ids de las menciones válidas, sin repetir y en orden de aparición', function () {
    $html = IncidentHtml::sanitize(
        '<p><span data-id="7" data-type="mention" data-label="A">@A</span>'
        .'<span data-type="mention" data-id="7">@A</span>'
        .'<span data-type="mention" data-id="9">@B</span>'
        .'<span data-type="mention" data-id="x1">@C</span>'
        .'<span data-type="link" data-id="5">@D</span></p>'
    );

    expect(IncidentHtml::mentionIds($html))->toBe([7, 9]);
});
