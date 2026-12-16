{{-- Reporte del Libro de Reclamaciones para Indecopi (M-WEB §11): una fila por hoja, sin datos personales del consumidor. --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Libro de Reclamaciones · reporte</title>
<style>
  @page { margin: 30px 34px; }
  body { font-family: DejaVu Sans, sans-serif; color: #1b2a3a; font-size: 8.5px; line-height: 1.4; }
  .title { font-size: 14px; font-weight: bold; color: #0D3B6E; }
  .muted { color: #5b6b7c; }
  table.t { width: 100%; border-collapse: collapse; margin-top: 8px; }
  table.t th, table.t td { border: 1px solid #b9c4d0; padding: 3px 4px; vertical-align: top; text-align: left; }
  table.t th { background: #0D3B6E; color: #fff; font-size: 7.5px; }
  table.t tr { page-break-inside: avoid; }
  table.sum { border-collapse: collapse; margin-top: 6px; }
  table.sum td { border: 1px solid #b9c4d0; padding: 3px 8px; }
  .late { color: #b42318; font-weight: bold; }
</style>
</head>
<body>
  <div class="title">LIBRO DE RECLAMACIONES · REPORTE DE HOJAS</div>
  <div><b>{{ $provider['legal_name'] ?? '—' }}</b>@if(! empty($provider['ruc'])) · RUC {{ $provider['ruc'] }}@endif</div>
  @if(! empty($provider['legal_address']))<div>Domicilio: {{ $provider['legal_address'] }}</div>@endif
  <div class="muted">Periodo: {{ $period }} · Generado el {{ $generated }}</div>

  <table class="sum">
    <tr><td>Hojas registradas</td><td><b>{{ $total }}</b></td><td>Reclamos</td><td><b>{{ $claims }}</b></td><td>Quejas</td><td><b>{{ $complaints }}</b></td></tr>
    <tr><td>Respondidas a tiempo</td><td><b>{{ $onTime }}</b></td><td>Respondidas fuera de plazo</td><td><b>{{ $late }}</b></td><td>Pendientes</td><td><b>{{ $pending }}</b></td></tr>
  </table>

  <table class="t">
    <tr>@foreach($head as $h)<th>{{ $h }}</th>@endforeach</tr>
    @forelse($rows as $r)
      <tr>@foreach($r as $i => $v)<td @if($i === count($r) - 1 && $v === 'No') class="late" @endif>{{ $v === '' ? '—' : $v }}</td>@endforeach</tr>
    @empty
      <tr><td colspan="{{ count($head) }}" class="muted">No hay hojas registradas en el periodo.</td></tr>
    @endforelse
  </table>
  <p class="muted" style="margin-top:8px">El reporte no incluye datos personales del consumidor. El detalle de cada hoja (consumidor, pedido y respuesta) se conserva en el sistema.</p>
</body>
</html>
