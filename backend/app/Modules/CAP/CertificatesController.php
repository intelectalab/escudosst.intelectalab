<?php

namespace App\Modules\CAP;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Http\Controllers\Controller;
use App\Modules\API\Webhooks;
use App\Modules\NOT\FichaEvents;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\PeopleRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /cap/trainings/{id}/certificates — emite un certificado a cada trabajador que asistió a una sesión realizada
 * (y aprobó la evaluación si la capacitación exige nota). No duplica: quien ya tiene uno vigente de esta capacitación no recibe otro.
 * - RN-CAP-03: vence a los certificate_validity_months de la emisión (sin vencimiento si no se indica).
 * - RN-CAP-07: código único PREFIJO-AAAA-NNNNNN y código de verificación aleatorio (se guarda solo su hash).
 */
class CertificatesController extends Controller
{
    public function issue(string $training): JsonResponse
    {
        if (! in_array('cap.training_certificates.generate', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no emite certificados.');
        }
        $t = DB::selectOne('select * from trainings where id = ? and deleted_at is null', [$training]);
        if (! $t) {
            throw ApiProblem::notFound('La capacitación no existe o es de otra empresa.');
        }
        // RN-CAP-01: en una capacitación presencial la asistencia cuenta con la firma del participante (firma, QR o lista firmada)
        // y con al menos min_attendance_pct de las horas de la sesión.
        $pct = (float) LegalParams::number('min_attendance_pct', 80);
        $rows = DB::select(
            "select a.worker_id, a.contractor_worker_id,
                    coalesce(w.full_name, concat_ws(' ', cw.first_name, cw.paternal_last_name, cw.maternal_last_name)) as full_name,
                    coalesce(w.document_last4, cw.document_last4) as document_last4,
                    a.hours, a.signature_id, a.check_in_method,
                    extract(epoch from (s.ends_at - s.starts_at)) / 3600 as session_hours
               from training_attendances a
               join training_sessions s on s.id = a.session_id and s.status in ('held') and s.deleted_at is null
               left join workers w on w.id = a.worker_id
               left join contractor_workers cw on cw.id = a.contractor_worker_id
              where s.training_id = ? and a.attended and a.deleted_at is null
                and (w.id is not null or cw.id is not null)
              order by full_name",
            [$training]
        );
        if ($rows === []) {
            throw new ApiProblem(409, 'conflict', 'Sin asistentes', 'Marca una sesión como realizada con sus asistencias antes de emitir certificados.');
        }
        $people = [];
        $skipped = [];
        foreach ($rows as $r) {
            $key = $r->worker_id ? 'w:'.$r->worker_id : 'cw:'.$r->contractor_worker_id;
            $p = $people[$key] ??= (object) [
                'worker_id' => $r->worker_id,
                'contractor_worker_id' => $r->contractor_worker_id,
                'full_name' => $r->full_name,
                'document_last4' => $r->document_last4,
                'hours' => 0.0,
                'valid' => 0,
                'why' => null,
            ];
            $sessionHours = max(0.0, (float) $r->session_hours);
            $signed = $t->modality !== 'in_person' || $r->signature_id || in_array($r->check_in_method, ['qr', 'list', 'virtual'], true);
            $hours = $r->hours !== null ? (float) $r->hours : $sessionHours;
            $enough = $sessionHours <= 0 || $hours + 0.001 >= $sessionHours * $pct / 100;
            if ($signed && $enough) {
                $p->valid++;
                $p->hours += $hours;
            } else {
                $p->why = ! $signed ? 'asistencia sin firma' : 'asistió menos del '.rtrim(rtrim(number_format($pct, 1, '.', ''), '0'), '.').' % de la sesión';
            }
        }
        foreach ($people as $key => $p) {
            if ($p->valid === 0) {
                $skipped[] = "{$p->full_name} ({$p->why})";
                unset($people[$key]);

                continue;
            }
            $col = $p->worker_id ? 'worker_id' : 'contractor_worker_id';
            $pid = $p->worker_id ?: $p->contractor_worker_id;
            $e = DB::selectOne("select max(score) as score, bool_or(passed) as passed from training_evaluations
                                 where training_id = ? and {$col} = ? and evaluation_type = 'post' and deleted_at is null", [$training, $pid]);
            $p->score = $e?->score;
            $p->passed = $e?->passed;
        }
        $today = DB::selectOne("select (now() at time zone 'America/Lima')::date as d")->d;
        $year = substr($today, 0, 4);
        $issued = 0;
        $tpl = $t->certificate_template_id ? DB::selectOne('select id, code_prefix, requires_validation from certificate_templates where id = ?', [$t->certificate_template_id]) : null;
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($tpl?->code_prefix ?: 'CERT'))) ?: 'CERT';
        $status = $tpl?->requires_validation ? 'pending_validation' : 'validated';
        // Revisión de seguridad (doble clic o dos emisiones a la vez): la emisión va en una transacción con un candado por
        // prefijo y año de la empresa. La segunda espera, ve el certificado vigente que dejó la primera y lo omite; el
        // correlativo tampoco choca. Si algo falla a mitad, no queda una emisión parcial.
        DB::transaction(function () use ($people, $t, $training, $today, $year, $prefix, $status, $tpl, &$issued, &$skipped) {
            DB::selectOne('select pg_advisory_xact_lock(hashtext(?)) as ok', ["cap-cert:{$t->company_id}:{$prefix}-{$year}"]);
            foreach ($people as $p) {
                // Aprobado: si hay nota, se compara con la nota mínima de la capacitación (misma escala); si no, vale «aprobó» de la evaluación.
                $passed = $p->score !== null && $t->passing_score !== null ? (float) $p->score >= (float) $t->passing_score : (bool) $p->passed;
                if ($t->passing_score !== null && ! $passed) {
                    $skipped[] = "{$p->full_name} (".($p->score !== null ? "nota {$p->score}, mínimo {$t->passing_score}" : 'sin evaluación aprobada').')';

                    continue;
                }
                $col = $p->worker_id ? 'worker_id' : 'contractor_worker_id';
                $pid = $p->worker_id ?: $p->contractor_worker_id;
                // Solo se omite a quien ya tiene un certificado vigente: si venció, la nueva sesión lo vuelve a certificar.
                if (DB::selectOne("select 1 as ok from training_certificates where training_id = ? and {$col} = ? and deleted_at is null
                                     and status in ('validated', 'pending_validation') and (expires_on is null or expires_on >= ?)", [$training, $pid, $today])) {
                    $skipped[] = "{$p->full_name} (ya tiene un certificado vigente)";

                    continue;
                }
                $n = (int) DB::selectOne('select count(*) + 1 as n from training_certificates where certificate_code like ?', ["{$prefix}-{$year}-%"])->n;
                do {
                    $code = sprintf('%s-%s-%06d', $prefix, $year, $n++);
                } while (DB::selectOne('select 1 as ok from training_certificates where certificate_code = ?', [$code]));
                $hours = (float) $p->hours > 0 ? (float) $p->hours : round(((int) $t->duration_minutes) / 60, 2);
                $cid = DB::selectOne(
                    "insert into training_certificates (company_id, training_id, worker_id, contractor_worker_id, certificate_code, verification_code, holder_name, holder_document_masked,
                        course_title, issued_on, expires_on, hours, score, public_verification_enabled, status, certificate_template_id, validated_by, validated_at, created_by, updated_by)
                     values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, case when ?::int is null then null else (?::date + make_interval(months => ?::int))::date end, ?, ?, ?, ?, ?,
                             case when ? = 'validated' then ?::uuid end, case when ? = 'validated' then now() end, ?, ?) returning id",
                    [$t->company_id, $training, $p->worker_id, $p->contractor_worker_id, $code, null, $p->full_name, $p->document_last4 ? '****'.$p->document_last4 : null,
                        $t->title, $today, $t->certificate_validity_months, $today, $t->certificate_validity_months, $hours, $p->score,
                        // RN-CAP-12: verificable en la página pública solo si la empresa y el tema lo permiten.
                        (LegalParams::flag('certificate_public_verification', false) && ($t->public_verification_enabled ?? false)) ? 'true' : 'false', $status, $tpl?->id,
                        $status, (string) auth()->id(), $status, (string) auth()->id(), (string) auth()->id()]
                )->id;
                CertificateCode::assign($cid);
                if ($status === 'validated') {
                    FichaEvents::certificate($cid, 'validated', null);
                    Webhooks::queue('training_certificates', 'create', $cid, ['status' => 'validated']);
                }
                $issued++;
            }
        });

        return response()->json(['data' => ['issued' => $issued, 'skipped' => $skipped, 'pending_validation' => $status === 'pending_validation']]);
    }

    /**
     * POST /cap/certificates/validate {ids[]} — SCR-CAP-10 bandeja «Por validar»: valida en lote los certificados elegidos
     * (RN-CAP-08). Cada uno pasa por las reglas del certificado y queda en la bitácora con quién y cuándo.
     */
    public function validateBatch(Request $request, RecordsService $records): JsonResponse
    {
        if (! in_array('cap.training_certificates.approve', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no valida certificados.');
        }
        $d = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['uuid']], [], ['ids' => 'certificados']);
        $res = Registry::resource('CAP', 'training_certificates');
        $done = 0;
        $errors = [];
        foreach (DB::select("select id, certificate_code from training_certificates where id = any(?::uuid[]) and status = 'pending_validation' and deleted_at is null",
            ['{'.implode(',', $d['ids']).'}']) as $c) {
            try {
                $records->update($res, $c->id, ['status' => 'validated']);
                $done++;
            } catch (\Throwable $e) {
                $errors[] = "{$c->certificate_code}: ".($e instanceof ApiProblem ? ($e->detail ?? $e->title) : 'no se pudo validar');
            }
        }

        return response()->json(['data' => ['validated' => $done, 'errors' => $errors]]);
    }

    /**
     * POST /cap/certificates/{id}/reissue {reason, holder_name?, hours?, score?} — RN-CAP-11: por un error de datos no se
     * corrige el certificado validado; se emite uno nuevo que lo reemplaza (replaces_certificate_id) y el anterior queda anulado.
     */
    public function reissue(Request $request, string $id): JsonResponse
    {
        if (! in_array('cap.training_certificates.generate', Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no emite certificados.');
        }
        $d = $request->validate(['reason' => ['required', 'string', 'max:500'], 'holder_name' => ['nullable', 'string', 'max:200'],
            'hours' => ['nullable', 'numeric', 'min:0'], 'score' => ['nullable', 'numeric', 'min:0']]);
        $old = DB::selectOne('select * from training_certificates where id = ? and deleted_at is null', [$id]);
        if (! $old) {
            throw ApiProblem::notFound('El certificado no existe o es de otra empresa.');
        }
        $year = date('Y');
        $prefix = explode('-', $old->certificate_code)[0];
        $me = (string) auth()->id();
        $code = null;
        // Revisión de seguridad (dos reemisiones a la vez): el certificado se bloquea y su estado se revisa dentro de la
        // transacción; la segunda reemisión ve que ya está anulado y recibe 409. El correlativo usa el mismo candado que issue().
        $new = DB::transaction(function () use ($old, $d, $me, $year, $prefix, &$code) {
            DB::selectOne('select pg_advisory_xact_lock(hashtext(?)) as ok', ["cap-cert:{$old->company_id}:{$prefix}-{$year}"]);
            $now = DB::selectOne('select status from training_certificates where id = ? and deleted_at is null for update', [$old->id]);
            if (! $now || $now->status !== 'validated') {
                throw new ApiProblem(409, 'conflict', 'No se puede reemitir', 'Solo se reemite un certificado validado.');
            }
            $n = (int) DB::selectOne('select count(*) + 1 as n from training_certificates where certificate_code like ?', ["{$prefix}-{$year}-%"])->n;
            do {
                $code = sprintf('%s-%s-%06d', $prefix, $year, $n++);
            } while (DB::selectOne('select 1 as ok from training_certificates where certificate_code = ?', [$code]));
            DB::update("update training_certificates set status = 'voided', voided_by = ?, voided_at = now(), void_reason = ?, updated_by = ? where id = ?",
                [$me, 'Reemitido: '.$d['reason'], $me, $old->id]);

            $new = DB::selectOne(
                "insert into training_certificates (company_id, training_id, course_id, course_enrollment_id, worker_id, contractor_worker_id, external_learner_id, certificate_template_id,
                    certificate_code, verification_code, holder_name, holder_document_masked, course_title, issued_on, expires_on, hours, score, score_label, grading_scale_id,
                    public_verification_enabled, status, validated_by, validated_at, replaces_certificate_id, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'validated', ?, now(), ?, ?, ?) returning id",
                [$old->company_id, $old->training_id, $old->course_id, $old->course_enrollment_id, $old->worker_id, $old->contractor_worker_id, $old->external_learner_id,
                    $old->certificate_template_id, $code, null, $d['holder_name'] ?? $old->holder_name,
                    $old->holder_document_masked, $old->course_title, $old->issued_on, $old->expires_on, $d['hours'] ?? $old->hours, $d['score'] ?? $old->score, $old->score_label,
                    $old->grading_scale_id, $old->public_verification_enabled ? 'true' : 'false', $me, $old->id, $me, $me]
            )->id;
            CertificateCode::assign($new);
            if ($old->course_enrollment_id) {
                DB::update('update course_enrollments set certificate_id = ? where id = ?', [$new, $old->course_enrollment_id]);
            }

            return $new;
        });
        FichaEvents::certificate($old->id, 'voided', 'validated');
        FichaEvents::certificate($new, 'validated', null);
        Webhooks::queue('training_certificates', 'create', $new, ['status' => 'validated']);
        PeopleRules::refreshCredentialsFor([$old->worker_id], [$old->contractor_worker_id]);   // RN-CAP-10

        return response()->json(['data' => ['id' => $new, 'certificate_code' => $code, 'replaces_certificate_id' => $old->id]], 201);
    }
}
