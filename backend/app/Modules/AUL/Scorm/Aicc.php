<?php

namespace App\Modules\AUL\Scorm;

/**
 * Protocolo HACP de AICC: el contenido lee y guarda su avance enviando un formulario a la dirección que recibió al abrirse.
 * Sus datos se pasan a los de SCORM 1.2, que tiene el mismo modelo, y siguen el mismo camino de guardado.
 */
final class Aicc
{
    private const STATUS = ['p' => 'passed', 'c' => 'completed', 'f' => 'failed', 'i' => 'incomplete', 'b' => 'browsed', 'n' => 'not_attempted'];

    private const EXIT = ['t' => 'time-out', 'l' => 'logout', 's' => 'suspend'];

    /** Grupos «[Nombre]» de un archivo o envío AICC. @return array<string, string> */
    public static function groups(string $text): array
    {
        $out = [];
        $key = null;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (preg_match('/^\s*\[([A-Za-z_ .0-9]{1,60})\]\s*$/', $line, $m)) {
                $key = strtolower(trim($m[1]));
                $out[$key] ??= '';
            } elseif ($key !== null) {
                $out[$key] .= ($out[$key] === '' ? '' : "\n").$line;
            }
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function pairs(string $group): array
    {
        $out = [];
        foreach (explode("\n", $group) as $line) {
            if (str_contains($line, '=') && ! str_starts_with(ltrim($line), ';')) {
                [$k, $v] = explode('=', $line, 2);
                $out[strtolower(trim($k))] = trim($v);
            }
        }

        return $out;
    }

    public static function reply(int $error, string $text, string $data = ''): string
    {
        return "error={$error}\r\nerror_text={$text}\r\nversion=2.2\r\naicc_data={$data}";
    }

    /** Lo que el contenido puede leer. @param array<string, string> $cmi valores de SCORM 1.2 (Runtime::cmi) */
    public static function data(array $cmi, ?string $vendor): string
    {
        $status = str_replace('_', ' ', $cmi['cmi.core.lesson_status']);
        $score = implode(',', array_map(fn ($k) => $cmi["cmi.core.score.{$k}"], $cmi['cmi.core.score.max'] !== '' ? ['raw', 'max', 'min'] : ['raw']));
        $lines = ['[Core]', 'Student_ID='.$cmi['cmi.core.student_id'], 'Student_Name='.$cmi['cmi.core.student_name'], 'Lesson_Location='.str_replace(["\r", "\n"], ' ', $cmi['cmi.core.lesson_location']), 'Credit=C',
            "Lesson_Status={$status}, ".$cmi['cmi.core.entry'], 'Score='.rtrim($score, ','), 'Time='.$cmi['cmi.core.total_time'], 'Lesson_Mode=Normal', '[Core_Lesson]', $cmi['cmi.suspend_data'], '[Core_Vendor]', (string) $vendor,
            '[Student_Data]', 'Mastery_Score='.$cmi['cmi.student_data.mastery_score']];

        return implode("\r\n", $lines);
    }

    /** Lo que envió el contenido, sobre lo que ya había: AICC solo manda lo que cambió. @param array<string, string> $cmi @return array<string, string> */
    public static function merge(array $cmi, string $data): array
    {
        $g = self::groups($data);
        $core = self::pairs($g['core'] ?? '');
        $out = array_intersect_key($cmi, array_flip(['cmi.core.lesson_status', 'cmi.core.lesson_location', 'cmi.core.score.raw', 'cmi.core.score.min', 'cmi.core.score.max', 'cmi.suspend_data']));
        $out['cmi.core.lesson_status'] = str_replace(' ', '_', $out['cmi.core.lesson_status']);
        if (isset($core['lesson_status'])) {
            [$s, $exit] = array_map('trim', explode(',', $core['lesson_status'], 2) + [1 => '']);
            $out['cmi.core.lesson_status'] = self::STATUS[strtolower($s[0] ?? '')] ?? $s;
            $out['cmi.core.exit'] = self::EXIT[strtolower($exit[0] ?? '')] ?? '';
        }
        if (isset($core['lesson_location'])) {
            $out['cmi.core.lesson_location'] = $core['lesson_location'];
        }
        if (isset($core['score'])) {
            [$out['cmi.core.score.raw'], $out['cmi.core.score.max'], $out['cmi.core.score.min']] = array_map('trim', explode(',', $core['score'], 3) + [1 => '', 2 => '']);
        }
        if (($core['time'] ?? '') !== '') {
            $out['cmi.core.session_time'] = $core['time'];
        }
        if (isset($g['core_lesson'])) {
            $out['cmi.suspend_data'] = $g['core_lesson'];
        }

        return $out;
    }
}
