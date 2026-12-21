{{-- Registro de charlas de cinco minutos con asistencia firmada del periodo (M-CH5 §11). --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Charlas de cinco minutos · {{ $date($from) }} al {{ $date($to) }}</title>
<style>
  @page { margin: 34px 38px; }
  body { font-family: DejaVu Sans, sans-serif; color: #1b2a3a; font-size: 9px; line-height: 1.4; }
  .title { font-size: 15px; font-weight: bold; color: #0D3B6E; }
  .muted { color: #5b6b7c; }
  h2 { font-size: 10px; color: #0D3B6E; border-bottom: 1px solid #0D3B6E; padding-bottom: 2px; margin: 12px 0 4px; }
  table.t { width: 100%; border-collapse: collapse; }
  table.t th, table.t td { border: 1px solid #b9c4d0; padding: 3px 4px; vertical-align: top; text-align: left; }
  table.t th { background: #0D3B6E; color: #fff; font-size: 8px; }
  .talk { page-break-inside: avoid; }
</style>
</head>
<body>
  @if(! empty($pdfBrand['logo']))
    <div style="margin-bottom: 6px;"><img src="{{ $pdfBrand['logo'] }}" alt="Logo" style="max-height: 42px; max-width: 150px;"></div>
  @endif
  <div class="title">REGISTRO DE CHARLAS DE CINCO MINUTOS</div>
  @if($company)<div><b>{{ $company->legal_name }}</b> · RUC {{ trim((string) $company->ruc) }}</div>@endif
  <div class="muted">Del {{ $date($from) }} al {{ $date($to) }} · {{ count($talks) }} charla(s)</div>

  @forelse($talks as $k)
    <div class="talk">
      <h2>{{ $date($k->talk_on) }} · {{ $k->topic }}</h2>
      <div>
        Sede: {{ $k->site ?? '—' }} · Área: {{ $k->area ?? '—' }}@if($k->shift) · Turno: {{ $k->shift }}@endif
        · Expositor: {{ $k->speaker ?? '—' }}@if($k->duration_minutes) · {{ (int) $k->duration_minutes }} min @endif
        · Estado: {{ $status[$k->status] ?? $k->status }}
        · Asistentes: {{ (int) $k->attendees }} (con firma: {{ (int) $k->signed }})
      </div>
      @if(! empty($att[$k->id]))
        <table class="t" style="margin-top:4px">
          <tr><th style="width:6%">N.º</th><th>Asistente</th><th style="width:18%">Documento</th><th style="width:28%">Firma</th></tr>
          @foreach($att[$k->id] as $i => $a)
            <tr><td>{{ $i + 1 }}</td><td>{{ $a['name'] }}</td><td>{{ $a['document'] }}</td><td>{{ $a['how'] }}</td></tr>
          @endforeach
        </table>
      @else
        <p class="muted">Sin asistentes registrados.</p>
      @endif
    </div>
  @empty
    <p class="muted">Sin charlas en el periodo.</p>
  @endforelse
@include('reports._brand')
</body>
</html>
