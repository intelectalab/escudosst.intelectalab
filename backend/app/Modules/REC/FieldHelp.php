<?php

namespace App\Modules\REC;

/**
 * Explicaciones breves de los formularios (resources/registry/field_help.json): qué se pone en cada campo y para qué
 * sirve cada registro. Las usan el formulario y la hoja «Cómo llenar» de las plantillas de Excel.
 */
final class FieldHelp
{
    private static ?array $data = null;

    private static function data(): array
    {
        return self::$data ??= json_decode((string) file_get_contents(resource_path('registry/field_help.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** La explicación propia de la tabla manda; si no hay, la general del campo. */
    public static function for(string $table, string $field): ?string
    {
        $d = self::data();

        return ($d['fields']["{$table}.{$field}"] ?? $d['common'][$field] ?? null) ?: null;
    }

    /** Para qué sirve el registro (se muestra arriba del formulario y en la lista). */
    public static function intro(string $table): ?string
    {
        return self::data()['intro'][$table] ?? null;
    }
}
