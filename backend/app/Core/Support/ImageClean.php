<?php

namespace App\Core\Support;

use App\Core\Http\ApiProblem;
use Illuminate\Http\UploadedFile;

/**
 * docs/10 §6 «Subida de archivos: re-codificación de imágenes» y docs/02 §10: toda foto subida se vuelve a guardar desde
 * sus píxeles, sin los metadatos EXIF/XMP del celular (ubicación GPS, equipo, fecha, nombre del autor). Antes se aplica la
 * orientación que indica el EXIF, para que la foto no quede de costado al perder ese dato.
 *
 * - JPEG, PNG y WebP. PNG y WebP conservan la transparencia. No se cambia el tamaño.
 * - AVIF, ICO y SVG no se re-codifican (GD no los escribe): se guardan como llegan.
 * - Una imagen que dice ser JPEG/PNG/WebP pero no se puede leer se rechaza: no es una imagen válida.
 */
final class ImageClean
{
    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** ¿Este tipo se re-codifica? */
    public static function handles(string $mime): bool
    {
        return in_array($mime, self::TYPES, true);
    }

    /**
     * Re-codifica en su lugar el archivo temporal subido (los módulos lo guardan después ya limpio). Devuelve true si lo
     * limpió y false si el tipo no se re-codifica.
     */
    public static function uploaded(UploadedFile $file, string $mime, string $field = 'file'): bool
    {
        if (! self::handles($mime)) {
            return false;
        }
        $path = (string) $file->getRealPath();
        $clean = self::bytes((string) file_get_contents($path), $mime, $path);
        if ($clean === null) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa el archivo', 'La imagen está dañada o no se puede leer. Ábrela y guárdala de nuevo, o sube otra.',
                ['errors' => [$field => ['La imagen está dañada o no se puede leer.']]]);
        }
        file_put_contents($path, $clean);
        clearstatcache(true, $path);

        return true;
    }

    /**
     * Bytes de la imagen re-codificada (mismo formato), o null si no se puede leer. $path (opcional) permite leer la
     * orientación EXIF del archivo; sin él se lee de los bytes.
     */
    public static function bytes(string $bytes, string $mime, ?string $path = null): ?string
    {
        if (! self::handles($mime) || $bytes === '') {
            return null;
        }
        if ($mime === 'image/webp' && ! function_exists('imagecreatefromwebp')) {
            return null;
        }
        // Ethical hacking (bomba de píxeles): se mide la imagen antes de abrirla; más de 40 megapíxeles no se procesa.
        $size = @getimagesizefromstring($bytes);
        if (! $size || (int) $size[0] * (int) $size[1] > 40_000_000) {
            return null;
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            return null;
        }
        if ($mime === 'image/jpeg') {
            $img = self::orient($img, $path ?? 'data://image/jpeg;base64,'.base64_encode($bytes));
        }
        if ($mime !== 'image/jpeg') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }
        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($img, null, 88),
            'image/png' => imagepng($img, null, 6),
            default => imagewebp($img, null, 85),
        };
        $out = (string) ob_get_clean();
        imagedestroy($img);

        return $ok && $out !== '' ? $out : null;
    }

    /** Gira o voltea la foto según la orientación EXIF (1 a 8). */
    private static function orient(\GdImage $img, string $source): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($source);
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if (in_array($o, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($o) {
            3, 4 => 180,
            6, 7 => -90,   // 90° a la derecha (7: después de voltear)
            5, 8 => 90,    // 90° a la izquierda (5: después de voltear)
            default => 0,
        };
        if ($angle !== 0) {
            $r = imagerotate($img, $angle, 0);
            if ($r) {
                imagedestroy($img);
                $img = $r;
            }
        }

        return $img;
    }
}
