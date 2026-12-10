<?php

// Marca de agua de los archivos que salen del sistema (docs/05 §4.1 y §4.5): PDF con qpdf y JPG/PNG con GD.

use App\Core\Http\ApiProblem;
use App\Core\Support\Watermark;

it('marca cada página de un PDF y el texto se sigue leyendo', function () {
    $in = samplePdfForTests('Hemoglobina 14.2');
    $out = Watermark::apply($in, 'application/pdf', Watermark::text('Dra. Prueba', 'Confidencial: dato médico'));
    expect($out)->toStartWith('%PDF');
    expect(pdfOverlaidPagesForTests($in))->toBe(0);
    expect(pdfOverlaidPagesForTests($out))->toBeGreaterThan(0);
    expect(pdfTextForTests($out))->toContain('Hemoglobina 14.2')->toContain('Dra. Prueba');
});

it('marca una imagen PNG sin cambiar su tamaño', function () {
    $i = imagecreatetruecolor(300, 200);
    imagefill($i, 0, 0, imagecolorallocate($i, 255, 255, 255));
    ob_start();
    imagepng($i);
    $png = (string) ob_get_clean();
    $out = Watermark::apply($png, 'image/png', 'Dra. Prueba · 01/01/2026 10:00 · Confidencial');
    expect($out)->not->toBe($png);
    $size = getimagesizefromstring($out);
    expect($size[0])->toBe(300)->and($size[1])->toBe(200);
});

it('no deja salir un archivo que no puede marcar', function () {
    expect(fn () => Watermark::apply('esto no es un PDF', 'application/pdf', 'x'))->toThrow(ApiProblem::class);
    expect(fn () => Watermark::apply('texto', 'text/plain', 'x'))->toThrow(ApiProblem::class);
});
