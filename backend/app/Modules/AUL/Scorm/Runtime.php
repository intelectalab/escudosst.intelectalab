<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Contracts\FileStorage;
use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\SetTenantContext;
use App\Core\Support\LegalParams;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\AUL\Grading;
use App\Modules\AUL\Progress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ejecución de un paquete dentro del curso (RN-AUL-45 a 50): abrir por parte (SCO) e intento, retomar donde quedó, guardar lo que
 * el paquete declara y dar por hecha la lección según su «qué la completa». Lo que declara el paquete es de un tercero: su tiempo no
 * acredita horas. Si trae su propia evaluación, su nota entra al curso como un intento externo, en la escala del curso y con la nota
 * mínima del curso (RN-AUL-67); la nota de dominio del paquete es de referencia.
 */
final class Runtime
{
    public const SUSPEND_MAX = 64000;

    /** Motivos por los que no se guarda un envío, como los ve el personal (scorm_tracking.rejected_reasons). */
    public const REASONS = ['expired' => 'Permiso vencido: pasó mucho tiempo sin guardar', 'closed' => 'Matrícula anulada, vencida o sin acceso', 'replaced' => 'El intento ya se reemplazó por otro',
        'locked' => 'La lección estaba bloqueada', 'invalid' => 'Datos que no corresponden al estándar'];

    /** Partes del paquete en su orden. @return list<array{id: string, title: string, href: string}> */
    public static function scos(object $p): array
    {
        $r = json_decode($p->validation_report ?? '{}', true) ?: [];
        if (empty($r['scos'])) {
            // Paquetes subidos antes de que la biblioteca guardara sus partes: se leen una vez del .zip.
            $f = DB::selectOne('select bucket, object_key from files where id = ? and deleted_at is null', [$p->package_file_id]);
            $path = $f ? app(FileStorage::class)->localPath($f->bucket, $f->object_key) : null;
            $r['scos'] = $path ? PackageReader::read($path)['scos'] : [];
            $r['scos'] = $r['scos'] ?: [['id' => 'default', 'title' => $p->title, 'href' => $p->entry_href]];
            DB::update('update scorm_packages set validation_report = ?::jsonb where id = ?', [json_encode($r, JSON_UNESCAPED_UNICODE), $p->id]);
        }

        return $r['scos'];
    }

    /** Dirección del marco del paquete para la página de la aplicación que lo pide. */
    public static function contentUrl(object $p, string $origin): string
    {
        $base = ContentDomain::origin() ?? throw new ApiProblem(409, 'scorm_domain_missing', 'Todavía no se puede abrir', 'EscudoSST aún no tiene configurado el dominio donde se abren los paquetes.');
        $app = ContentDomain::allowedAppOrigin($origin) ?? throw new ApiProblem(422, 'validation_failed', 'Página no reconocida', 'El contenido solo se abre desde la página del aula.');

        return $base.'/api/v1/public/scorm/'.RunToken::make('content', ['c' => $p->company_id, 'p' => $p->id, 'o' => $app], RunToken::CONTENT_SECONDS).'/_run.html';
    }

    /** Partes con su estado en el intento vigente, para la pantalla del participante. */
    public static function overview(object $e, object $l): array
    {
        $rows = self::current($e->id, $l->id);
        $p = self::package($l, $rows);

        return ['parts' => array_map(fn ($s) => ['id' => $s['id'], 'title' => $s['title'], 'status' => self::state($p, $rows[$s['id']] ?? null)], self::scos($p)),
            'attempt' => $rows ? (int) reset($rows)->attempt_number : 0, 'can_open' => ContentDomain::configured(),
            'can_restart' => self::failing($l, $p, $rows), 'missing' => self::missing($e, $l, $rows), 'score' => self::grade($l, $p, $rows), 'passing' => self::counts($l) ? self::passing($l) : null];
    }

    public static function launch(object $e, object $l, string $origin, ?string $sco, bool $restart): array
    {
        return DB::transaction(function () use ($e, $l, $origin, $sco, $restart) {
            DB::selectOne('select id from course_enrollments where id = ? for update', [$e->id]);
            $rows = self::current($e->id, $l->id);
            $attempt = $rows ? (int) reset($rows)->attempt_number : 1;
            $p = self::package($l, $rows);
            if ($restart) {
                if (! self::failing($l, $p, $rows)) {
                    throw new ApiProblem(409, 'conflict', 'No hace falta', 'Puedes continuar donde te quedaste.');
                }
                $attempt++;
                $rows = [];
                $p = self::package($l, []);   // un intento nuevo usa la versión vigente del paquete
            }
            $scos = self::scos($p);
            $part = $sco === null ? null : (array_values(array_filter($scos, fn ($s) => $s['id'] === $sco))[0] ?? throw ApiProblem::notFound('Esa parte no existe en el paquete.'));
            $part ??= array_values(array_filter($scos, fn ($s) => ! in_array(self::state($p, $rows[$s['id']] ?? null), ['done', 'failed'], true)))[0] ?? $scos[0];
            $url = self::contentUrl($p, $origin);
            $r = $rows[$part['id']] ?? null;
            if ($r) {
                // El tiempo declarado de la sesión anterior pasa al total. Si el paquete quedó en pausa, retoma; si no, empieza sin sus datos de pausa.
                $resume = $r->exit_mode === null || in_array($r->exit_mode, ['suspend', 'logout'], true) || $r->suspend_data !== null || $r->location !== null;
                $r = DB::selectOne('update scorm_tracking set entry_mode = ?, declared_total_time_seconds = declared_total_time_seconds + declared_session_time_seconds, declared_session_time_seconds = 0, exit_mode = null, updated_by = ? where id = ? returning *',
                    [$resume ? 'resume' : 'ab_initio', ForumAccess::me(), $r->id]);
            } else {
                $r = DB::selectOne('insert into scorm_tracking (company_id, enrollment_id, lesson_id, scorm_package_id, sco_identifier, attempt_number, created_by, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?) returning *',
                    [$e->company_id, $e->id, $l->id, $p->id, $part['id'], $attempt, ForumAccess::me(), ForumAccess::me()]);
            }

            $session = (string) Str::uuid();
            $href = RunLink::href($p, $part, $url, $e, $l, $r, ForumAccess::me(), $session);
            if ($p->standard === 'cmi5') {
                Xapi::own(['p' => $p, 'part' => $part, 'e' => $e, 'l' => $l, 'r' => $r, 'actor' => RunLink::actor($e), 'registration' => RunLink::registration($e->id, $l->id, $attempt), 'session' => $session, 'user' => ForumAccess::me()],
                    'http://adlnet.gov/expapi/verbs/launched', 'launched');
            }

            return ['url' => $url, 'href' => $href, 'title' => $part['title'], 'standard' => $p->standard, 'part' => $part['id'], 'attempt' => $attempt,
                'cmi' => self::cmi($p, $r), 'run_token' => self::token($e, $l, $r)];
        });
    }

    /** RN-AUL-49: guarda si el permiso sigue vigente, la matrícula activa y la lección abierta; lo rechazado se cuenta y no cambia nada. */
    public static function commit(object $e, object $l, string $token, array $cmi, bool $finish, ?string $blocked): array
    {
        $t = RunToken::read('run', $token, true);
        $row = $t && ($t['e'] ?? '') === $e->id && ($t['l'] ?? '') === $l->id ? DB::selectOne('select * from scorm_tracking where id = ? and enrollment_id = ? and lesson_id = ? and deleted_at is null', [$t['r'] ?? null, $e->id, $l->id]) : null;
        if (! $row) {
            throw new ApiProblem(409, 'scorm_rejected', 'No se guardó', 'El permiso para guardar no es de esta lección. Cierra el contenido y vuelve a abrirlo.');
        }
        $p = DB::selectOne('select * from scorm_packages where id = ?', [$row->scorm_package_id]);
        $why = match (true) {
            (int) ($t['x'] ?? 0) <= time() => ['expired', 'Pasó mucho tiempo desde el último guardado. Vuelve a abrir el contenido para continuar.'],
            $blocked !== null => ['locked', $blocked],
            in_array($p->standard, ['cmi5', 'xapi'], true) => ['invalid', 'Este contenido guarda su avance por su cuenta.'],
            (int) $row->attempt_number < (int) DB::selectOne('select max(attempt_number) as n from scorm_tracking where enrollment_id = ? and lesson_id = ? and deleted_at is null', [$e->id, $l->id])->n => ['replaced', 'Este intento ya se reemplazó por uno nuevo. Vuelve a abrir el contenido.'],
            default => null,
        };
        $set = $why === null ? self::parse($p, $row, $cmi, $finish) : null;
        if ($set === null) {
            // La petición termina en error y se deshace: la cuenta de rechazos se guarda aparte.
            SetTenantContext::afterRequest(fn () => self::reject($row->id, $why[0] ?? 'invalid'));
            throw new ApiProblem(409, 'scorm_rejected', 'No se guardó', $why[1] ?? 'El contenido envió datos que no corresponden a su estándar.');
        }
        ['row' => $row, 'done' => $done, 'missing' => $missing] = self::settle($e, $l, $p, $row, $set, ForumAccess::me());

        return ['part' => $row->sco_identifier, 'status' => self::state($p, $row), 'lesson_done' => $done, 'missing' => $done ? null : $missing, 'run_token' => self::token($e, $l, $row)];
    }

    /** Cuenta un envío que no se guardó, con su motivo. */
    public static function reject(string $id, string $reason): void
    {
        DB::update('update scorm_tracking set commits_count = commits_count + 1, rejected_commits_count = rejected_commits_count + 1,
            rejected_reasons = rejected_reasons || jsonb_build_object(?::text, coalesce((rejected_reasons->>?::text)::int, 0) + 1) where id = ?', [$reason, $reason, $id]);
    }

    /**
     * Guarda lo que declaró el paquete y, si con eso cumple, da por hecha la lección. Lo usan los dos caminos: la página del aula y el dominio aislado.
     *
     * @param  array<string, mixed>  $set
     * @return array{row: object, done: bool, missing: ?string}
     */
    public static function settle(object $e, object $l, object $p, object $row, array $set, string $me): array
    {
        DB::table('scorm_tracking')->where('id', $row->id)->update($set + ['commits_count' => (int) $row->commits_count + 1, 'last_commit_at' => now(), 'updated_by' => $me]);
        $row = DB::selectOne('select * from scorm_tracking where id = ?', [$row->id]);
        if ($row->completed_at === null && self::state($p, $row) === 'done') {
            $row->completed_at = DB::selectOne('update scorm_tracking set completed_at = now() where id = ? returning completed_at', [$row->id])->completed_at;
        }
        $rows = self::current($e->id, $l->id);
        $missing = self::missing($e, $l, $rows);
        $done = ! empty((json_decode($e->lesson_progress ?? '{}', true) ?: [])[$l->id]['done']);
        $source = $l->scorm_completion_source ?? 'both';
        $score = self::record($e, $l, $p, $rows, $me);
        if (! $done && $missing === null && $source !== 'activity_time') {
            Progress::mark($e, $l->id, ['done' => true, 'at' => now()->toIso8601String()] + $score);
            $done = true;
        } elseif ($score) {
            Progress::mark($e, $l->id, $score);
        }

        return ['row' => $row, 'done' => $done, 'missing' => $missing];
    }

    /** ¿La nota del paquete cuenta para el curso? Se elige en la lección; si no se dijo nada, cuenta. */
    public static function counts(object $l): bool
    {
        return (bool) ((json_decode($l->exam_config ?? '{}', true) ?: [])['counts'] ?? true);
    }

    private static function passing(object $l): float
    {
        $min = DB::selectOne('select passing_score from courses where id = ?', [$l->course_id])?->passing_score;

        return Grading::passingPct(null, $min === null ? null : (float) $min, Grading::scaleOf($l->course_id));
    }

    /** Nota que declara una parte, en porcentaje; null si no trae una nota que se pueda convertir. */
    public static function pct(object $r): ?float
    {
        if ($r->score_scaled !== null) {
            return round(max(0, (float) $r->score_scaled * 100), 2);
        }
        if ($r->score_raw === null) {
            return null;
        }
        $raw = (float) $r->score_raw;
        if ($r->score_max !== null) {
            $min = (float) ($r->score_min ?? 0);

            return (float) $r->score_max > $min ? round(max(0, min(100, ($raw - $min) * 100 / ((float) $r->score_max - $min))), 2) : null;
        }

        return $raw >= 0 && $raw <= 100 ? round($raw, 2) : null;   // sin máximo declarado, el estándar la da de 0 a 100
    }

    /** Nota del intento: el promedio de las partes que declaran una, cuando todas terminaron. @param array<string, object> $rows */
    public static function grade(object $l, object $p, array $rows): ?float
    {
        if (! self::counts($l)) {
            return null;
        }
        $all = [];
        foreach (self::scos($p) as $s) {
            $r = $rows[$s['id']] ?? null;
            $state = self::state($p, $r);
            $pct = $r ? self::pct($r) : null;
            if (! in_array($state, ['done', 'failed'], true) || ($state === 'failed' && $pct === null)) {
                return null;
            }
            if ($pct !== null) {
                $all[] = $pct;
            }
        }

        return $all ? round(array_sum($all) / count($all), 2) : null;
    }

    /** ¿Este intento ya no puede dar por hecha la lección? Con nota manda la mínima del curso; sin nota, lo que diga el paquete. @param array<string, object> $rows */
    private static function failing(object $l, object $p, array $rows): bool
    {
        if (($pct = self::grade($l, $p, $rows)) !== null) {
            return $pct < self::passing($l);
        }
        $counts = self::counts($l);

        return (bool) array_filter($rows, fn ($r) => self::state($p, $r) === 'failed' && (! $counts || self::pct($r) === null));
    }

    /**
     * RN-AUL-67: guarda la nota del paquete como intento externo del curso. Lo ya aprobado no baja si se vuelve a abrir el contenido.
     *
     * @param  array<string, object>  $rows
     * @return array<string, mixed> lo que cambia en el avance de la lección; vacío si no hay nada que anotar
     */
    private static function record(object $e, object $l, object $p, array $rows, string $me): array
    {
        $pct = self::grade($l, $p, $rows);
        $first = reset($rows);
        if ($pct === null || $first === false) {
            return [];
        }
        $ok = $pct >= self::passing($l);
        $saved = DB::selectOne("insert into quiz_attempts (company_id, enrollment_id, lesson_id, source, external_attempt_id, attempt_number, started_at, submitted_at, score, max_score, grade_label, passed, graded_at, status, created_by, updated_by)
             values (?, ?, ?, 'external', ?, ?, ?, now(), ?, 100, ?, ?, now(), 'graded', ?, ?)
             on conflict (company_id, enrollment_id, lesson_id, attempt_number) where deleted_at is null
             do update set score = excluded.score, grade_label = excluded.grade_label, passed = excluded.passed, submitted_at = now(), graded_at = now(), updated_by = excluded.updated_by
              where quiz_attempts.source = 'external' and quiz_attempts.score is distinct from excluded.score and (not coalesce(quiz_attempts.passed, false) or excluded.score > quiz_attempts.score) returning id",
            [$e->company_id, $e->id, $l->id, $first->id, (int) $first->attempt_number, $first->created_at, $pct, Grading::label($pct, Grading::scaleOf($l->course_id)), $ok ? 'true' : 'false', $me, $me]);
        $now = DB::selectOne('select status, lesson_progress from course_enrollments where id = ?', [$e->id]);
        $best = (json_decode($now->lesson_progress ?? '{}', true) ?: [])[$l->id]['score'] ?? null;
        if (! $saved || $now->status === 'completed') {
            return [];   // un curso completado conserva la nota con que se cerró
        }

        return $ok ? ($best === null || $pct > (float) $best ? ['score' => $pct, 'passed' => true] : []) : ['last_score' => $pct];
    }

    /** Fila sin avance, para probar un paquete. */
    public static function blank(): object
    {
        return (object) ['enrollment_id' => 'prueba', 'entry_mode' => 'ab_initio', 'declared_total_time_seconds' => 0, 'lesson_status' => null, 'completion_status' => null, 'success_status' => null, 'location' => null, 'suspend_data' => null,
            'score_raw' => null, 'score_min' => null, 'score_max' => null, 'score_scaled' => null, 'progress_measure' => null, 'objectives' => null, 'interactions' => null];
    }

    /** El personal pide empezar de nuevo: queda abierto un intento vacío con la versión vigente del paquete y la lección vuelve a estar pendiente. */
    public static function restart(object $e, object $l): int
    {
        $rows = self::current($e->id, $l->id);
        if (! $rows) {
            throw new ApiProblem(409, 'conflict', 'Sin intentos', 'El participante todavía no abrió este contenido.');
        }
        $attempt = (int) reset($rows)->attempt_number + 1;
        $p = self::package($l, []);
        DB::insert('insert into scorm_tracking (company_id, enrollment_id, lesson_id, scorm_package_id, sco_identifier, attempt_number, created_by, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?)',
            [$e->company_id, $e->id, $l->id, $p->id, self::scos($p)[0]['id'], $attempt, ForumAccess::me(), ForumAccess::me()]);
        Progress::mark($e, $l->id, ['done' => false, 'passed' => false, 'score' => null]);

        return $attempt;
    }

    /** Qué falta para dar por hecha la lección; null si ya cumple. @param array<string, object> $rows */
    public static function missing(object $e, object $l, ?array $rows = null): ?string
    {
        $rows ??= self::current($e->id, $l->id);
        $source = $l->scorm_completion_source ?? 'both';
        $p = self::package($l, $rows);
        if (($pct = self::grade($l, $p, $rows)) !== null && $pct < ($min = self::passing($l))) {
            return 'Tu nota fue '.Grading::label($pct, null).' y el curso pide '.Grading::label($min, null).'. Empieza un intento nuevo.';
        }
        if ($source !== 'activity_time') {
            $states = array_map(fn ($s) => self::state($p, $rows[$s['id']] ?? null), self::scos($p));
            if (self::failing($l, $p, $rows)) {
                return 'El contenido quedó desaprobado. Empieza un intento nuevo.';
            }
            // Una parte desaprobada por el paquete, pero con nota, terminó: la nota del curso se decide con todas.
            $left = count(array_filter($states, fn ($s) => ! in_array($s, ['done', 'failed'], true)));
            if ($left) {
                return count($states) > 1 ? 'Termina las partes del contenido: '.($left === 1 ? 'falta 1' : "faltan {$left}").' de '.count($states).'.' : 'Termina el contenido hasta el final.';
            }
        }
        if ($source !== 'package') {
            $min = (int) LegalParams::number('aul_min_active_seconds', 30);
            $active = (int) DB::selectOne('select coalesce(sum(active_seconds), 0) as n from learning_activity_sessions where enrollment_id = ? and lesson_id = ? and deleted_at is null and not is_flagged', [$e->id, $l->id])->n;
            if ($active < $min) {
                return 'Revisa el contenido un poco más: faltan '.($min - $active).' segundos de permanencia.';
            }
        }

        return null;
    }

    /** pending | started | done | failed */
    public static function state(object $p, ?object $r): string
    {
        if (! $r) {
            return 'pending';
        }
        if ($p->standard === 'cmi5') {
            // Qué la da por cumplida lo dice cada parte en su manifiesto (moveOn).
            $done = $r->completion_status === 'completed';
            $passed = $r->success_status === 'passed';
            $move = RunLink::part($p, $r->sco_identifier)['move_on'] ?? 'NotApplicable';

            return match (true) {
                $move === 'NotApplicable', $move === 'Completed' && $done, $move === 'Passed' && $passed, $move === 'CompletedAndPassed' && $done && $passed, $move === 'CompletedOrPassed' && ($done || $passed) => 'done',
                $r->success_status === 'failed' && $move !== 'Completed' => 'failed',
                default => 'started',
            };
        }
        if (self::old($p)) {
            return match ($r->lesson_status) {
                'passed', 'completed' => 'done', 'failed' => 'failed', default => 'started',
            };
        }

        return match (true) {
            $r->success_status === 'failed' => 'failed',
            $r->completion_status === 'completed' || ($r->success_status === 'passed' && $r->completion_status !== 'incomplete') => 'done',
            default => 'started',
        };
    }

    /** AICC usa los mismos datos que SCORM 1.2. */
    private static function old(object $p): bool
    {
        return in_array($p->standard, ['scorm_12', 'aicc'], true);
    }

    /** Filas del intento vigente, por parte. @return array<string, object> */
    private static function current(string $enrollment, string $lesson): array
    {
        $out = [];
        foreach (DB::select('select * from scorm_tracking t where enrollment_id = ? and lesson_id = ? and deleted_at is null
                and attempt_number = (select max(attempt_number) from scorm_tracking x where x.enrollment_id = t.enrollment_id and x.lesson_id = t.lesson_id and x.deleted_at is null) order by created_at', [$enrollment, $lesson]) as $r) {
            $out[$r->sco_identifier] = $r;
        }

        return $out;
    }

    /** RN-AUL-50: el intento en curso termina con la versión del paquete con que empezó. @param array<string, object> $rows */
    private static function package(object $l, array $rows): object
    {
        $id = $rows ? reset($rows)->scorm_package_id : $l->scorm_package_id;

        return DB::selectOne('select * from scorm_packages where id = ? and deleted_at is null', [$id]) ?? throw ApiProblem::notFound('El paquete ya no está disponible.');
    }

    private static function token(object $e, object $l, object $r): string
    {
        $min = max(10, min(1440, (int) LegalParams::number('aul.scorm_commit_token_ttl_minutes', 120)));

        return RunToken::make('run', ['e' => $e->id, 'l' => $l->id, 'r' => $r->id], $min * 60);
    }

    /** Lo que el paquete puede leer al abrirse. No lleva el nombre ni el documento de la persona: el contenido es de un tercero. */
    public static function cmi(object $p, object $r): array
    {
        $who = substr(hash_hmac('sha256', 'scorm|'.$r->enrollment_id, (string) config('app.key')), 0, 16);
        $num = fn ($v) => $v === null ? null : (string) (0 + $v);
        $total = (int) $r->declared_total_time_seconds;
        $hms = sprintf('%04d:%02d:%02d', intdiv($total, 3600), intdiv($total, 60) % 60, $total % 60);
        $entry = $r->entry_mode === 'resume' ? 'resume' : 'ab-initio';
        if (in_array($p->standard, ['cmi5', 'xapi'], true)) {
            return [];   // no usan la API de SCORM
        }
        if (self::old($p)) {
            $out = ['cmi.core.student_id' => $who, 'cmi.core.student_name' => 'Participante', 'cmi.core.credit' => 'credit', 'cmi.core.lesson_mode' => 'normal', 'cmi.core.entry' => $entry,
                'cmi.core.lesson_status' => str_replace('_', ' ', $r->lesson_status ?? 'not_attempted'), 'cmi.core.lesson_location' => $r->location ?? '', 'cmi.core.total_time' => $hms, 'cmi.suspend_data' => $r->suspend_data ?? '', 'cmi.launch_data' => '', 'cmi.comments' => '', 'cmi.comments_from_lms' => '',
                'cmi.core.score.raw' => $num($r->score_raw) ?? '', 'cmi.core.score.min' => $num($r->score_min) ?? '', 'cmi.core.score.max' => $num($r->score_max) ?? '',
                'cmi.student_data.mastery_score' => $num($p->mastery_score) ?? '', 'cmi.student_data.max_time_allowed' => '', 'cmi.student_data.time_limit_action' => ''];
        } else {
            $out = array_filter(['cmi.learner_id' => $who, 'cmi.learner_name' => 'Participante', 'cmi.credit' => 'credit', 'cmi.mode' => 'normal', 'cmi.entry' => $entry,
                'cmi.completion_status' => str_replace('_', ' ', $r->completion_status ?? 'unknown'), 'cmi.success_status' => $r->success_status ?? 'unknown', 'cmi.location' => $r->location, 'cmi.suspend_data' => $r->suspend_data,
                'cmi.total_time' => 'PT'.$total.'S', 'cmi.score.raw' => $num($r->score_raw), 'cmi.score.min' => $num($r->score_min), 'cmi.score.max' => $num($r->score_max), 'cmi.score.scaled' => $num($r->score_scaled), 'cmi.progress_measure' => $num($r->progress_measure),
                'cmi.scaled_passing_score' => $p->mastery_score === null ? null : (string) ((float) $p->mastery_score / 100)], fn ($v) => $v !== null);
        }
        foreach (['objectives', 'interactions'] as $k) {
            foreach (json_decode($r->{$k} ?? '[]', true) ?: [] as $i => $o) {
                foreach ($o as $field => $v) {
                    $out["cmi.{$k}.{$i}.{$field}"] = (string) $v;
                }
            }
        }

        return $out;
    }

    /** Pasa lo que envió el paquete a columnas; null si es incoherente. @param array<string, mixed> $c @return ?array<string, mixed> */
    public static function parse(object $p, object $row, array $c, bool $finish): ?array
    {
        $old = self::old($p);
        $pre = $old ? 'cmi.core.' : 'cmi.';
        $enum = fn (string $k, array $ok) => ($v = str_replace(['time-out', ' '], ['time_out', '_'], trim((string) ($c[$k] ?? '')))) === '' ? null : (in_array($v, $ok, true) ? $v : false);
        $num = function (string $k, float $min, float $max) use ($c) {
            $v = trim((string) ($c[$k] ?? ''));

            return $v === '' ? null : (is_numeric($v) && (float) $v >= $min && (float) $v <= $max ? (float) $v : false);
        };
        $set = ['score_raw' => $num($pre.'score.raw', -9999999, 9999999), 'score_min' => $num($pre.'score.min', -9999999, 9999999), 'score_max' => $num($pre.'score.max', -9999999, 9999999),
            'location' => mb_substr((string) ($c[$old ? 'cmi.core.lesson_location' : 'cmi.location'] ?? ''), 0, 1000) ?: null, 'suspend_data' => (string) ($c['cmi.suspend_data'] ?? '') ?: null,
            'exit_mode' => $enum($pre.'exit', ['time_out', 'suspend', 'logout', 'normal'])];
        if ($old) {
            $set['lesson_status'] = $enum('cmi.core.lesson_status', ['passed', 'completed', 'failed', 'incomplete', 'browsed', 'not_attempted']);
            if (($finish || $p->standard === 'aicc') && $set['lesson_status'] !== false) {
                // Reglas de cierre del estándar 1.2: sin estado, queda completado; con nota de dominio y puntaje, manda la nota.
                $status = $finish && in_array($set['lesson_status'], [null, 'not_attempted'], true) ? 'completed' : $set['lesson_status'];
                $set['lesson_status'] = $p->mastery_score !== null && is_float($set['score_raw']) && in_array($status, ['passed', 'completed', 'failed'], true)
                    ? ($set['score_raw'] >= (float) $p->mastery_score ? 'passed' : 'failed') : $status;
            }
        } else {
            $set += ['completion_status' => $enum('cmi.completion_status', ['completed', 'incomplete', 'not_attempted', 'unknown']), 'success_status' => $enum('cmi.success_status', ['passed', 'failed', 'unknown']),
                'score_scaled' => $num('cmi.score.scaled', -1, 1), 'progress_measure' => $num('cmi.progress_measure', 0, 1)];
            if ($p->mastery_score !== null && is_float($set['score_scaled'])) {
                $set['success_status'] = $set['score_scaled'] >= (float) $p->mastery_score / 100 ? 'passed' : 'failed';
            }
        }
        if (in_array(false, $set, true) || strlen((string) $set['suspend_data']) > 4 * self::SUSPEND_MAX || mb_strlen((string) $set['suspend_data']) > self::SUSPEND_MAX) {
            return null;
        }
        $time = (string) ($c[$old ? 'cmi.core.session_time' : 'cmi.session_time'] ?? '');
        if ($time !== '') {
            $s = self::seconds($time);
            if ($s === null) {
                return null;
            }
            $set['declared_session_time_seconds'] = $s;
        }
        foreach (['objectives' => 50, 'interactions' => 250] as $k => $max) {
            $list = [];
            foreach ($c as $key => $v) {
                if (preg_match('/^cmi\.'.$k.'\.(\d{1,4})\.([a-z0-9_.]{1,80})$/', (string) $key, $m) && (int) $m[1] < $max && is_scalar($v)) {
                    $list[(int) $m[1]][$m[2]] = mb_substr((string) $v, 0, 1000);
                }
            }
            if ($list) {
                ksort($list);
                $set[$k] = json_encode($list, JSON_UNESCAPED_UNICODE);
            }
        }

        return $set;
    }

    /** «0001:30:05.5» (1.2) o «PT1H30M5S» (2004) en segundos. */
    public static function seconds(string $v): ?int
    {
        if (preg_match('/^(\d{1,4}):(\d{1,2}):(\d{1,2})(\.\d+)?$/', $v, $m)) {
            return (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
        }
        if (preg_match('/^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)(?:\.\d+)?S)?)?$/', $v, $m) && strlen($v) > 2) {
            return min(2147483647, (int) ($m[1] ?? 0) * 31536000 + (int) ($m[2] ?? 0) * 2592000 + (int) ($m[3] ?? 0) * 86400 + (int) ($m[4] ?? 0) * 3600 + (int) ($m[5] ?? 0) * 60 + (int) ($m[6] ?? 0));
        }

        return null;
    }
}
