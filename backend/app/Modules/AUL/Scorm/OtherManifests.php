<?php

namespace App\Modules\AUL\Scorm;

use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Manifiestos de los paquetes que no son SCORM (RN-AUL-45): cmi5 (cmi5.xml), xAPI o Tin Can (tincan.xml) y AICC (.crs, .au, .des y .cst).
 * Devuelven el mismo informe que PackageReader, y en cada parte lo que hace falta para abrirla y saber cuándo termina.
 */
final class OtherManifests
{
    private const MOVE_ON = ['Passed', 'Completed', 'CompletedAndPassed', 'CompletedOrPassed', 'NotApplicable'];

    /** @param array<string, int> $names */
    public static function cmi5(string $xml, array $names): array
    {
        $x = PackageReader::xml($xml, 'courseStructure', 'cmi5.xml');
        $course = $x->query("/*/*[local-name()='course']")?->item(0);
        $errors = $parts = [];
        foreach ($x->query("//*[local-name()='au']") ?: [] as $n => $au) {
            /** @var DOMElement $au */
            $id = trim($au->getAttribute('id'));
            $title = self::lang($x, 'title', $au) ?: 'Parte '.($n + 1);
            $href = self::href(self::text($x, 'url', $au), $names, $title, $errors);
            if ($id === '') {
                $errors[] = "La parte «{$title}» no tiene identificador.";
            }
            if ($href === null || $id === '') {
                continue;
            }
            $mastery = $au->getAttribute('masteryScore');
            $move = $au->getAttribute('moveOn') ?: 'NotApplicable';
            $parts[$id] ??= array_filter(['id' => mb_substr($id, 0, 200), 'title' => mb_substr($title, 0, 200), 'href' => $href, 'activity' => $id,
                'move_on' => in_array($move, self::MOVE_ON, true) ? $move : 'NotApplicable', 'mastery' => is_numeric($mastery) && $mastery >= 0 && $mastery <= 1 ? (float) $mastery : null,
                'method' => $au->getAttribute('launchMethod') ?: 'AnyWindow', 'params' => mb_substr((string) self::text($x, 'launchParameters', $au), 0, 4000) ?: null], fn ($v) => $v !== null);
        }

        return self::report('cmi5', $course instanceof DOMElement ? $course->getAttribute('id') : null, $course instanceof DOMElement ? self::lang($x, 'title', $course) : null, array_values($parts), $errors, $names);
    }

    /** @param array<string, int> $names */
    public static function tincan(string $xml, array $names): array
    {
        $x = PackageReader::xml($xml, 'tincan', 'tincan.xml');
        $errors = $parts = [];
        $first = null;
        // Solo se abren las actividades con dirección de lanzamiento: las demás describen preguntas o temas de la misma actividad.
        foreach ($x->query("/*/*[local-name()='activities']/*[local-name()='activity'][*[local-name()='launch']]") ?: [] as $n => $a) {
            /** @var DOMElement $a */
            $id = trim($a->getAttribute('id'));
            $title = self::lang($x, 'name', $a) ?: 'Parte '.($n + 1);
            $href = self::href(self::text($x, 'launch', $a), $names, $title, $errors);
            if ($id === '') {
                $errors[] = "La actividad «{$title}» no tiene identificador.";
            }
            $first ??= [$id, $title];
            if ($href !== null && $id !== '') {
                $parts[$id] ??= ['id' => mb_substr($id, 0, 200), 'title' => mb_substr($title, 0, 200), 'href' => $href, 'activity' => $id];
            }
        }

        return self::report('xapi', $first[0] ?? null, $first[1] ?? null, array_values($parts), $errors, $names);
    }

    /** ¿El .zip trae los archivos de un curso AICC? Devuelve sus nombres por extensión. @param array<string, int> $names @return ?array<string, string> */
    public static function aiccFiles(array $names): ?array
    {
        $out = [];
        foreach (array_keys($names) as $n) {
            $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
            if (! str_contains($n, '/') && in_array($ext, ['crs', 'au', 'des', 'cst'], true)) {
                $out[$ext] ??= $n;
            }
        }

        return isset($out['crs'], $out['au']) ? $out : null;
    }

    /** @param array<string, string> $files @param array<string, int> $names */
    public static function aicc(ZipArchive $zip, array $files, array $names): array
    {
        $read = function (string $ext) use ($zip, $files, $names): string {
            if (! isset($files[$ext]) || $names[$files[$ext]] > 2 * 1024 * 1024) {
                return '';
            }
            $t = (string) $zip->getFromName($files[$ext]);

            return mb_check_encoding($t, 'UTF-8') ? (string) preg_replace('/^\xEF\xBB\xBF/', '', $t) : mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
        };
        $course = Aicc::groups($read('crs'))['course'] ?? '';
        $course = Aicc::pairs($course);
        $titles = array_column(self::csv($read('des')), 'title', 'system_id');
        $units = [];
        foreach (self::csv($read('au')) as $r) {
            if (($r['system_id'] ?? '') !== '') {
                $units[strtolower($r['system_id'])] = $r;
            }
        }
        // El orden lo dice la estructura del curso (.cst); lo que ella no nombra va al final.
        preg_match_all('/\bA\d+\b/i', $read('cst'), $m);
        $order = array_values(array_unique([...array_intersect(array_map('strtolower', $m[0]), array_keys($units)), ...array_keys($units)]));
        $errors = $parts = [];
        foreach ($order as $k) {
            $u = $units[$k];
            $title = trim((string) ($titles[$u['system_id']] ?? '')) ?: 'Parte '.(count($parts) + 1);
            $href = self::href($u['file_name'] ?? null, $names, $title, $errors);
            if ($href === null) {
                continue;
            }
            $web = trim((string) ($u['web_launch'] ?? ''));
            if ($web !== '' && preg_match('/^[\w\-.~%=&+,;:@!$()*\/?]{1,1000}$/', $web)) {
                $href .= (str_contains($href, '?') ? '&' : '?').ltrim($web, '?&');
            }
            $parts[] = array_filter(['id' => mb_substr($u['system_id'], 0, 200), 'title' => mb_substr($title, 0, 200), 'href' => $href, 'mastery' => is_numeric($u['mastery_score'] ?? null) ? (float) $u['mastery_score'] : null,
                'vendor' => mb_substr((string) ($u['core_vendor'] ?? ''), 0, 4000) ?: null], fn ($v) => $v !== null);
        }

        return self::report('aicc', $course['course_id'] ?? null, $course['course_title'] ?? null, $parts, $errors, $names);
    }

    /** @param list<array<string, mixed>> $parts @param list<string> $errors @param array<string, int> $names */
    private static function report(string $standard, ?string $id, ?string $title, array $parts, array $errors, array $names): array
    {
        if (! $parts && ! $errors) {
            $errors[] = 'El manifiesto no indica el recurso de lanzamiento (el archivo con que se abre el curso).';
        }
        $m = $parts[0]['mastery'] ?? null;

        return ['standard' => $standard, 'edition' => null, 'identifier' => mb_substr(trim((string) $id), 0, 200) ?: null, 'title' => mb_substr(trim((string) $title), 0, 200) ?: null,
            'entry_href' => $parts[0]['href'] ?? null, 'sco_count' => max(1, count($parts)), 'mastery_score' => $m === null || abs($m) > 9999 ? null : round($standard === 'cmi5' ? $m * 100 : $m, 2), 'max_seconds' => null,
            'errors' => array_values(array_unique($errors)), 'warnings' => count($parts) > 1 ? ['El paquete trae '.count($parts).' partes.'] : [], 'files' => count($names), 'scos' => $parts];
    }

    /** Dirección de lanzamiento dentro del paquete, o null con su motivo en $errors. @param array<string, int> $names @param list<string> $errors */
    private static function href(?string $href, array $names, string $title, array &$errors): ?string
    {
        $href = str_replace('\\', '/', trim((string) $href));
        if ($href === '') {
            $errors[] = "La parte «{$title}» no indica el archivo con que se abre.";
        } elseif (preg_match(PackageReader::OUTSIDE, $href)) {
            $errors[] = "La parte «{$title}» se abre desde otra dirección de internet. El aula solo abre lo que viene dentro del .zip.";
        } elseif (! isset($names[rawurldecode((string) strtok($href, '?#'))])) {
            $errors[] = 'El archivo «'.mb_substr($href, 0, 120)."» de la parte «{$title}» no está en el paquete.";
        } else {
            return $href;
        }

        return null;
    }

    private static function text(DOMXPath $x, string $name, DOMElement $from): ?string
    {
        $n = $x->query("./*[local-name()='{$name}']", $from)?->item(0);

        return $n ? trim($n->textContent) : null;
    }

    /** Texto en español si lo trae; si no, el primero. */
    private static function lang(DOMXPath $x, string $name, DOMElement $from): string
    {
        $n = $x->query("./*[local-name()='{$name}']/*[local-name()='langstring'][starts-with(@lang, 'es')]", $from)?->item(0)
            ?? $x->query("./*[local-name()='{$name}']/*[local-name()='langstring']", $from)?->item(0)
            ?? $x->query("./*[local-name()='{$name}'][starts-with(@lang, 'es')]", $from)?->item(0)
            ?? $x->query("./*[local-name()='{$name}']", $from)?->item(0);

        return $n ? trim($n->textContent) : '';
    }

    /** Filas de un archivo AICC (la primera trae los nombres de las columnas). @return list<array<string, string>> */
    private static function csv(string $text): array
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, $text);
        rewind($h);
        $head = null;
        $out = [];
        while (($r = fgetcsv($h, null, ',', '"', '')) !== false && count($out) < 1000) {
            if ($r === [null]) {
                continue;
            }
            $r = array_map(fn ($v) => trim((string) $v), $r);
            if ($head === null) {
                $head = array_map('strtolower', $r);

                continue;
            }
            $out[] = array_combine($head, array_slice(array_pad($r, count($head), ''), 0, count($head)));
        }
        fclose($h);

        return $out;
    }
}
