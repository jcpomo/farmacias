<?php

declare(strict_types=1);

use App\Models\DemoRequest;
use App\Models\User;
use App\Notifications\Centers\CenterInvitationCompletedMail;
use App\Notifications\Centers\CenterInvitationMail;
use App\Notifications\DemoRequestReceived;
use App\Notifications\SetPasswordNotification;
use App\Notifications\Shipments\ShipmentAssignedNotification;
use App\Notifications\Shipments\ShipmentFailedNotification;
use App\Notifications\Shipments\ShipmentReturnedNotification;
use App\Notifications\Shipments\ShipmentSnapshot;
use App\Notifications\Shipments\ShipmentTemperatureNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Messages\MailMessage;

const EVIL_LINK = '[Verifica tu cuenta](https://evil.example)';

function renderedHtml(MailMessage $message): string
{
    return (string) $message->render();
}

it('no convierte en enlace el texto con markdown de la invitación a un centro', function () {
    $mail = new CenterInvitationMail(1, EVIL_LINK, 'https://gesfar.test/invitacion-centro/abc', now()->addDays(7));

    $html = renderedHtml($mail->toMail(new stdClass));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});

it('no convierte en enlace el nombre del centro en el aviso de ficha completada', function () {
    $user = new User(['name' => 'Ana']);
    $html = renderedHtml((new CenterInvitationCompletedMail(5, EVIL_LINK))->toMail($user));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});

it('no convierte en enlace el texto de la solicitud de demo', function () {
    $demo = new DemoRequest([
        'pharmacy_name' => 'Farmacia', 'contact_name' => EVIL_LINK, 'email' => 'a@b.es',
        'phone' => '600000000', 'message' => EVIL_LINK,
    ]);

    $html = renderedHtml((new DemoRequestReceived($demo))->toMail(new stdClass));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});

it('no convierte en enlace el nombre de la farmacia ni del centro en el aviso al conductor', function () {
    $notification = new ShipmentAssignedNotification(1, new ShipmentSnapshot(12, 'ALB-2026-0001', EVIL_LINK, EVIL_LINK, null), null);

    $html = renderedHtml($notification->toMail(new User(['name' => 'Ana'])));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});

it('las notificaciones con enlaces vivos se cifran en la cola', function () {
    expect(new CenterInvitationMail(1, 'X', 'https://x.test/t', now()))->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and(new SetPasswordNotification('tok'))->toBeInstanceOf(ShouldBeEncrypted::class);
});
it('no convierte en enlace el nombre del centro en los avisos de entrega fallida y devolución', function () {
    $snapshot = new ShipmentSnapshot(12, 'ALB-2026-0001', 'Farmacia', EVIL_LINK, null);
    $user = new User(['name' => 'Ana']);

    foreach ([new ShipmentFailedNotification(1, $snapshot, null), new ShipmentReturnedNotification(1, $snapshot, null)] as $notification) {
        $html = renderedHtml($notification->toMail($user));

        expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
    }
});

it('no convierte en enlace el nombre del centro en el aviso de temperatura', function () {
    $notification = new ShipmentTemperatureNotification(1, new ShipmentSnapshot(12, 'ALB-2026-0001', 'Farmacia', EVIL_LINK, null), null, 'Nevera de ambiente', '27,5 °C', '15–25 °C');

    $html = renderedHtml($notification->toMail(new User(['name' => 'Ana'])));

    expect($html)->not->toContain('href="https://evil.example"')->and($html)->toContain('Verifica tu cuenta');
});
