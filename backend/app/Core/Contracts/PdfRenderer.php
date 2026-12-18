<?php

namespace App\Core\Contracts;

/**
 * Motor de PDF (docs/01 §2.1). Recibe el HTML completo del documento y devuelve los bytes del PDF.
 * Implementaciones: GotenbergPdfRenderer (servicio «pdf» aislado, sin internet: el de producción) y DompdfRenderer (dentro de
 * la API: desarrollo, pruebas y respaldo si el servicio no está). Se elige con escudo.pdf.driver (PDF_DRIVER).
 */
interface PdfRenderer
{
    /**
     * @param  array{paper?: 'A4'|'letter', orientation?: 'portrait'|'landscape'}  $options
     */
    public function render(string $html, array $options = []): string;

    /** Nombre del motor (para la salud del sistema y la bitácora). */
    public function name(): string;
}
