<?php

namespace App\Modules\REC\Sat;

/**
 * Tablas maestras de los formularios de notificación (Anexos del D.S. 006-2022-TR, El Peruano 28/04/2022), tal como se publicaron
 * (resources/sat/tablas.json). La tabla 12 va en dos partes: 12S (SCTR salud) y 12P (SCTR pensión). «p» es el código del nivel superior.
 */
final class SatTables
{
    /** @var array<string, list<array{c: string, l: string, p?: string}>>|null */
    private static ?array $data = null;

    /** @return array<string, list<array{c: string, l: string, p?: string}>> */
    public static function all(): array
    {
        return self::$data ??= json_decode((string) file_get_contents(resource_path('sat/tablas.json')), true, 512, JSON_THROW_ON_ERROR)['tablas'];
    }

    /** @return array{c: string, l: string, p?: string}|null */
    public static function find(string $table, ?string $code): ?array
    {
        foreach ($code === null ? [] : self::all()[$table] ?? [] as $row) {
            if ($row['c'] === $code) {
                return $row;
            }
        }

        return null;
    }

    public static function label(string $table, ?string $code): ?string
    {
        $row = self::find($table, $code);

        return $row ? "{$row['c']} · {$row['l']}" : null;
    }

    public static function hasChildren(string $table, ?string $code): bool
    {
        return $code !== null && in_array($code, array_column(self::all()[$table] ?? [], 'p'), true);
    }

    /** Compara un nombre escrito a mano con una opción de la tabla («Pacífico EPS» → 112); sin una única coincidencia no adivina. */
    public static function guess(string $table, ?string $name): ?string
    {
        $norm = fn (string $s) => preg_replace('/[^a-z ]/', '', strtolower(strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u'])));
        $words = explode(' ', $norm((string) $name));
        $hits = [];
        foreach (self::all()[$table] ?? [] as $row) {
            foreach (['rimac', 'pacifico', 'mapfre', 'sanitas', 'positiva', 'essalud', 'onp'] as $brand) {
                if (str_contains($norm($row['l']), $brand) && in_array($brand, $words, true)) {
                    $hits[$row['c']] = true;
                }
            }
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }
}
