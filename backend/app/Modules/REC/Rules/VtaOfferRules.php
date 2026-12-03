<?php

namespace App\Modules\REC\Rules;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Venta de cursos (M-VTA SCR-VTA-03): la imagen de la oferta se muestra en el catálogo público, así que debe ser una imagen
 * (PNG, JPG o WebP) de la empresa y nunca un archivo de salud.
 */
class VtaOfferRules extends RecordRules
{
    private const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        if ($res['table'] !== 'course_offers' || empty($values['image_file_id']) || ($current?->image_file_id ?? null) === $values['image_file_id']) {
            return;
        }
        $id = (string) $values['image_file_id'];
        $f = Str::isUuid($id) ? DB::selectOne("select mime_type, is_medical from files where id = ? and deleted_at is null and status = 'available'", [$id]) : null;
        if (! $f || $f->is_medical) {
            $this->fail('image_file_id', 'La imagen no existe: súbela de nuevo.');
        }
        if (! in_array($f->mime_type, self::IMAGE_TYPES, true)) {
            $this->fail('image_file_id', 'La imagen del curso debe ser PNG, JPG o WebP.');
        }
    }
}
