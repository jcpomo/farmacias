<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Albarán {{ $shipment->code }}</title>
<style>
    @page { margin: 16mm 14mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0 0 2px; }
    h2 { font-size: 12px; margin: 14px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #9ca3af; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 3px 6px 3px 0; vertical-align: top; }
    .data th { width: 35%; font-weight: normal; color: #4b5563; }
    .grid th { font-weight: bold; border-bottom: 1px solid #d1d5db; }
    .grid td { border-bottom: 1px solid #f3f4f6; }
    .meta { color: #6b7280; margin: 0 0 6px; }
    .out { color: #b91c1c; font-weight: bold; }
    .signature img { max-width: 220px; max-height: 110px; border: 1px solid #d1d5db; }
</style>
</head>
<body>
<p class="meta">{{ $tenant_name }}</p>
<h1>Albarán {{ $shipment->code }}</h1>
<p class="meta">Estado: {{ $status_label }} · Tipo: {{ $type_label }} · Generado el {{ $generated_at }}</p>

<h2>Origen y conductor</h2>
<table class="data">
<tr><th>Farmacia</th><td>{{ $pharmacy_name }}</td></tr>
<tr><th>Conductor</th><td>{{ $driver_name ?? 'Sin asignar' }}</td></tr>
</table>

<h2>Destino</h2>
@if ($center !== null)
<table class="data">
<tr><th>Centro</th><td>{{ $center['name'] }}</td></tr>
<tr><th>Dirección</th><td>{{ $center['address'] !== '' ? $center['address'] : '—' }}</td></tr>
</table>
@else
<p>Sin centro.</p>
@endif

<h2>Tiempos</h2>
<table class="data">
@foreach ($times as $row)
<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] ?? '—' }}</td></tr>
@endforeach
</table>

<h2>Carga</h2>
<table class="data">
@foreach ($load as $row)
<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>
@endforeach
</table>

<h2>Líneas</h2>
@if ($items === [])
<p>Sin líneas.</p>
@else
<table class="grid">
<tr><th>Medicamento</th><th>CN</th><th>Cantidad</th><th>Lote</th><th>Caducidad</th><th>Frío</th><th>Devolución</th></tr>
@foreach ($items as $item)
<tr><td>{{ $item['name'] }}</td><td>{{ $item['national_code'] }}</td><td>{{ $item['quantity'] }}</td><td>{{ $item['batch'] }}</td><td>{{ $item['expiry_date'] }}</td><td>{{ $item['cold_chain'] }}</td><td>{{ $item['returned'] }}</td></tr>
@endforeach
</table>
@endif

<h2>Neveras y temperaturas</h2>
@if ($coolers === [])
<p>No lleva neveras.</p>
@else
<table class="data">
@foreach ($coolers as $cooler)
<tr><th>{{ $cooler['label'] }}</th><td>Nº de serie: {{ $cooler['serial'] ?? '—' }} · Rango: {{ $cooler['range'] }}</td></tr>
@endforeach
</table>
@endif
@if ($temperatures !== [])
<table class="grid">
<tr><th>Nevera</th><th>Temperatura</th><th>Fecha</th></tr>
@foreach ($temperatures as $reading)
<tr><td>{{ $reading['cooler'] }}</td><td class="{{ $reading['out_of_range'] ? 'out' : '' }}">{{ $reading['value'] }}{{ $reading['out_of_range'] ? ' (fuera de rango: '.$reading['range'].')' : '' }}</td><td>{{ $reading['recorded_at'] }}</td></tr>
@endforeach
</table>
@endif

@if ($signature !== null)
<h2>Firma de entrega</h2>
<table class="data signature">
@if ($signature['image'] !== null)
<tr><th>Firma</th><td><img src="{{ $signature['image'] }}" alt="Firma"></td></tr>
@endif
<tr><th>Recibido por</th><td>{{ $signature['name'] }}</td></tr>
<tr><th>DNI</th><td>{{ $signature['document'] ?? '—' }}</td></tr>
<tr><th>Fecha</th><td>{{ $signature['signed_at'] }}</td></tr>
</table>
@endif

@if ($closing_reason !== null)
<h2>{{ $closing_reason['label'] }}</h2>
<p>{{ $closing_reason['reason'] }}</p>
@endif

@if ($shipment->notes !== null)
<h2>Observaciones</h2>
<p>{{ $shipment->notes }}</p>
@endif
</body>
</html>
