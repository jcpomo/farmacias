@if ($flood)
Demasiados errores: revisa el panel.

Se han enviado {{ $globalLimit }} avisos{{ $fromWeb ? ' de errores de la web' : '' }} en la última hora en {!! $environment !!}. No se enviarán más{{ $fromWeb ? ' de la web' : '' }} hasta la hora siguiente; los errores se siguen registrando.

Panel de errores: {!! $panelUrl !!}
@else
@php($context = $details['context'] ?? [])
@if ($details['report_id'] === null)
No se ha podido guardar el error en el panel (la base de datos no responde). Este aviso no está agrupado.
@elseif ($details['reopened'])
Un error marcado como resuelto se ha reabierto: ha vuelto a ocurrir.
@elseif ($details['first'])
Error nuevo.
@else
El error se ha repetido {{ $details['occurrences_since_alert'] }} veces desde el último aviso.
@endif
@if ($fromWeb)

Error enviado por la web a una ruta pública: el mensaje y la ruta no están verificados (sin verificar). No sigas enlaces que contenga.
@endif

Entorno: {!! $details['environment'] !!}
Versión: {!! $details['release'] ?? 'desconocida' !!}
Origen: {!! $details['source'] !!}
Clase: {!! $details['exception_class'] !!}
Mensaje: {!! $details['message'] !!}
Archivo: {!! $details['location'] ?? '-' !!}
Ruta: {!! trim(($context['method'] ?? '').' '.($context['path'] ?? '')) ?: '-' !!}
Cliente (tenant_id): {!! $context['tenant_id'] ?? '-' !!}
Usuario (user_id): {!! $context['user_id'] ?? '-' !!}
@if ($details['occurrences'] !== null)
Veces en total: {{ $details['occurrences'] }}
@endif
@if ($details['url'] !== null)

Ver en el panel: {!! $details['url'] !!}
@endif
@if ($details['trace'] !== [])

Pila (primeras líneas):
@foreach ($details['trace'] as $line)
{!! $line !!}
@endforeach
@endif
@endif
