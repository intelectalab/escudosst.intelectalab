<?php

namespace App\Core\Support;

use App\Core\Adapters\DompdfRenderer;
use App\Core\Auth\Roles;
use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use Symfony\Component\Process\Process;

/**
 * Marca de agua en archivos que salen del sistema (docs/05 §4.1 y §4.5, docs/08 y docs/09: exportaciones médicas con el
 * nombre de quien descarga y la fecha). PDF: se superpone en cada página una hoja con el texto en diagonal (qpdf --overlay);
 * JPG y PNG: el texto se dibuja sobre la imagen. Si no se puede marcar, el archivo no sale.
 */
final class Watermark
{
    public static function text(string $who, string $what): string
    {
        return trim($who).' · '.now('America/Lima')->format('d/m/Y H:i').' · '.$what;
    }

    /** El auditor externo (docs/05 §4.5) solo lee: todo lo que exporta lleva su nombre y la fecha. Null para los demás roles. */
    public static function forAuditor(): ?string
    {
        if (! app()->bound(CompanyContext::class)
            || Roles::base((string) app(CompanyContext::class)->roleCode) !== 'external_auditor') {
            return null;
        }

        return self::text((string) (auth()->user()->full_name ?? 'Auditor externo'), 'Auditoría externa · copia de solo lectura');
    }

    public static function apply(string $bytes, string $mime, string $text): string
    {
        return match ($mime) {
            'application/pdf' => self::pdf($bytes, $text),
            'image/jpeg', 'image/png' => self::image($bytes, $mime, $text),
            default => throw new ApiProblem(422, 'watermark_unsupported', 'No se pudo preparar el archivo', 'Este tipo de archivo no se puede descargar con marca de agua.'),
        };
    }

    private static function pdf(string $bytes, string $text): string
    {
        $dir = sys_get_temp_dir().'/wm-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            file_put_contents("{$dir}/in.pdf", $bytes);
            file_put_contents("{$dir}/wm.pdf", self::overlay($text));
            $p = new Process(['qpdf', '--warning-exit-0', "{$dir}/in.pdf", '--overlay', "{$dir}/wm.pdf", '--repeat=1', '--', "{$dir}/out.pdf"]);
            $p->setTimeout(60)->run();
            if (! $p->isSuccessful() || ! is_file("{$dir}/out.pdf")) {
                report(new \RuntimeException('Marca de agua: '.trim($p->getErrorOutput())));
                throw new ApiProblem(422, 'watermark_failed', 'No se pudo preparar el archivo', 'No se pudo poner la marca de agua en este PDF (puede estar dañado o protegido con contraseña). Pide que lo vuelvan a subir.');
            }

            return (string) file_get_contents("{$dir}/out.pdf");
        } finally {
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
    }

    /** Hoja A4 transparente con el texto repetido en diagonal (qpdf la ajusta al tamaño de cada página). */
    private static function overlay(string $text): string
    {
        $t = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $lines = str_repeat("<p>{$t} &#160; · &#160; {$t}</p>", 16);

        // Capa transparente medida para el motor interno: se arma siempre con él (no es un documento, es una marca encima).
        return app(DompdfRenderer::class)->render('<html><head><style>@page{size:A4;margin:0}html,body{margin:0;background:transparent}
            .w{position:absolute;top:-90mm;left:-140mm;width:490mm;transform:rotate(-35deg);transform-origin:50% 50%;opacity:.16;color:#334155;font-family:"DejaVu Sans",sans-serif;font-size:14pt;font-weight:bold}
            .w p{margin:0 0 18mm;white-space:nowrap;text-align:center}</style></head><body><div class="w">'.$lines.'</div></body></html>', ['paper' => 'A4']);
    }

    private static function image(string $bytes, string $mime, string $text): string
    {
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            throw new ApiProblem(422, 'watermark_failed', 'No se pudo preparar el archivo', 'No se pudo poner la marca de agua en esta imagen. Pide que la vuelvan a subir.');
        }
        imagealphablending($img, true);
        $w = imagesx($img);
        $h = imagesy($img);
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        $size = max(10, (int) round(min($w, $h) / 32));
        $color = imagecolorallocatealpha($img, 51, 65, 85, 90);
        $shadow = imagecolorallocatealpha($img, 255, 255, 255, 100);
        $step = $size * 6;
        for ($y = -$h; $y < $h * 2; $y += $step) {
            imagettftext($img, $size, 30, 0, $y + 1, $shadow, $font, str_repeat($text.'   ', 6));
            imagettftext($img, $size, 30, 0, $y, $color, $font, str_repeat($text.'   ', 6));
        }
        ob_start();
        $mime === 'image/png' ? imagepng($img) : imagejpeg($img, null, 90);
        imagedestroy($img);

        return (string) ob_get_clean();
    }
}
