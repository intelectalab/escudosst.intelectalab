<?php

// Ethical hacking: XSS en textos legales, fórmulas en CSV, colores del certificado y límites de Excel e imágenes.

use App\Core\Support\Csv;
use App\Core\Support\ImageClean;
use App\Core\Support\RichText;

it('el texto legal no deja pasar etiquetas activas aunque la línea no parezca HTML del editor', function () {
    $out = RichText::cleanLegal("## 1. Objeto\n<svg onload=alert(1)>\n<p onclick=\"x\">Texto</p>\nEdad < 18 años");
    expect($out)->not->toContain('<svg')->not->toContain('onload')->not->toContain('onclick')
        ->toContain('## 1. Objeto')->toContain('Edad < 18 años');
});

it('las celdas de CSV que empiezan como fórmula quedan como texto', function () {
    expect(Csv::row(['=HYPERLINK("x")', '+1+1', '-2', '@SUM(A1)', 'Normal', 15, null]))
        ->toBe(["'=HYPERLINK(\"x\")", "'+1+1", '-2', "'@SUM(A1)", 'Normal', 15, null]);
});

it('una imagen de demasiados píxeles no se procesa', function () {
    $img = imagecreatetruecolor(10, 10);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    expect(ImageClean::bytes($png, 'image/png'))->not->toBeNull();
    // Cabecera PNG con 10000 x 10000 (100 MP) declarados: se rechaza sin abrirla.
    $huge = substr($png, 0, 16).pack('NN', 10000, 10000).substr($png, 24);
    expect(ImageClean::bytes($huge, 'image/png'))->toBeNull();
});
