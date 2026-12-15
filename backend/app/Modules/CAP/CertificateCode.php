<?php

namespace App\Modules\CAP;

use Illuminate\Support\Facades\DB;

/**
 * RN-CAP-07: código de verificación del QR del certificado.
 * No se guarda en claro: se calcula con una clave del servidor a partir del id del certificado y en la base
 * solo queda su huella (training_certificates.verification_hash, la calcula un trigger). Así se puede volver a
 * imprimir el mismo QR sin guardar el código, y quien lea la base no puede armar enlaces de verificación.
 */
final class CertificateCode
{
    public static function for(string $certificateId): string
    {
        $key = (string) (config('escudo.certificate_verify_key') ?: config('app.key'));

        return strtoupper(substr(hash_hmac('sha256', 'cap-cert:'.strtolower($certificateId), $key), 0, 24));
    }

    /** Guarda la huella del código del certificado (el trigger la calcula y borra el texto). */
    public static function assign(string $certificateId): string
    {
        $code = self::for($certificateId);
        DB::update('update training_certificates set verification_code = ? where id = ?', [$code, $certificateId]);

        return $code;
    }
}
