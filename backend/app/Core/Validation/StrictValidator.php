<?php

namespace App\Core\Validation;

use Illuminate\Validation\Validator;

/**
 * Validador de la aplicación: la regla «email» (con o sin «:rfc») además exige un correo que los servidores de correo
 * entregan sin sorpresas: sin tildes ni ñ, sin espacios y con dominio completo (nombre@empresa.com).
 * La validación propia de Laravel acepta «josé@empresa.com» o «jose@empresa» y el correo nunca llegaría.
 *
 * «email:existing» es para buscar un correo ya guardado (iniciar sesión, recuperar la contraseña): solo pide la forma
 * general, así un usuario antiguo con un correo fuera de esta regla nunca queda sin poder entrar.
 */
class StrictValidator extends Validator
{
    /** Parte local: letras sin tilde, números y . _ % + - (sin punto al inicio, al final ni dos seguidos). Dominio con punto y terminación de letras. */
    public const EMAIL_PATTERN = '/^[A-Za-z0-9_%+-]+(\.[A-Za-z0-9_%+-]+)*@([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/';

    public function validateEmail($attribute, $value, $parameters)
    {
        $existing = in_array('existing', $parameters, true);
        $parameters = array_values(array_diff($parameters, ['existing']));

        return parent::validateEmail($attribute, $value, $parameters) && ($existing || self::isDeliverable($value));
    }

    public static function isDeliverable(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 254 && preg_match(self::EMAIL_PATTERN, $value) === 1;
    }
}
