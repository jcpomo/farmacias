<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Informe del centro {{ $center->nombre_centro }}</title>
<style>
    @page { margin: 18mm 15mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    h2 { font-size: 13px; margin: 16px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #9ca3af; }
    table { width: 100%; border-collapse: collapse; }
    th { width: 45%; text-align: left; font-weight: normal; color: #4b5563; padding: 3px 8px 3px 0; vertical-align: top; }
    td { padding: 3px 0; vertical-align: top; }
    .meta { color: #6b7280; margin: 0 0 8px; }
</style>
</head>
<body>
<h1>{{ $center->nombre_centro }}</h1>
<p class="meta">Informe generado el {{ $generated_at }}</p>
@foreach ($sections as $section)
<h2>{{ $section['title'] }}</h2>
@if ($section['rows'] !== [])
<table>
@foreach ($section['rows'] as $row)
<tr><th>{{ $row['label'] }}</th><td>{{ $row['value'] }}</td></tr>
@endforeach
</table>
@else
<p>Sin datos.</p>
@endif
@endforeach
@if ($pharmacies !== null)
<h2>Farmacias que atienden al centro</h2>
<p>{{ $pharmacies === [] ? 'Ninguna.' : implode(', ', $pharmacies) }}</p>
@endif
@if ($technicians !== null)
<h2>Técnicos asignados</h2>
<p>{{ $technicians === [] ? 'Ninguno.' : implode(', ', $technicians) }}</p>
@endif
</body>
</html>
