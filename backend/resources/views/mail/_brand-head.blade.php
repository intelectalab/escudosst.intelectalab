{{-- Cabecera de los correos: el logo del sitio (RN-WEB-05) o el nombre de la marca (o de la marca blanca de la consultora). --}}
@if (! empty($brand['logo']))
    <img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] ?? 'EscudoSST' }}" height="32" style="display:block;height:32px;width:auto;max-width:200px;border:0;">
@else
    {{ $brand['name'] ?? 'EscudoSST' }}
@endif
