{{-- RN-CON-04: pie de la marca blanca de la consultora en los PDF del servidor. --}}
@if (! empty($pdfBrand))
  <p style="margin-top: 14px; border-top: 1px solid #ccc; padding-top: 4px; text-align: center; font-size: 8px; color: #666;">{{ $pdfBrand['text'] }}@if ($pdfBrand['powered']) · Con EscudoSST @endif</p>
@endif
