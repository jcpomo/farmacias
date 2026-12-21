<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\ErrorReport;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Aviso de error por email (hito 8, §3.2). Solo lo envía ErrorReporter, síncrono: **no** implementa ShouldQueue
 * (la cola vive en la base, que puede ser la que falla). Texto plano; los datos ya llegan limpios.
 *
 * El asunto nunca lleva texto que pueda escribir un anónimo: los errores de la web (ruta pública /client-errors) usan
 * un asunto genérico «[web, sin verificar]» y su mensaje solo va en el cuerpo; los de la API, el mensaje sin caracteres
 * de control y recortado.
 */
final class ErrorAlertMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $details  ver ErrorReporter::mailDetails() (vacío en el email de demasiados errores)
     */
    private function __construct(
        public readonly array $details,
        public readonly bool $flood,
        public readonly string $environment,
        public readonly bool $fromWeb = false,
        public readonly int $globalLimit = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function forReport(array $details): self
    {
        return new self(
            $details,
            false,
            (string) ($details['environment'] ?? app()->environment()),
            in_array($details['source'] ?? null, [ErrorReport::SOURCE_WEB_BROWSER, ErrorReport::SOURCE_WEB_SERVER], true),
        );
    }

    /** Límite global de un origen superado: un único email por hora y silencio hasta la siguiente. */
    public static function flood(string $environment, bool $fromWeb, int $globalLimit): self
    {
        return new self([], true, $environment, $fromWeb, $globalLimit);
    }

    public function envelope(): Envelope
    {
        $prefix = '[Gesfar '.$this->environment.']';

        if ($this->flood) {
            return new Envelope(subject: $this->fromWeb
                ? "{$prefix} Demasiados errores de la web: revisa el panel"
                : "{$prefix} Demasiados errores: revisa el panel");
        }

        $kind = match (true) {
            ($this->details['report_id'] ?? null) === null => 'Error (sin registrar)',
            (bool) ($this->details['reopened'] ?? false) => 'Error reabierto',
            (bool) ($this->details['first'] ?? false) => 'Error nuevo',
            default => 'Error repetido',
        };
        if ($this->fromWeb) {
            return new Envelope(subject: "{$prefix} {$kind} de la web [web, sin verificar]");
        }

        $summary = (string) ($this->details['exception_class'] ?? '').': '.(string) ($this->details['message'] ?? '');
        $summary = mb_substr(trim((string) preg_replace('/\p{C}+/u', '', $summary)), 0, 120);

        return new Envelope(subject: "{$prefix} {$kind}: {$summary}");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.error-alert', with: [
            'details' => $this->details,
            'flood' => $this->flood,
            'environment' => $this->environment,
            'fromWeb' => $this->fromWeb,
            'globalLimit' => $this->globalLimit,
            'panelUrl' => rtrim((string) config('gesfar.app.front_url'), '/').'/platform/errores',
        ]);
    }
}
