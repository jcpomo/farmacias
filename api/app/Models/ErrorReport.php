<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Error agrupado por huella (hito 8, §3.1). Tabla de plataforma, sin scope de cliente: el cliente, si lo hay, va en
 * `last_context.tenant_id`. Solo lo escribe App\Services\Monitoring\ErrorReporter (y la plataforma, `resolved_at`).
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $source
 * @property string $exception_class
 * @property string $message
 * @property string|null $file
 * @property int|null $line
 * @property string|null $trace
 * @property array<string, mixed>|null $last_context
 * @property int $occurrences
 * @property int $occurrences_since_alert
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $last_alerted_at
 */
class ErrorReport extends Model
{
    public const SOURCE_API = 'api';

    public const SOURCE_WEB_BROWSER = 'web-browser';

    public const SOURCE_WEB_SERVER = 'web-server';

    public const SOURCES = [self::SOURCE_API, self::SOURCE_WEB_BROWSER, self::SOURCE_WEB_SERVER];

    protected $fillable = ['resolved_at'];

    public function getConnectionName(): ?string
    {
        $connection = config('gesfar.monitoring.connection');

        return is_string($connection) && $connection !== '' ? $connection : parent::getConnectionName();
    }

    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'last_context' => 'array',
            'occurrences' => 'integer',
            'occurrences_since_alert' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'last_alerted_at' => 'datetime',
        ];
    }
}
