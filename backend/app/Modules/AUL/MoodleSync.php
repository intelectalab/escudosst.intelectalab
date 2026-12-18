<?php

namespace App\Modules\AUL;

use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Envío de matrículas y lectura de notas y finalizaciones con el Moodle de la empresa (M-AUL SCR-AUL-19, RN-AUL-22/23).
 * Lo usan el botón de cada curso (MoodleController, con la persona que lo pide) y la sincronización automática
 * (escudo:moodle-sync, cada hora, historia AUL-15): en cada empresa con la conexión activa, por cada curso enlazado, envía
 * las matrículas nuevas si «Enviar matrículas» está activo y trae notas y finalizaciones si «Traer notas» está activo.
 * La conexión en «error» (tras lms_sync_failure_threshold fallas seguidas) o desactivada no se sincroniza sola: vuelve a
 * hacerlo cuando alguien la prueba o la guarda de nuevo. Las mismas reglas de idempotencia en los dos casos: una matrícula
 * ya enviada no se reenvía y una finalización ya registrada no repite certificado ni asistencia.
 */
final class MoodleSync
{
    public function __construct(private AccountsService $accounts) {}

    /** Sincronización automática de todas las empresas. @return array{companies: int, courses: int, errors: int} */
    public function run(): array
    {
        $companies = DB::connection('platform')->select(
            "select c.id from companies c join subscriptions s on s.company_id = c.id
              where c.deleted_at is null and c.status = 'active' and s.deleted_at is null and s.status in ('trialing','active','past_due','grace')"
        );
        $out = ['companies' => 0, 'courses' => 0, 'errors' => 0];
        foreach ($companies as $c) {
            try {
                $r = $this->accounts->withCompany($c->id, fn () => $this->forCompany($c->id));
                if ($r['courses'] > 0) {
                    $out['companies']++;
                    $out['courses'] += $r['courses'];
                    $out['errors'] += $r['errors'];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** Dentro del contexto de la empresa. @return array{courses: int, errors: int} */
    public function forCompany(string $company): array
    {
        $done = ['courses' => 0, 'errors' => 0];
        $on = DB::selectOne("select 1 as ok from feature_flags where module_code = 'AUL' and mode = 'enabled' and deleted_at is null");
        $c = self::connection();
        if (! $on || ! $c || in_array($c->status, ['disabled', 'error'], true) || (! $c->sync_enrollments && ! $c->sync_grades)) {
            return $done;
        }
        $courses = DB::select("select id, code, title, external_course_id, lms_connection_id from courses
                                where deleted_at is null and company_id is not null and lms_connection_id = ? and external_course_id is not null
                                  and status <> 'archived' order by code", [$c->id]);
        foreach ($courses as $course) {
            foreach (array_filter([$c->sync_enrollments ? 'push' : null, $c->sync_grades ? 'pull' : null]) as $what) {
                $c = self::connection();   // el estado cambia si las fallas llegan al umbral
                if (in_array($c->status, ['disabled', 'error'], true)) {
                    return $done;
                }
                $r = $what === 'push' ? $this->push($c, $course, $company, null) : $this->pull($c, $course, $company, null);
                $done['errors'] += count($r['errors']);
            }
            $done['courses']++;
        }

        return $done;
    }

    public static function connection(): ?object
    {
        return DB::selectOne("select * from lms_connections where deleted_at is null and provider = 'moodle' order by created_at limit 1");
    }

    /** Envía a Moodle las matrículas de trabajadores que aún no se enviaron (busca o crea a la persona por su correo). */
    public function push(object $c, object $course, string $company, ?string $actor): array
    {
        $client = self::client($c);
        $rows = DB::select(
            "select e.id, e.external_enrollment_id, w.first_name, w.paternal_last_name, w.maternal_last_name, w.personal_email, u.email as user_email
               from course_enrollments e join workers w on w.id = e.worker_id left join users u on u.id = w.user_id and u.deleted_at is null
              where e.course_id = ? and e.deleted_at is null and e.status <> 'cancelled' and e.worker_id is not null order by e.enrolled_at", [$course->id]);
        $done = $skipped = 0;
        $errors = [];
        foreach ($rows as $r) {
            if ($r->external_enrollment_id) {
                continue;   // ya enviada (idempotencia por external_enrollment_id, RN-AUL-23)
            }
            $email = $r->user_email ?: self::plain($r->personal_email);
            if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped++;

                continue;
            }
            try {
                $uid = $client->userId($email, (string) $r->first_name, trim($r->paternal_last_name.' '.$r->maternal_last_name));
                $client->enrol([['userid' => $uid, 'courseid' => (int) $course->external_course_id]], (int) (json_decode($c->settings ?: '{}', true)['student_role_id'] ?? 5));
                DB::update('update course_enrollments set external_enrollment_id = ?, last_synced_at = now(), updated_at = now() where id = ?', ["{$uid}:{$course->external_course_id}", $r->id]);
                $done++;
            } catch (Throwable $e) {
                $errors[] = mb_substr($e->getMessage(), 0, 200);
                if (count($errors) >= 3) {
                    break;   // Moodle no responde bien: no se insiste con el resto
                }
            }
        }
        $this->finish($c, $company, $actor, $errors, $done, ['direction' => 'push', 'course_id' => $course->id, 'course' => "{$course->code} · {$course->title}", 'sent' => $done, 'skipped_without_email' => $skipped]);

        return ['sent' => $done, 'skipped_without_email' => $skipped, 'errors' => $errors];
    }

    /** Trae notas finales y finalizaciones (completada → certificado y asistencia en CAP, sin duplicar). */
    public function pull(object $c, object $course, string $company, ?string $actor): array
    {
        $client = self::client($c);
        $rows = DB::select("select * from course_enrollments where course_id = ? and deleted_at is null and external_enrollment_id is not null and status <> 'cancelled'", [$course->id]);
        $updated = $pending = $completed = 0;
        $errors = [];
        foreach ($rows as $r) {
            [$uid] = explode(':', (string) $r->external_enrollment_id) + [null];
            if (! ctype_digit((string) $uid)) {
                continue;
            }
            try {
                $g = $client->courseGrade((int) $course->external_course_id, (int) $uid);
                if (! $g) {
                    $pending++;
                } else {
                    DB::update('update course_enrollments set final_score = ?, final_score_label = ?, last_synced_at = now(), updated_at = now() where id = ?', [$g[0], mb_substr($g[1], 0, 60), $r->id]);
                    $updated++;
                }
                // RN-AUL-22/23: finalización en Moodle → matrícula completada, certificado y asistencia en CAP, una sola vez por matrícula.
                [$done, $at] = $client->completion((int) $course->external_course_id, (int) $uid);
                if ($done && self::complete($r, $at, $g[0] ?? null)) {
                    $completed++;
                }
            } catch (Throwable $e) {
                $errors[] = mb_substr($e->getMessage(), 0, 200);
                if (count($errors) >= 3) {
                    break;
                }
            }
        }
        $this->finish($c, $company, $actor, $errors, $updated + $completed, ['direction' => 'pull', 'course_id' => $course->id, 'course' => "{$course->code} · {$course->title}",
            'updated' => $updated, 'completed' => $completed, 'without_grade' => $pending]);

        return ['updated' => $updated, 'without_grade' => $pending, 'completed' => $completed, 'errors' => $errors];
    }

    /** Marca completada la matrícula que Moodle da por finalizada y emite certificado y asistencia (idempotente). @return bool si recién se completó */
    private static function complete(object $e, ?int $at, ?float $score): bool
    {
        $new = $e->status !== 'completed';
        if ($new) {
            DB::update("update course_enrollments set status = 'completed', completed_at = coalesce(completed_at, to_timestamp(?::bigint), now()), progress_pct = 100, passed = true,
                               started_at = coalesce(started_at, enrolled_at), last_synced_at = now(), updated_at = now() where id = ?", [$at, $e->id]);
        }
        $fresh = DB::selectOne('select * from course_enrollments where id = ?', [$e->id]);
        Progress::certificate($fresh, $score ?? ($fresh->final_score === null ? null : (float) $fresh->final_score));
        CapCredit::attendance($e->id);
        if ($new) {
            try {
                AulAlerts::completed($e->id);   // M-AUL §10 «Curso completado» (nunca interrumpe la sincronización)
            } catch (Throwable $x) {
                report($x);
            }
        }

        return $new;
    }

    /** Resultado de la sincronización; tras varias fallas seguidas la conexión pasa a «error» y se avisa. */
    private function finish(object $c, string $company, ?string $actor, array $errors, int $ok, array $summary): void
    {
        $settings = json_decode($c->settings ?: '{}', true) ?: [];
        $fails = $errors && ! $ok ? (int) ($settings['fail_count'] ?? 0) + 1 : 0;
        $settings['fail_count'] = $fails;
        $threshold = (int) LegalParams::number('lms_sync_failure_threshold', 3);
        $status = $fails >= $threshold ? 'error' : ($c->status === 'error' && ! $errors ? 'active' : $c->status);
        DB::update('update lms_connections set last_sync_at = now(), last_sync_status = ?, last_error = ?, settings = ?::jsonb, status = ?, updated_at = now() where id = ?',
            [$errors ? ($ok ? 'partial' : 'failed') : 'ok', $errors[0] ?? null, json_encode($settings, JSON_UNESCAPED_UNICODE), $status, $c->id]);
        // SCR-AUL-19: historial de sincronización en la bitácora (sin token ni datos de las personas); la automática va como «sistema».
        $summary += ['status' => $errors ? ($ok ? 'partial' : 'failed') : 'ok', 'error' => $errors[0] ?? null, 'automatic' => $actor === null];
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
             values (?, ?, ?, ?, 'lms_sync', 'AUL', 'lms_connections', ?, ?::jsonb, ?::inet, ?)",
            [$company, $actor, $actor ? app(CompanyContext::class)->roleCode : null, $actor ? 'user' : 'system', $c->id,
                json_encode($summary, JSON_UNESCAPED_UNICODE), $actor ? request()->ip() : null, $actor ? mb_substr((string) request()->userAgent(), 0, 300) : 'escudo:moodle-sync']
        );
        if ($fails >= $threshold) {
            foreach (DB::select("select distinct m.user_id from memberships m join roles r on r.id = m.role_id
                                   where m.company_id = ? and m.status = 'active' and m.deleted_at is null and coalesce(r.base_role_code, r.code) in ('account_admin', 'sst_manager')", [$company]) as $u) {
                DB::insert(
                    "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
                     values (?, 'aul.lms_sync_failed', 'lms_connections', ?, ?, 'Falla la sincronización con Moodle', ?, '/m/aul', 'high', ?) on conflict do nothing",
                    [$company, $c->id, $u->user_id, "La conexión con Moodle falló {$fails} veces seguidas: revisa la dirección y el token.",
                        'aul.lms_sync_failed:'.$c->id.':'.date('Y-m-d').':'.$u->user_id]
                );
            }
        }
    }

    public static function client(object $c): MoodleClient
    {
        try {
            $token = FieldCipher::decrypt((string) $c->token_enc);
        } catch (Throwable) {
            throw new ApiProblem(409, 'conflict', 'Falta el token', 'Vuelve a pegar el token del servicio web de Moodle.');
        }

        return new MoodleClient($c->base_url, $token);
    }

    public static function plain(?string $v): ?string
    {
        if (! $v) {
            return null;
        }
        try {
            return FieldCipher::decrypt($v);
        } catch (Throwable) {
            return $v;
        }
    }
}
