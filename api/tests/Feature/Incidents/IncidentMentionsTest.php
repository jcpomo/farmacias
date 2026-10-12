<?php

declare(strict_types=1);

use App\Models\IncidentMention;
use App\Models\User;
use App\Services\Incidents\IncidentAudience;
use App\Services\Incidents\IncidentMentions;
use App\Support\Permissions\BaseRole;
use Illuminate\Validation\ValidationException;

function mentionMark(User $user): string
{
    return "<span data-type=\"mention\" data-id=\"{$user->id}\" data-label=\"{$user->name}\">@{$user->name}</span>";
}

/**
 * @return list<int>
 */
function storedMentions(int $incidentId, ?int $commentId): array
{
    return IncidentMention::query()->where('incident_id', $incidentId)->where('incident_comment_id', $commentId)
        ->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
}

it('se puede mencionar a usuarios activos del cliente que ven el centro y tienen incidents.view', function () {
    $s = incidentScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $deleted = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST);
    $deleted->pharmacies()->attach($s['pharmacy']->id);
    inTenant($s['tenant'], fn () => $deleted->delete());
    $foreign = makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    $audience = app(IncidentAudience::class);

    inTenant($s['tenant'], function () use ($s, $audience, $driver, $inactive, $deleted, $foreign): void {
        $center = $s['center'];

        expect($audience->canBeMentioned($s['technician'], $center))->toBeTrue()
            ->and($audience->canBeMentioned($s['pharmacist'], $center))->toBeTrue()
            ->and($audience->canBeMentioned($s['owner'], $center))->toBeTrue()
            ->and($audience->canBeMentioned($s['outsider'], $center))->toBeFalse()
            ->and($audience->canBeMentioned($driver, $center))->toBeFalse()
            ->and($audience->canBeMentioned($inactive->fresh(), $center))->toBeFalse()
            ->and($audience->canBeMentioned(User::withTrashed()->findOrFail($deleted->id), $center))->toBeFalse()
            ->and($audience->canBeMentioned($foreign, $center))->toBeFalse();
    });
});

it('sync guarda las menciones de la descripción y devuelve las nuevas; al editar solo devuelve las añadidas', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $mentions = app(IncidentMentions::class);

    inTenant($s['tenant'], function () use ($s, $incident, $mentions): void {
        $first = $mentions->sync($incident, null, '<p>'.mentionMark($s['pharmacist']).' y '.mentionMark($s['owner']).'</p>', 'description');

        expect($first)->toBe([$s['pharmacist']->id, $s['owner']->id])
            ->and(storedMentions($incident->id, null))->toBe(collect([$s['pharmacist']->id, $s['owner']->id])->sort()->values()->all());

        // Quita a Olga, conserva a Luis y añade a Ana: solo Ana es nueva.
        $second = $mentions->sync($incident, null, '<p>'.mentionMark($s['pharmacist']).' '.mentionMark($s['technician']).'</p>', 'description');

        expect($second)->toBe([$s['technician']->id])
            ->and(storedMentions($incident->id, null))->toBe(collect([$s['pharmacist']->id, $s['technician']->id])->sort()->values()->all());

        expect($mentions->sync($incident, null, '<p>Sin menciones</p>', 'description'))->toBe([])
            ->and(storedMentions($incident->id, null))->toBe([]);
    });
});

it('las menciones de un comentario van aparte de las de la descripción', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $comment = makeIncidentComment($incident, $s['technician']);
    $mentions = app(IncidentMentions::class);

    inTenant($s['tenant'], function () use ($s, $incident, $comment, $mentions): void {
        $mentions->sync($incident, null, '<p>'.mentionMark($s['pharmacist']).'</p>', 'description');

        expect($mentions->sync($incident, $comment, '<p>'.mentionMark($s['pharmacist']).'</p>', 'body'))->toBe([$s['pharmacist']->id])
            ->and(storedMentions($incident->id, null))->toBe([$s['pharmacist']->id])
            ->and(storedMentions($incident->id, $comment->id))->toBe([$s['pharmacist']->id]);
    });
});

it('una mención no válida es 422 en el campo y no guarda ninguna', function (string $who) {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $target = match ($who) {
        'sin el centro' => $s['outsider'],
        'de otro cliente' => makeTenantUser(makeTenant(), role: BaseRole::OWNER),
    };
    $html = '<p>'.mentionMark($s['pharmacist']).' '.mentionMark($target).'</p>';

    inTenant($s['tenant'], function () use ($incident, $html): void {
        try {
            app(IncidentMentions::class)->sync($incident, null, $html, 'description');
            $this->fail('Debería haber lanzado ValidationException');
        } catch (ValidationException $e) {
            expect($e->errors())->toBe(['description' => [IncidentMentions::NOT_MENTIONABLE]]);
        }
    });

    expect(IncidentMention::withoutGlobalScopes()->count())->toBe(0);
})->with(['sin el centro', 'de otro cliente']);

it('una mención que ya estaba se conserva aunque esa persona ya no se pueda mencionar', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $mentions = app(IncidentMentions::class);
    $html = '<p>'.mentionMark($s['pharmacist']).'</p>';
    inTenant($s['tenant'], fn () => $mentions->sync($incident, null, $html, 'description'));
    $s['pharmacist']->forceFill(['active' => false])->save();

    expect(inTenant($s['tenant'], fn () => $mentions->sync($incident, null, $html.'<p>editado</p>', 'description')))->toBe([])
        ->and(inTenant($s['tenant'], fn () => storedMentions($incident->id, null)))->toBe([$s['pharmacist']->id]);
});

it('los candidatos son activos con incidents.view que ven el centro, por nombre, filtrables y hasta 20', function () {
    $s = incidentScenario();
    $driver = makeTenantUser($s['tenant'], role: BaseRole::DRIVER);
    $driver->pharmacies()->attach($s['pharmacy']->id);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['name' => 'Inés', 'last_name' => 'Activa', 'active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $audience = app(IncidentAudience::class);

    $names = fn (?string $search): array => inTenant($s['tenant'], fn () => $audience->mentionCandidates($s['center'], $search)
        ->map(fn (User $user): string => trim($user->name.' '.$user->last_name))->all());

    expect($names(null))->toBe(['Ana Ruiz', 'Luis Gil', 'Olga Pérez'])
        ->and($names('ana r'))->toBe(['Ana Ruiz'])
        ->and($names('gil'))->toBe(['Luis Gil'])
        ->and($names('100%'))->toBe([]);

    foreach (range(1, 20) as $n) {
        makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['name' => 'Zoe', 'last_name' => sprintf('Extra %02d', $n)])
            ->pharmacies()->attach($s['pharmacy']->id);
    }

    expect($names(null))->toHaveCount(IncidentAudience::CANDIDATES_LIMIT);
});

it('quienes resuelven son los activos con incidents.resolve que ven la incidencia', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST, attributes: ['active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $blind = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST);

    $ids = inTenant($s['tenant'], fn () => app(IncidentAudience::class)->resolvers($incident)->modelKeys());

    expect(collect($ids)->sort()->values()->all())->toBe(collect([$s['owner']->id, $s['pharmacist']->id])->sort()->values()->all());
});

it('las menciones de un comentario ajeno a la incidencia se rechazan: incident_id sale siempre de la incidencia recibida', function () {
    $s = incidentScenario();
    $incident = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $other = makeIncident($s['tenant'], $s['center'], $s['technician']);
    $comment = makeIncidentComment($other, $s['technician']);

    expect(fn () => inTenant($s['tenant'], fn () => app(IncidentMentions::class)->sync($incident, $comment, '<p>'.mentionMark($s['pharmacist']).'</p>', 'body')))
        ->toThrow(LogicException::class)
        ->and(IncidentMention::withoutGlobalScopes()->count())->toBe(0);
});
