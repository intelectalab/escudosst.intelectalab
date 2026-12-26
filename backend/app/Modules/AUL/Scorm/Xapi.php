<?php

namespace App\Modules\AUL\Scorm;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Declaraciones de los paquetes xAPI y cmi5 (ESC-AUL-T06, RN-AUL-52): revisa la forma, rechaza al actor con nombre, correo o documento, las
 * guarda sin que se puedan cambiar y las traduce al avance de la lección. No es un LRS: el paquete guarda aquí y no consulta lo de otros.
 */
final class Xapi
{
    public const VERSION = '1.0.3';

    private const VERBS = 'http://adlnet.gov/expapi/verbs/';

    public const VOIDED = self::VERBS.'voided';

    private const MAX_STATEMENT = 64000;

    private const SESSION = 'https://w3id.org/xapi/cmi5/context/extensions/sessionid';

    /**
     * Revisa todas y, si están bien, las guarda y actualiza el avance.
     *
     * @param  array{p: object, part: array<string, mixed>, e: ?object, l: ?object, r: ?object, actor: string, registration: string, session: string, user: ?string}  $x
     * @param  list<object>  $list
     * @return array{0: int, 1: list<string>|string} código y los ids, o el motivo
     */
    public static function receive(array $x, array $list): array
    {
        $rows = [];
        foreach ($list as $s) {
            $row = self::check($x, $s);
            if (is_array($row[1])) {
                $rows[] = $row[1];
            } else {
                return [$row[0], $row[1]];
            }
        }
        if ($x['e'] === null) {
            return [200, array_column($rows, 'statement_uuid')];   // prueba del personal: no se guarda
        }
        foreach ($rows as $row) {
            $same = DB::selectOne('select raw_statement from xapi_statements where statement_uuid = ?', [$row['statement_uuid']]);
            if ($same && self::core((string) $same->raw_statement) != self::core($row['raw_statement'])) {
                return [409, 'Ya hay otra declaración con ese identificador.'];
            }
            if ($row['voided_statement_uuid'] !== null) {
                $v = DB::selectOne('select enrollment_id, voided_statement_uuid from xapi_statements where statement_uuid = ?', [$row['voided_statement_uuid']]);
                if (! $v || $v->enrollment_id !== $x['e']->id || $v->voided_statement_uuid !== null) {
                    return [400, 'La declaración que se quiere anular no existe o no se puede anular.'];
                }
            }
        }
        $r = $x['r'];
        $set = [];
        foreach ($rows as $row) {
            if (DB::table('xapi_statements')->insertOrIgnore($row) === 0) {
                continue;   // repetida: ya se contó
            }
            foreach (self::effect($x, $row, $r) as $k => $v) {
                $set[$k] = $r->{$k} = $v;
            }
        }
        $before = $r->completed_at;
        $after = Runtime::settle($x['e'], $x['l'], $x['p'], $r, $set, (string) $x['user'])['row'];
        if ($x['p']->standard === 'cmi5' && $before === null && $after->completed_at !== null) {
            self::own($x, 'https://w3id.org/xapi/adl/verbs/satisfied', 'satisfied');
        }

        return [200, array_column($rows, 'statement_uuid')];
    }

    /** Declaración que emite el aula (cmi5: abierto y cumplido). @param array<string, mixed> $x */
    public static function own(array $x, string $verb, string $name): void
    {
        $s = ['id' => (string) Str::uuid(), 'actor' => RunLink::agent($x['actor']), 'verb' => ['id' => $verb, 'display' => ['en' => $name]],
            'object' => ['objectType' => 'Activity', 'id' => RunLink::activity($x['p'], $x['part']), 'definition' => ['name' => ['es' => $x['part']['title']]]],
            'context' => ['registration' => $x['registration'], 'extensions' => [self::SESSION => $x['session']], 'contextActivities' => ['category' => [['id' => 'https://w3id.org/xapi/cmi5/context/categories/cmi5']]]]];
        $row = self::check($x, json_decode((string) json_encode($s)))[1];
        if (is_array($row)) {
            DB::table('xapi_statements')->insertOrIgnore($row);
        }
    }

    /** @param array<string, mixed> $x @return array{0: int, 1: array<string, mixed>|string} la fila lista para guardar, o el motivo del rechazo */
    private static function check(array $x, mixed $object): array
    {
        $s = is_object($object) ? json_decode((string) json_encode($object), true) : null;
        if (! is_array($s) || ! is_array($s['actor'] ?? null) || ! is_array($s['verb'] ?? null) || ! is_array($s['object'] ?? null)) {
            return [400, 'Cada declaración necesita actor, verbo y objeto.'];
        }
        $a = $s['actor'];
        if (array_intersect(array_keys($a), ['name', 'mbox', 'mbox_sha1sum', 'openid', 'member']) || ($a['objectType'] ?? 'Agent') !== 'Agent' || str_contains((string) json_encode($a), '@')) {
            return [400, 'El actor solo se identifica con el código que dio el aula: sin nombre, correo ni documento.'];
        }
        if (($a['account'] ?? null) != RunLink::agent($x['actor'])['account']) {
            return [403, 'El actor no es la persona que abrió el contenido.'];
        }
        $c = $s['context'] ?? [];
        if (! is_array($c) || isset($c['instructor']) || isset($c['team'])) {
            return [400, 'El contexto no puede nombrar a otras personas.'];
        }
        if (isset($c['registration']) && (! is_string($c['registration']) || strcasecmp($c['registration'], $x['registration']) !== 0)) {
            return [400, 'La declaración es de otra matrícula.'];
        }
        $id = $s['id'] ?? (string) Str::uuid();
        if (! is_string($id) || ! Str::isUuid($id)) {
            return [400, 'El identificador de la declaración no es válido.'];
        }
        $verb = $s['verb']['id'] ?? null;
        if (! is_string($verb) || ! preg_match('#^https?://\S{1,500}$#', $verb)) {
            return [400, 'El verbo de la declaración no es válido.'];
        }
        $type = $s['object']['objectType'] ?? 'Activity';
        $oid = $s['object']['id'] ?? null;
        $ok = is_string($oid) && ($type === 'Activity' ? (bool) preg_match('/^[a-z][a-z0-9+.\-]*:\S{1,1000}$/i', $oid) : $type === 'StatementRef' && Str::isUuid($oid));
        if (! $ok || ($verb === self::VOIDED && $type !== 'StatementRef')) {
            return [400, 'El objeto de la declaración no es válido.'];
        }
        $r = $s['result'] ?? [];
        $score = is_array($r) ? ($r['score'] ?? []) : null;
        if (! is_array($score)) {
            return [400, 'El resultado de la declaración no es válido.'];
        }
        foreach (['scaled' => 1, 'raw' => 9999999, 'min' => 9999999, 'max' => 9999999] as $k => $max) {
            if (isset($score[$k]) && ((! is_int($score[$k]) && ! is_float($score[$k])) || abs($score[$k]) > $max)) {
                return [400, 'La nota de la declaración no es válida.'];
            }
        }
        $seconds = null;
        if ((isset($r['success']) && ! is_bool($r['success'])) || (isset($r['completion']) && ! is_bool($r['completion']))
            || (isset($r['duration']) && (! is_string($r['duration']) || ($seconds = Runtime::seconds($r['duration'])) === null))) {
            return [400, 'El resultado de la declaración no es válido.'];
        }
        try {
            $at = isset($s['timestamp']) ? new DateTimeImmutable((string) $s['timestamp']) : new DateTimeImmutable;
        } catch (Throwable) {
            return [400, 'La fecha de la declaración no es válida.'];
        }
        $object->id = $id;
        $object->timestamp ??= $at->format(DATE_ATOM);
        $raw = json_encode($object, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($raw === false || strlen($raw) > self::MAX_STATEMENT || str_contains($raw, '\u0000')) {
            return [400, 'La declaración es demasiado grande o trae caracteres no válidos.'];
        }

        return [200, ['company_id' => $x['p']->company_id, 'statement_uuid' => strtolower($id), 'enrollment_id' => $x['e']?->id, 'lesson_id' => $x['l']?->id, 'scorm_package_id' => $x['p']->id,
            'actor_account_name' => $x['actor'], 'verb_id' => $verb, 'verb_display' => self::lang($s['verb']['display'] ?? null), 'object_id' => $oid, 'object_name' => self::lang($s['object']['definition']['name'] ?? null),
            'result_score_scaled' => $score['scaled'] ?? null, 'result_score_raw' => $score['raw'] ?? null, 'result_success' => $r['success'] ?? null, 'result_completion' => $r['completion'] ?? null, 'result_duration_seconds' => $seconds,
            'context_registration' => $x['registration'], 'statement_timestamp' => $at->format(DATE_ATOM), 'voided_statement_uuid' => $verb === self::VOIDED ? strtolower($oid) : null, 'raw_statement' => $raw, 'created_by' => $x['user']]];
    }

    /** Qué cambia en el avance. Solo cuenta lo dicho de la actividad que se abrió, no de sus preguntas. @param array<string, mixed> $x @param array<string, mixed> $row @return array<string, mixed> */
    private static function effect(array $x, array $row, object $r): array
    {
        if ($row['object_id'] !== RunLink::activity($x['p'], $x['part'])) {
            return [];
        }
        $s = json_decode($row['raw_statement'], true);
        $verb = str_starts_with($row['verb_id'], self::VERBS) ? substr($row['verb_id'], strlen(self::VERBS)) : '';
        $set = [];
        if ($verb === 'completed' || $row['result_completion'] === true) {
            $set['completion_status'] = 'completed';
        } elseif ($r->completion_status === null) {
            $set['completion_status'] = 'incomplete';
        }
        $passed = match ($verb) {
            'passed' => true, 'failed' => false, 'completed' => $row['result_success'], default => null,
        };
        if ($passed !== null) {
            $min = $x['part']['mastery'] ?? null;
            if ($min !== null && $row['result_score_scaled'] !== null) {
                $passed = $row['result_score_scaled'] >= $min;
            }
            if ($passed || $r->success_status !== 'passed') {   // lo aprobado no se pierde con otro intento dentro del paquete
                $set['success_status'] = $passed ? 'passed' : 'failed';
                $score = $s['result']['score'] ?? [];
                $set += ['score_scaled' => $score['scaled'] ?? null, 'score_raw' => $score['raw'] ?? null, 'score_min' => $score['min'] ?? null, 'score_max' => $score['max'] ?? null];
            }
        }
        $progress = $s['result']['extensions']['https://w3id.org/xapi/cmi5/result/extensions/progress'] ?? null;
        if (is_numeric($progress) && $progress >= 0 && $progress <= 100) {
            $set['progress_measure'] = round($progress / 100, 4);
        }
        if ($row['result_duration_seconds'] !== null && in_array($verb, ['terminated', 'completed', 'exited', 'suspended'], true)) {
            $set['declared_session_time_seconds'] = max((int) $r->declared_session_time_seconds, $row['result_duration_seconds']);
        }

        return $set;
    }

    /**
     * Documentos de estado del paquete: dónde quedó y sus datos de pausa. Se guardan en la fila de seguimiento, con el mismo tope que SCORM.
     *
     * @param  array<string, mixed>  $x
     * @param  array<string, mixed>  $q  parámetros de la dirección
     * @return array{0: int, 1: string, 2: string} código, tipo y contenido
     */
    public static function state(array $x, string $method, array $q, string $body, string $type): array
    {
        $activity = is_string($q['activityId'] ?? null) ? $q['activityId'] : '';
        $agent = json_decode(is_string($q['agent'] ?? null) ? $q['agent'] : '', true);
        if ($activity === '' || ! is_array($agent)) {
            return [400, 'text/plain', 'Faltan datos de la actividad o del actor.'];
        }
        if (($agent['account'] ?? null) != RunLink::agent($x['actor'])['account']) {
            return [403, 'text/plain', 'El actor no es la persona que abrió el contenido.'];
        }
        $id = is_string($q['stateId'] ?? null) ? mb_substr($q['stateId'], 0, 200) : '';
        $root = $activity === RunLink::activity($x['p'], $x['part']);
        if ($id === 'LMS.LaunchData' && $x['p']->standard === 'cmi5') {
            return $method === 'GET' ? [200, 'application/json', self::launchData($x)] : [403, 'text/plain', 'Ese dato lo fija el aula.'];
        }
        $docs = json_decode($x['r']->suspend_data ?? '{}', true) ?: [];
        $prefix = $root ? '' : md5($activity).'|';
        $key = $prefix.$id;
        if ($method === 'GET') {
            if ($id === '') {
                $ids = array_filter(array_keys($docs), fn ($k) => $root ? ! preg_match('/^[a-f0-9]{32}\|/', (string) $k) : str_starts_with((string) $k, $prefix));

                return [200, 'application/json', (string) json_encode(array_values(array_map(fn ($k) => substr((string) $k, strlen($prefix)), $ids)))];
            }

            return isset($docs[$key]) ? [200, $docs[$key]['t'], $docs[$key]['b']] : [404, 'text/plain', ''];
        }
        if ($method === 'DELETE') {
            $docs = $id === '' ? array_filter($docs, fn ($k) => $root ? (bool) preg_match('/^[a-f0-9]{32}\|/', (string) $k) : ! str_starts_with((string) $k, $prefix), ARRAY_FILTER_USE_KEY) : array_diff_key($docs, [$key => 1]);
        } elseif ($id === '' || ! mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
            return [400, 'text/plain', 'El dato no se puede guardar.'];
        } else {
            $new = json_decode($body);
            $old = json_decode($docs[$key]['b'] ?? '');
            if ($method === 'POST' && isset($docs[$key])) {
                if (! is_object($new) || ! is_object($old)) {
                    return [400, 'text/plain', 'Solo se pueden sumar datos a un documento JSON.'];
                }
                $body = (string) json_encode((object) array_merge((array) $old, (array) $new), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $docs[$key] = ['t' => preg_match('#^[\w.+\-]+/[\w.+\-]+(;\s*charset=[\w\-]+)?$#i', $type) ? $type : 'application/json', 'b' => $body];
        }
        $json = $docs ? (string) json_encode($docs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        if (mb_strlen((string) $json) > Runtime::SUSPEND_MAX) {
            return [413, 'text/plain', 'Los datos de pausa del contenido son demasiado grandes.'];
        }
        if ($x['e'] !== null) {
            Runtime::settle($x['e'], $x['l'], $x['p'], $x['r'], ['suspend_data' => $json], (string) $x['user']);
        }

        return [204, 'text/plain', ''];
    }

    /** cmi5: lo que la parte lee al abrirse. @param array<string, mixed> $x */
    private static function launchData(array $x): string
    {
        $part = $x['part'];

        return (string) json_encode(array_filter(['contextTemplate' => ['contextActivities' => ['grouping' => [['objectType' => 'Activity', 'id' => $part['activity'] ?? $part['id']]]], 'extensions' => [self::SESSION => $x['session']]],
            'launchMode' => 'Normal', 'launchMethod' => $part['method'] ?? 'AnyWindow', 'launchParameters' => $part['params'] ?? null, 'masteryScore' => $part['mastery'] ?? null, 'moveOn' => $part['move_on'] ?? 'NotApplicable'],
            fn ($v) => $v !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Texto legible: en español si lo trae. */
    private static function lang(mixed $map): ?string
    {
        if (! is_array($map) || ! $map) {
            return null;
        }
        $es = array_filter($map, fn ($k) => str_starts_with(strtolower((string) $k), 'es'), ARRAY_FILTER_USE_KEY);
        $v = reset($es) ?: reset($map);

        return is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, 300) : null;
    }

    /** Lo que hace distinta a una declaración: la fecha la puede poner el aula. @return array<string, mixed> */
    private static function core(string $raw): array
    {
        return array_diff_key(json_decode($raw, true) ?: [], ['timestamp' => 1, 'stored' => 1, 'authority' => 1, 'version' => 1]);
    }
}
