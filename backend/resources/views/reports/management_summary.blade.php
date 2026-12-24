{{-- Resumen de Gerencia en una página (M-DSH, inicio de Gerencia). Solo cifras: ningún nombre ni dato de salud de una persona. --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Resumen de seguridad y salud · {{ $today->format('d/m/Y') }}</title>
<style>
  @page { margin: 40px 46px; }
  body { font-family: DejaVu Sans, sans-serif; color: #1b2a3a; font-size: 11px; line-height: 1.45; }
  h1 { font-size: 19px; color: #0D3B6E; margin: 4px 0 2px; }
  h2 { font-size: 13px; color: #0D3B6E; border-bottom: 1px solid #0D3B6E; padding-bottom: 3px; margin: 18px 0 6px; }
  .muted { color: #5b6b7c; }
  table { width: 100%; border-collapse: collapse; }
  td { border-bottom: 1px solid #d5dde5; padding: 6px 2px; vertical-align: top; }
  td.v { text-align: right; font-weight: bold; }
</style>
</head>
<body>
  @if(! empty($pdfBrand['logo']))
    <div style="margin-bottom: 6px;"><img src="{{ $pdfBrand['logo'] }}" alt="Logo" style="max-height: 42px; max-width: 150px;"></div>
  @endif
  <h1>Resumen de seguridad y salud en el trabajo</h1>
  <div><b>{{ $company->legal_name }}</b> · RUC {{ trim((string) $company->ruc) }}@if($site) · Sede: {{ $site }}@endif</div>
  <div class="muted">Datos al {{ $today->format('d/m/Y') }}</div>

  <h2>Cómo estamos</h2>
  <table>
    @if($status['injured'] !== null)
      <tr><td>Personas accidentadas este mes</td><td class="v">{{ $status['injured'] === 0 ? 'Ninguna' : $status['injured'] }}</td></tr>
      <tr><td>Accidentes en el año</td><td class="v">{{ $status['year']['total'] }}@if($status['year']['total'] > 0) (mortales: {{ $status['year']['fatal'] }}, incapacitantes: {{ $status['year']['disabling'] }}, leves: {{ $status['year']['total'] - $status['year']['fatal'] - $status['year']['disabling'] }})@endif</td></tr>
    @endif
    @if($m['accidents'])
      <tr><td>Días perdidos en el año (mismo periodo del año anterior)</td><td class="v">{{ $m['accidents']['days'] }} ({{ $m['accidents']['previous_days'] }})</td></tr>
    @endif
    @if($status['fit'])
      <tr><td>Personas con aptitud médica vigente</td><td class="v">{{ $status['fit']['fit'] }} de {{ $status['fit']['total'] }}</td></tr>
    @endif
    @if($passt && $passt['total'] > 0)
      <tr><td>Programa del año</td><td class="v">{{ $passt['done'] }} de {{ $passt['total'] }} actividades</td></tr>
    @endif
    @if($m['sunafil'] && $m['sunafil']['score'] !== null)
      <tr><td>Preparación ante SUNAFIL (autodiagnóstico)</td><td class="v">{{ $m['sunafil']['score'] }} de 100</td></tr>
    @endif
  </table>

  <h2>Decisiones pendientes</h2>
  @if(count($m['pending']) === 0)
    <p>No hay documentos esperando aprobación.</p>
  @else
    <table>
      @foreach(array_slice($m['pending'], 0, 6) as $p)
        <tr><td><b>{{ $p['kind'] }}</b>: {{ \Illuminate\Support\Str::limit($p['name'], 90) }}</td></tr>
      @endforeach
    </table>
  @endif

  @if($attention)
    <h2>Dónde poner atención</h2>
    <p>{{ $attention['area'] }} es el área con más reportes de los últimos 90 días: {{ $attention['count'] }} de {{ $attention['total'] }}.</p>
  @endif

  <p class="muted" style="margin-top:22px">Generado por {{ $by }} con los registros de la empresa en EscudoSST.</p>
</body>
</html>
