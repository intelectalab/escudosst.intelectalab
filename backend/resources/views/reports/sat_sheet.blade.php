{{-- Ficha de notificación al MTPE (SatSheetController): mismos campos, orden y numeración de los formularios del D.S. 006-2022-TR. --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Ficha de notificación {{ $s['event']['code'] }}</title>
<style>
  @page { margin: 32px 36px; }
  body { font-family: DejaVu Sans, sans-serif; color: #1b2a3a; font-size: 9px; line-height: 1.35; }
  .bar { background: #0D3B6E; color: #fff; font-weight: bold; padding: 4px 6px; margin-top: 10px; page-break-after: avoid; }
  .title { font-size: 14px; font-weight: bold; color: #0D3B6E; }
  .muted { color: #5b6b7c; }
  table { width: 100%; border-collapse: collapse; }
  td { border: 1px solid #b9c4d0; padding: 3px 5px; vertical-align: top; }
  td.n { width: 30px; text-align: center; color: #5b6b7c; }
  td.k { width: 42%; background: #f4f6f9; }
  tr { page-break-inside: avoid; }
  .warn { border: 1px solid #b42318; color: #b42318; padding: 4px 8px; margin: 8px 0; }
  .miss { color: #b42318; font-weight: bold; }
</style>
</head>
<body>
  @if(! empty($pdfBrand['logo']))
    <div style="margin-bottom: 6px;"><img src="{{ $pdfBrand['logo'] }}" alt="Logo" style="max-height: 42px; max-width: 150px;"></div>
  @endif
  <div class="muted">FORMULARIO N° {{ $s['form']['number'] }} · {{ $s['form']['norm'] }}</div>
  <div class="title">{{ mb_strtoupper($s['form']['title']) }}</div>
  @if($s['blank'] ?? false)
    <div class="muted">Formulario en blanco, para revisar la versión. Generado el {{ $generatedAt }}.</div>
  @else
  <div>Evento {{ $s['event']['code'] }} · {{ $company['legal_name'] }}</div>
  <div class="muted">Ficha de apoyo para llenar el SAT del Ministerio de Trabajo. No reemplaza la notificación. Generada el {{ $generatedAt }}.</div>
  @endif
  @if($s['form']['presented_by'] === 'medical_center' && ! ($s['blank'] ?? false))
    <div class="muted">Este formulario lo presenta el centro médico: entrégale esta ficha con los datos de la empresa y de la persona.</div>
  @endif
  @if($s['notification'] && $s['notification']->notified_at)
    <div><b>Notificada el {{ \Illuminate\Support\Carbon::parse($s['notification']->notified_at)->timezone('America/Lima')->format('d/m/Y H:i') }}</b>
      @if($s['notification']->notification_number) · N° {{ $s['notification']->notification_number }} @endif</div>
  @endif
  @if($s['missing'])
    <div class="warn">{{ count($s['missing']) === 1 ? 'Falta 1 dato obligatorio' : 'Faltan '.count($s['missing']).' datos obligatorios' }}. En la ficha se marca como «Falta».</div>
  @endif
  @foreach($s['sections'] as $sec)
    <div class="bar">{{ $sec['title'] }}</div>
    <table>
      @foreach($sec['fields'] as $f)
        <tr>
          <td class="n">{{ $f['n'] }}</td>
          <td class="k">{{ $f['label'] }}</td>
          <td>
            @if($f['text'] !== null) {!! nl2br(e($f['text'])) !!}
            @elseif(! $f['applies']) <span class="muted">No corresponde</span>
            @elseif($f['center']) <span class="muted">Lo llena el centro médico</span>
            @elseif($f['optional'] ?? false) <span class="muted">Opcional</span>
            @elseif($f['required']) <span class="miss">Falta</span>
            @endif
          </td>
        </tr>
      @endforeach
    </table>
  @endforeach
</body>
</html>
