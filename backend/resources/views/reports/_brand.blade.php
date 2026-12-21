{{-- RN-CON-04 y pie discreto de EscudoSST en los PDF del servidor. --}}
@if (! empty($pdfBrand) && (! empty($pdfBrand['text']) || ! empty($pdfBrand['powered'])))
  <p style="margin-top: 14px; border-top: 1px solid #ccc; padding-top: 4px; text-align: center; font-size: 8px; color: #666;">
    @if (! empty($pdfBrand['text']))
      {{ $pdfBrand['text'] }}@if (! empty($pdfBrand['powered'])) · Con EscudoSST @endif
    @else
      Generado con EscudoSST
    @endif
  </p>
@endif
