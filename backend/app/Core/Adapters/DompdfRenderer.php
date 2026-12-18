<?php

namespace App\Core\Adapters;

use App\Core\Contracts\PdfRenderer;
use Dompdf\Dompdf;

/** PdfRenderer dentro de la API (sin recursos remotos): desarrollo, pruebas y respaldo si el servicio de PDF no responde. */
final class DompdfRenderer implements PdfRenderer
{
    public function render(string $html, array $options = []): string
    {
        $d = new Dompdf(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $d->loadHtml($html, 'UTF-8');
        $d->setPaper($options['paper'] ?? 'A4', $options['orientation'] ?? 'portrait');
        $d->render();

        return (string) $d->output();
    }

    public function name(): string
    {
        return 'dompdf';
    }
}
