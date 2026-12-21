{{-- SEC-04: registro de tratamiento y ficha del flujo transfronterizo (docs/10 §1.1, §1.2 y §1.3). Los destinos salen de la lista de subencargados activos. --}}
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Registro de tratamiento y flujo transfronterizo</title>
<style>
  @page { margin: 30px 34px; }
  body { font-family: DejaVu Sans, sans-serif; color: #1b2a3a; font-size: 8.5px; line-height: 1.4; }
  .title { font-size: 14px; font-weight: bold; color: #0D3B6E; }
  h2 { font-size: 11px; color: #0D3B6E; margin: 14px 0 2px; }
  .muted { color: #5b6b7c; }
  .tag { color: #9a6700; font-weight: bold; }
  table.t { width: 100%; border-collapse: collapse; margin-top: 6px; }
  table.t th, table.t td { border: 1px solid #b9c4d0; padding: 3px 4px; vertical-align: top; text-align: left; }
  table.t th { background: #0D3B6E; color: #fff; font-size: 7.5px; }
  table.t tr { page-break-inside: avoid; }
  .note { border: 1px solid #e0c36b; background: #fff8e1; padding: 5px 7px; margin-top: 8px; }
</style>
</head>
<body>
  <div class="title">REGISTRO DE TRATAMIENTO Y FLUJO TRANSFRONTERIZO DE DATOS PERSONALES</div>
  <div><b>{{ $provider['legal_name'] ?? '—' }}</b>@if(! empty($provider['ruc'])) · RUC {{ $provider['ruc'] }}@endif · EscudoSST</div>
  @if(! empty($provider['legal_address']))<div>Domicilio: {{ $provider['legal_address'] }}</div>@endif
  <div class="muted">Ley 29733 y su Reglamento (D.S. 016-2024-JUS) · Generado el {{ $generated }}</div>
  <div class="note">Documento de trabajo para revisión del abogado especialista en protección de datos personales. Lo marcado&nbsp;
    <span class="tag">a confirmar</span> no está definido y no debe presentarse a la ANPD sin esa revisión.</div>

  <h2>1. Actividades de tratamiento</h2>
  <table class="t">
    <tr><th style="width:15%">Tratamiento</th><th style="width:11%">Rol de EscudoSST</th><th style="width:12%">Titular del banco de datos</th><th style="width:20%">Datos</th><th style="width:15%">Finalidad</th><th style="width:13%">Base legal</th><th>Medidas de seguridad</th></tr>
    <tr><td>Trabajadores de las empresas clientes (incluye trabajadores de contratistas)</td><td>Encargado del tratamiento</td><td>Empresa cliente (empleador)</td>
      <td>Identificación, contacto, cargo, área y sede, capacitaciones, EPP, inspecciones, accidentes e incidentes, firmas</td>
      <td>Que la empresa cumpla la Ley 29783 con el sistema, según sus instrucciones</td><td>Obligación legal del empleador (Ley 29783); cláusula informativa de la empresa</td>
      <td>Separación por empresa en la base (RLS), documento y celular cifrados, roles y permisos, auditoría</td></tr>
    <tr><td>Datos de salud: exámenes médicos, vigilancia, descansos médicos, grupos vulnerables</td><td>Encargado del tratamiento</td><td>Empresa cliente (empleador)</td>
      <td>Datos sensibles de salud y aptitud</td><td>Vigilancia de la salud de los trabajadores exigida por la normativa SST</td>
      <td>Obligación legal SST; consentimiento expreso y por escrito si el tratamiento excede lo exigido (registrado por trabajador)</td>
      <td>Base de datos médica separada, archivos cifrados con llave propia, nueva autenticación para entrar, registro inalterable de accesos</td></tr>
    <tr><td>Participantes externos y compradores de cursos</td><td>Encargado del tratamiento</td><td>Empresa que vende los cursos</td>
      <td>Identificación y teléfono (cifrados), correo, compras, matrículas y certificados</td><td>Vender, dictar y certificar cursos</td>
      <td>Aviso de privacidad de la empresa vendedora; publicidad solo con consentimiento separado y revocable</td>
      <td>Datos cifrados, separación por empresa, baja de publicidad por enlace</td></tr>
    <tr><td>Usuarios y clientes de la plataforma</td><td>Responsable del tratamiento</td><td>{{ $provider['legal_name'] ?? 'EscudoSST' }}</td>
      <td>Nombre, correo, teléfono, datos de facturación (RUC, razón social), accesos</td><td>Prestar el servicio, facturar y dar soporte</td>
      <td>Ejecución del contrato; obligación tributaria para los comprobantes</td><td>Doble factor de autenticación, auditoría inalterable</td></tr>
    <tr><td>Sitio web: demostraciones, contacto, cotizaciones, Libro de Reclamaciones, boletín y cookies</td><td>Responsable del tratamiento</td><td>{{ $provider['legal_name'] ?? 'EscudoSST' }}</td>
      <td>Nombre, correo, teléfono, empresa; datos del reclamo; preferencias de cookies con IP en hash</td>
      <td>Atender la solicitud o el reclamo; enviar el boletín a quien se suscribe</td>
      <td>Aceptación del aviso de privacidad (versión registrada); comunicaciones comerciales con consentimiento separado</td>
      <td>Aceptaciones inalterables con versión, fecha e IP; protección contra envíos automáticos</td></tr>
  </table>
  <p class="muted">Plazos de conservación: parámetros de retención del sistema,&nbsp;<span class="tag">a confirmar</span> con el abogado y el contador.
    Los derechos ARCO de los trabajadores se ejercen ante su empleador; el sistema da las herramientas.</p>

  <h2>2. Flujo transfronterizo: destinos de los datos</h2>
  <table class="t">
    <tr><th style="width:14%">Proveedor (subencargado)</th><th style="width:9%">País</th><th style="width:22%">Finalidad</th><th style="width:25%">Datos tratados</th><th style="width:22%">Base de la transferencia</th><th>Estado</th></tr>
    @forelse($subs as $r)
      <tr><td>{{ $r->name }}@if($r->website)<br><span class="muted">{{ $r->website }}</span>@endif</td><td>{{ $r->country_name }}</td><td>{{ $r->purpose }}</td>
        <td>{{ $r->data_categories }}</td><td>{{ $r->transfer_basis ?: '—' }}</td><td>@if($r->to_validate)<span class="tag">a confirmar</span>@else Confirmado @endif</td></tr>
    @empty
      <tr><td colspan="6" class="muted">No hay subencargados activos en la lista.</td></tr>
    @endforelse
  </table>
  <p class="muted">Solo figuran los proveedores contratados y activos en Panel de la plataforma › Sitio web › Subencargados (la misma lista pública de /confianza).</p>

  <h2>3. Comunicación a la ANPD</h2>
  <p>Quién comunica el flujo transfronterizo (EscudoSST o cada empresa cliente), con qué formato y en qué plazo:&nbsp;
    <span class="tag">a confirmar</span> por el abogado. Este documento es la ficha técnica que EscudoSST entrega a sus clientes para esa comunicación.</p>
</body>
</html>
