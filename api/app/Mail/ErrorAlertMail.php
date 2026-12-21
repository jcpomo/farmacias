<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Aviso de error por email (hito 8, §3.2). Solo lo envía ErrorReporter, síncrono: **no** implementa ShouldQueue
 * (la cola vive en la base, que puede ser la que falla). Texto plano; los datos ya llegan limpios.
 */
final class ErrorAlertMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $details  ver ErrorReporter::mailDetails() (vacío en el email de demasiados errores)
     */
    private function __construct(public readonly array $details, public readonly bool $flood, public readonly string $environment) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function forReport(array $details): self
    {
        return new self($details, false, (string) ($details['environment'] ?? app()->environment()));
    }

    /** Límite global superado: un único email por hora y silencio hasta la siguiente. */
    public static function flood(string $environment): self
    {
        return new self([], true, $environment);
    }

    public function envelope(): Envelope
    {
        $prefix = '[Gesfar '.$this->environment.']';

        if ($this->flood) {
            return new Envelope(subject: "{$prefix} Demasiados errores: revisa el panel");
        }

        $kind = match (true) {
            ($this->details['report_id'] ?? null) === null => 'Error (sin registrar)',
            (bool) ($this->details['reopened'] ?? false) => 'Error reabierto',
            (bool) ($this->details['first'] ?? false) => 'Error nuevo',
            default => 'Error repetido',
        };
        $summary = mb_substr((string) ($this->details['exception_class'] ?? '').': '.(string) ($this->details['message'] ?? ''), 0, 120);

        return new Envelope(subject: "{$prefix} {$kind}: {$summary}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.error-alert', with: [
            'details' => $this->details,
            'flood' => $this->flood,
            'environment' => $this->environment,
            'globalLimit' => (int) config('gesfar.monitoring.global_per_hour'),
            'panelUrl' => rtrim((string) config('gesfar.app.front_url'), '/').'/platform/errores',
        ]);
    }
}
