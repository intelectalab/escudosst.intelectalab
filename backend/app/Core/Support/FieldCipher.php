<?php

namespace App\Core\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Cifrado de los campos sensibles de la base principal (docs/10 §2 y §3): número de documento, celular, contacto de
 * emergencia, correos y teléfonos de contacto, secretos de doble factor, tokens y secretos de proveedores.
 *
 * - Llave propia FIELD_KEY (no la de sesiones APP_KEY) y AES-256-GCM.
 * - Rotación: la llave anterior pasa a FIELD_PREVIOUS_KEYS (separadas por coma), se pone una nueva en FIELD_KEY y
 *   «php artisan escudo:fields-reencrypt» vuelve a cifrar todo con la nueva por la cola; cuando informa 0 pendientes,
 *   la llave anterior se puede quitar.
 * - Lo cifrado antes de existir FIELD_KEY (APP_KEY con AES-256-CBC) se sigue leyendo; el re-cifrado lo pasa a la llave
 *   de campos. Sin FIELD_KEY se cifra como antes (APP_KEY), para no cortar una instalación que aún no la tiene.
 * - La base médica no pasa por aquí: tiene su propia llave (MedicalCipher).
 */
final class FieldCipher
{
    /** Prefijo de todo valor cifrado por Laravel: base64 de «{"iv":». */
    public const PREFIX = 'eyJpdiI6';

    private static ?Encrypter $current = null;

    /** @var list<Encrypter>|null llave actual y anteriores, cada una sola, para saber con cuál se cifró un valor */
    private static ?array $all = null;

    private static ?string $loadedFor = null;

    public static function configured(): bool
    {
        return self::load() !== null;
    }

    public static function encrypt(string $value): string
    {
        $e = self::load();

        return $e ? $e->encryptString($value) : Crypt::encryptString($value);
    }

    public static function decrypt(string $payload): string
    {
        foreach (self::encrypters() as $e) {
            try {
                return $e->decryptString($payload);
            } catch (DecryptException) {
                // Se prueba con la siguiente llave.
            }
        }

        // Cifrado antes de la llave de campos (APP_KEY, o una de APP_PREVIOUS_KEYS).
        return Crypt::decryptString($payload);
    }

    /** ¿El valor ya está cifrado con la llave de campos actual? (si no, el re-cifrado lo pasa a ella) */
    public static function isCurrent(string $payload): bool
    {
        $e = self::load();
        if (! $e) {
            return true;
        }
        try {
            $e->decryptString($payload);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /** Para pruebas: vuelve a leer la configuración. */
    public static function reset(): void
    {
        self::$current = null;
        self::$all = null;
        self::$loadedFor = null;
    }

    private static function load(): ?Encrypter
    {
        $key = (string) config('escudo.fields.key');
        $prev = (string) config('escudo.fields.previous_keys');
        if (self::$loadedFor === $key."\n".$prev) {
            return self::$current;
        }
        self::$loadedFor = $key."\n".$prev;
        self::$current = $key !== '' ? new Encrypter(self::raw($key, 'FIELD_KEY'), 'aes-256-gcm') : null;
        self::$all = array_values(array_filter(array_merge(
            [self::$current],
            array_map(fn ($k) => new Encrypter(self::raw($k, 'FIELD_PREVIOUS_KEYS'), 'aes-256-gcm'), array_filter(array_map('trim', explode(',', $prev))))
        )));

        return self::$current;
    }

    /** @return list<Encrypter> */
    private static function encrypters(): array
    {
        self::load();

        return self::$all ?? [];
    }

    private static function raw(string $key, string $name): string
    {
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! is_string($raw) || strlen($raw) !== 32) {
            throw new RuntimeException("{$name} debe tener 32 bytes (genérala con: echo \"base64:\$(openssl rand -base64 32)\").");
        }

        return $raw;
    }
}
