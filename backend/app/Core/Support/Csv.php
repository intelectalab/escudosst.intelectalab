<?php

namespace App\Core\Support;

/**
 * Ethical hacking (inyección de fórmulas, CWE-1236): un texto escrito por un visitante o un usuario que empieza con
 * = + - @ o tabulación se abriría en Excel como fórmula. Se antepone un apóstrofo para que quede como texto.
 */
final class Csv
{
    public static function cell(mixed $v): mixed
    {
        if (! is_string($v) || $v === '' || is_numeric($v)) {
            return $v;
        }

        return in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;
    }

    /** @param  array<int|string, mixed>  $row */
    public static function row(array $row): array
    {
        return array_map(self::cell(...), $row);
    }
}
