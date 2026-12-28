<?php

namespace App\Modules\REC\Sat;

use App\Core\Http\ApiProblem;
use App\Modules\IAA\Sensitive;

/**
 * Cambios del Dueño a los formularios del MTPE: arma el contenido de la versión nueva a partir de la anterior y dice qué cambió.
 *
 * - Una pregunta del decreto conserva su clave, su tipo y su enlace con los datos del sistema: se le cambia el número, el texto, el orden, si es
 *   obligatoria y si se muestra. No se borra, se oculta.
 * - Una pregunta agregada (clave x_…) se llena a mano en la ficha. Si la llena el centro médico, sale en blanco y no se guarda (RN-ACC-15).
 * - El código de una opción publicada no cambia (hay fichas que lo usan): se le cambia el texto o se oculta.
 */
final class SatFormEditor
{
    public const TYPES = ['text', 'area', 'date', 'time', 'int', 'money', 'bool', 'code'];

    /**
     * @param array<string, mixed> $in
     * @param array<string, mixed> $prev contenido de la versión anterior
     * @return array<string, mixed>
     */
    public static function build(array $in, array $prev): array
    {
        $tables = self::tables((array) ($in['tables'] ?? []), $prev['tables']);
        $forms = [];
        foreach (array_keys(SatForms::TITLES) as $n) {
            $f = $in['forms'][$n] ?? null;
            if (! is_array($f)) {
                self::fail("forms.{$n}", "Falta el Formulario {$n}.");
            }
            $forms[$n] = self::form($n, $f, $prev['forms'][$n], $tables);
        }

        return ['forms' => $forms, 'tables' => $tables];
    }

    /** @return array<string, mixed> */
    private static function form(int $n, array $in, array $prev, array $tables): array
    {
        $at = "forms.{$n}";
        $known = self::byKey($prev);
        $base = SatForms::fields($n);
        $seen = [];
        $sections = [];
        $visible = 0;
        foreach (array_values((array) ($in['sections'] ?? [])) as $i => $s) {
            $fields = [];
            foreach (array_values((array) ($s['fields'] ?? [])) as $f) {
                $key = is_string($f['key'] ?? null) ? $f['key'] : '';
                $where = "{$at}.{$key}";
                if (isset($seen[$key])) {
                    self::fail($where, "Formulario {$n}: una pregunta está repetida.");
                }
                $seen[$key] = true;
                $label = self::str($f['label'] ?? null, 300, $where, "Formulario {$n}: escribe el texto de todas las preguntas.");
                if (isset($base[$key])) {
                    $row = $base[$key];
                } elseif (preg_match('/^x_[a-z0-9]{4,20}$/', $key)) {
                    $row = self::custom($n, $key, $label, $f, $known[$key] ?? null, $tables, $where);
                } else {
                    self::fail($where, "Formulario {$n}: hay una pregunta que no se reconoce.");
                }
                $row = ['n' => mb_substr(trim((string) (is_scalar($f['n'] ?? null) ? $f['n'] : '')), 0, 8), 'key' => $key, 'label' => $label] + array_diff_key($row, ['optional' => 1, 'off' => 1]);
                if ($f['optional'] ?? false) {
                    $row['optional'] = true;
                }
                if ($f['off'] ?? false) {
                    $row['off'] = true;
                } else {
                    $visible++;
                }
                $fields[] = $row;
            }
            if ($fields) {
                $sections[] = ['title' => self::str($s['title'] ?? null, 200, "{$at}.section.{$i}", "Formulario {$n}: escribe el título de todas las secciones."), 'fields' => $fields];
            }
        }
        if ($lost = array_diff_key($known, $seen)) {
            self::fail($at, "Formulario {$n}: falta «".reset($lost)['label'].'». Las preguntas publicadas se ocultan, no se borran.');
        }
        if ($visible === 0) {
            self::fail($at, "Formulario {$n}: deja al menos una pregunta visible.");
        }
        if (count($seen) > 200) {
            self::fail($at, "Formulario {$n}: usa hasta 200 preguntas.");
        }

        return ['title' => self::str($in['title'] ?? null, 200, "{$at}.title", "Escribe el título del Formulario {$n}."),
            'presented_by' => ($in['presented_by'] ?? '') === 'medical_center' ? 'medical_center' : 'employer', 'sections' => $sections];
    }

    /** Pregunta agregada por el Dueño. @return array<string, mixed> */
    private static function custom(int $n, string $key, string $label, array $f, ?array $before, array $tables, string $where): array
    {
        $type = $before['type'] ?? ($f['type'] ?? null);
        if (! in_array($type, self::TYPES, true)) {
            self::fail($where, "Formulario {$n}: elige el tipo de respuesta de «{$label}».");
        }
        $row = ['type' => $type];
        if ($type === 'code') {
            $table = (string) ($before['table'] ?? $f['table'] ?? '');
            if (! isset($tables[$table])) {
                self::fail($where, "Formulario {$n}: elige la lista de «{$label}».");
            }
            $row['table'] = $table;
        }
        // Una pregunta clínica solo puede quedar para el centro médico: sale en blanco y no se guarda.
        if ($before ? ($before['center'] ?? false) : ($f['center'] ?? false)) {
            $row += ['center' => true, 'private' => true];
        } elseif (Sensitive::has($label)) {
            self::fail($where, "«{$label}» pide un dato de salud. Marca que la llena el centro médico: el sistema no guarda diagnósticos.");
        }

        return $row;
    }

    /** @return array<string, array{name: string, rows: list<array<string, mixed>>}> */
    private static function tables(array $in, array $prev): array
    {
        $out = [];
        foreach ($in as $code => $t) {
            $code = (string) $code;
            $old = $prev[$code] ?? null;
            if (! $old && ! preg_match('/^x[a-z0-9]{4,20}$/', $code)) {
                self::fail("tables.{$code}", 'Hay una lista que no se reconoce.');
            }
            $name = self::str($t['name'] ?? null, 150, "tables.{$code}", 'Escribe el nombre de todas las listas.');
            $before = array_column($old['rows'] ?? [], null, 'c');
            $rows = [];
            foreach (array_values((array) ($t['rows'] ?? [])) as $r) {
                $c = trim((string) (is_scalar($r['c'] ?? null) ? $r['c'] : ''));
                if (! preg_match('/^[A-Za-z0-9.]{1,10}$/', $c)) {
                    self::fail("tables.{$code}", "Lista «{$name}»: cada opción lleva un código de hasta 10 letras o números.");
                }
                if (isset($rows[$c])) {
                    self::fail("tables.{$code}", "Lista «{$name}»: el código {$c} está repetido.");
                }
                $row = ['c' => $c, 'l' => self::str($r['l'] ?? null, 300, "tables.{$code}", "Lista «{$name}»: escribe el texto de la opción {$c}.")];
                $p = isset($before[$c]) ? ($before[$c]['p'] ?? null) : (is_scalar($r['p'] ?? null) && (string) $r['p'] !== '' ? (string) $r['p'] : null);
                if ($p !== null) {
                    $row['p'] = (string) $p;
                }
                if ($r['off'] ?? false) {
                    $row['off'] = true;
                }
                $rows[$c] = $row;
            }
            foreach ($rows as $c => $r) {
                if (isset($r['p']) && (! isset($rows[$r['p']]) || $r['p'] === (string) $c)) {
                    self::fail("tables.{$code}", "Lista «{$name}»: el grupo de la opción {$c} no existe.");
                }
            }
            if ($lost = array_diff_key($before, $rows)) {
                self::fail("tables.{$code}", "Lista «{$name}»: falta la opción ".reset($lost)['c'].'. Las opciones publicadas se ocultan, no se borran.');
            }
            if (! array_filter($rows, fn ($r) => ! ($r['off'] ?? false)) || count($rows) > 1000) {
                self::fail("tables.{$code}", "Lista «{$name}»: deja entre 1 y 1000 opciones, con al menos una visible.");
            }
            $out[$code] = ['name' => $name, 'rows' => array_values($rows)];
        }
        if (array_diff_key($prev, $out)) {
            self::fail('tables', 'Falta una de las listas publicadas.');
        }

        return $out;
    }

    /**
     * Qué cambia entre dos versiones, en frases para leer antes de publicar.
     *
     * @return list<string>
     */
    public static function diff(array $a, array $b): array
    {
        $out = [];
        foreach ($b['forms'] as $n => $form) {
            $old = $a['forms'][$n];
            $p = "Formulario {$n}: ";
            if ($old['title'] !== $form['title']) {
                $out[] = "{$p}el título pasa a «{$form['title']}».";
            }
            if ($old['presented_by'] !== $form['presented_by']) {
                $out[] = $p.($form['presented_by'] === 'employer' ? 'ahora lo presenta el empleador.' : 'ahora lo presenta el centro médico.');
            }
            [$x, $y] = [self::byKey($old), self::byKey($form)];
            foreach ($y as $k => $f) {
                $o = $x[$k] ?? null;
                if (! $o) {
                    $out[] = "{$p}se agrega «{$f['label']}».";

                    continue;
                }
                if (($o['off'] ?? false) !== ($f['off'] ?? false)) {
                    $out[] = $p.(($f['off'] ?? false) ? 'se oculta' : 'se vuelve a mostrar')." «{$f['label']}».";
                }
                if ($o['label'] !== $f['label']) {
                    $out[] = "{$p}«{$o['label']}» pasa a «{$f['label']}».";
                }
                if ($o['n'] !== $f['n']) {
                    $out[] = "{$p}«{$f['label']}» pasa del número ".($o['n'] ?: 'vacío').' al '.($f['n'] ?: 'vacío').'.';
                }
                if (($o['optional'] ?? false) !== ($f['optional'] ?? false)) {
                    $out[] = "{$p}«{$f['label']}» pasa a ser ".(($f['optional'] ?? false) ? 'opcional.' : 'obligatoria.');
                }
            }
            $order = fn (array $list, array $other) => array_values(array_filter(array_keys($list), fn ($k) => isset($other[$k])));
            if ($order($x, $y) !== $order($y, $x)) {
                $out[] = "{$p}cambia el orden de las preguntas.";
            }
            $titles = fn (array $f) => array_column($f['sections'], 'title');
            if ($titles($old) !== $titles($form)) {
                $out[] = "{$p}cambian los títulos o el orden de las secciones.";
            }
        }
        foreach ($b['tables'] as $code => $t) {
            $o = $a['tables'][$code] ?? null;
            if (! $o) {
                $out[] = "Lista nueva «{$t['name']}», con ".count($t['rows']).' opciones.';

                continue;
            }
            $before = array_column($o['rows'], null, 'c');
            foreach ($t['rows'] as $r) {
                $w = $before[$r['c']] ?? null;
                $l = "Lista «{$t['name']}»: ";
                if (! $w) {
                    $out[] = "{$l}se agrega «{$r['c']} · {$r['l']}».";
                } else {
                    if ($w['l'] !== $r['l']) {
                        $out[] = "{$l}«{$w['l']}» pasa a «{$r['l']}».";
                    }
                    if (($w['off'] ?? false) !== ($r['off'] ?? false)) {
                        $out[] = $l.(($r['off'] ?? false) ? 'se oculta' : 'se vuelve a mostrar')." «{$r['l']}».";
                    }
                }
            }
            if ($o['name'] !== $t['name']) {
                $out[] = "La lista «{$o['name']}» pasa a llamarse «{$t['name']}».";
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> todas las preguntas, también las ocultas */
    private static function byKey(array $form): array
    {
        return array_column(array_merge([], ...array_column($form['sections'], 'fields')), null, 'key');
    }

    private static function str(mixed $v, int $max, string $field, string $message): string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';
        if ($s === '') {
            self::fail($field, $message);
        }
        if (mb_strlen($s) > $max) {
            self::fail($field, "«".mb_substr($s, 0, 40)."…» es muy largo: usa hasta {$max} caracteres.");
        }

        return $s;
    }

    private static function fail(string $field, string $message): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa el formulario', $message, ['errors' => [$field => [$message]]]);
    }
}
