<?php

namespace App\Core\Support;

use Illuminate\Support\Str;

/**
 * Formato estándar de claves de objeto en almacenamiento (docs/02 §10 y docs/09 §1):
 *   <company_id>/<module>/<entity>/<uuid>.<ext>
 *
 * Nunca incluye nombres de personas, DNI ni datos clínicos.
 * En disco local compartido, los archivos médicos llevan el prefijo «medical/» para que BackupService
 * los separe de los archivos generales de empresa; en un bucket médico dedicado (S3/B2) va la clave limpia.
 */
final class FileKey
{
    public static function forCompany(string $companyId, ?string $module, ?string $entity, string $uuid, string $ext): string
    {
        $mod = self::module($module);
        $ent = self::entity($entity);
        $cleanExt = self::ext($ext);

        return "{$companyId}/{$mod}/{$ent}/{$uuid}.{$cleanExt}";
    }

    public static function forMedical(string $companyId, string $module, string $entity, string $uuid, string $ext = 'bin', ?string $disk = null): string
    {
        $key = self::forCompany($companyId, $module, $entity, $uuid, $ext);
        $diskName = $disk ?? (string) config('escudo.medical.files_disk', 'local');
        $driver = (string) config("filesystems.disks.{$diskName}.driver", 'local');

        return $driver === 'local' ? "medical/{$key}" : $key;
    }

    private static function module(?string $module): string
    {
        $clean = preg_replace('/[^A-Z0-9_-]/', '', strtoupper(trim((string) $module))) ?: '';

        return $clean !== '' ? substr($clean, 0, 10) : 'GEN';
    }

    private static function entity(?string $entity): string
    {
        $raw = trim((string) $entity);
        if ($raw === '') {
            return 'general';
        }
        if (Str::isUuid($raw)) {
            return strtolower($raw);
        }
        $clean = preg_replace('/[^a-z0-9_-]/', '', strtolower($raw)) ?: '';

        return $clean !== '' ? substr($clean, 0, 64) : 'general';
    }

    private static function ext(string $ext): string
    {
        $clean = preg_replace('/[^a-z0-9]/', '', strtolower(trim($ext))) ?: '';

        return $clean !== '' ? substr($clean, 0, 10) : 'bin';
    }
}
