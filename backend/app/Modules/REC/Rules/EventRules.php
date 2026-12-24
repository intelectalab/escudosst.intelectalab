<?php

namespace App\Modules\REC\Rules;

use App\Core\Support\LegalParams;
use App\Modules\IAA\Sensitive;
use App\Modules\NOT\Notify;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ACC · Accidentes, incidentes y enfermedades ocupacionales, e INV · Investigación (docs/modulos/M-ACC.md y M-INV.md §8).
 * - RN-ACC-11: código correlativo ACC-AAAA-NNNN.
 * - RN-ACC-01/02: el plazo de notificación sale de legal_parameters según el tipo de evento (hora de Lima; días hábiles sin feriados).
 * - RN-ACC-03: una notificación registrada después del plazo queda «fuera de plazo» para siempre.
 * - RN-ACC-05: mortal, incapacitante e incidente peligroso abren su investigación; el evento no se cierra sin investigación cerrada.
 * - RN-ACC-06: un accidente necesita al menos un afectado para cerrarse.
 * - RN-ACC-07: los días perdidos del evento son la suma de los de sus afectados.
 * - INV: la investigación no se aprueba sin causas; el evento pasa a «en investigación».
 */
class EventRules extends RecordRules
{
    private const NEEDS_INVESTIGATION = ['fatal_accident', 'disabling_accident', 'dangerous_incident'];

    /** Decisión 22/12: una notificación registrada con fecha de hace más de esto (segundos) ya no es «ahora» y pide motivo. */
    private const LATE_NOTICE_SECONDS = 600;

    private const FLOW = [
        'reported' => ['registered', 'notified', 'under_investigation', 'closed', 'discarded'],
        'registered' => ['notified', 'under_investigation', 'closed', 'discarded'],
        'notified' => ['under_investigation', 'closed'],
        // M-ACC §9: aprobada la investigación, el evento sigue con sus acciones hasta cerrarse.
        'under_investigation' => ['actions_in_progress', 'closed', 'discarded'],
        'actions_in_progress' => ['closed'],
        'closed' => [],
        'discarded' => [],
    ];

    /** Personas que cuentan como afectadas (los testigos e involucrados no suman días perdidos). */
    private const AFFECTED = "('injured','affected','ill')";

    private const INV_FLOW = [
        'open' => ['in_analysis', 'report_draft', 'approved'],
        'in_analysis' => ['report_draft', 'approved', 'open'],
        'report_draft' => ['approved', 'in_analysis'],
        // Aprobada, sus acciones siguen en curso; se cierra sola cuando todas se verifican (AcrRules) o a mano.
        'approved' => ['closed'],
        'closed' => [],
        // RN-INV-04: «vencida» la pone el sistema al pasar el plazo; desde ahí se sigue el trabajo normal.
        'overdue' => ['in_analysis', 'report_draft', 'approved'],
    ];

    public function prepare(string $op, array $res, array &$values, ?object $current, array &$extra): void
    {
        match ($res['table']) {
            'sst_events' => $this->event($op, $values, $current, $extra),
            'event_people' => $this->person($values, $current),
            'event_notifications' => $this->notification($values, $current, $extra),
            'investigations' => $this->investigation($op, $values, $current, $extra),
            'investigation_causes', 'investigation_team' => $this->investigationChild($values, $current),
            default => null,
        };
    }

    public function prepareDelete(array $res, object $current): void
    {
        if (in_array($res['table'], ['event_people', 'event_notifications'], true)) {
            $this->eventOpen($current->event_id);
        }
        if (in_array($res['table'], ['investigation_causes', 'investigation_team'], true)) {
            $this->investigationOpen($current->investigation_id);
        }
        if ($res['table'] === 'event_people') {
            // Al quitar a una persona se recalculan los días perdidos y los afectados del evento.
            DB::update('update sst_events set lost_days = (select coalesce(sum(greatest(lost_days, 0)), 0) from event_people where event_id = ? and id <> ? and deleted_at is null and person_role in '.self::AFFECTED.'),
                        injured_count = (select count(*) from event_people where event_id = ? and id <> ? and deleted_at is null and person_role in '.self::AFFECTED.')
                        where id = ?', [$current->event_id, $current->id, $current->event_id, $current->id, $current->event_id]);
        }
    }

    /** Un evento cerrado o descartado no cambia (ni sus personas ni sus notificaciones): cambiaría las estadísticas y los registros. */
    private function eventOpen(?string $eventId): void
    {
        $st = $eventId ? DB::selectOne('select status from sst_events where id = ?', [$eventId])?->status : null;
        if (in_array($st, ['closed', 'discarded'], true)) {
            $this->invalidTransition('El evento está '.($st === 'closed' ? 'cerrado' : 'descartado').': no se agregan ni cambian sus datos.');
        }
    }

    private function investigationOpen(?string $invId): void
    {
        $st = $invId ? DB::selectOne('select status from investigations where id = ?', [$invId])?->status : null;
        if ($st === 'closed') {
            $this->invalidTransition('La investigación está cerrada: no se agregan ni cambian sus causas ni su equipo.');
        }
        if ($st === 'approved') {
            $this->invalidTransition('El informe de la investigación está aprobado: no se cambian sus causas ni su equipo. Si hace falta, agrega una adenda.');
        }
    }

    private function person(array &$values, ?object $current): void
    {
        $eventId = $this->value($values, $current, 'event_id');
        $this->eventOpen($eventId);
        if (($d = $values['lost_days'] ?? null) !== null && (int) $d < 0) {
            $this->fail('lost_days', 'Los días perdidos no pueden ser negativos.');
        }
        // RN-ACC-06: datos de la lesión obligatorios para cada persona lesionada en un accidente (registro R.M. 050).
        $type = $eventId ? DB::selectOne('select event_type from sst_events where id = ?', [$eventId])?->event_type : null;
        if (str_contains((string) $type, 'accident') && $this->value($values, $current, 'person_role') === 'injured') {
            foreach (['injury_type' => 'Indica el tipo de lesión.', 'body_part' => 'Indica la parte del cuerpo lesionada.', 'injury_agent' => 'Indica el agente que causó la lesión.'] as $f => $m) {
                if (trim((string) ($this->value($values, $current, $f) ?? '')) === '') {
                    $this->fail($f, $m);
                }
            }
        }
    }

    private function investigationChild(array &$values, ?object $current): void
    {
        // Las acciones de las causas se asignan también con el informe aprobado (es lo que se pide al aprobar).
        if ($current && array_keys($values) === ['corrective_action_id']) {
            return;
        }
        $this->investigationOpen($this->value($values, $current, 'investigation_id'));
        // Árbol de causas (SCR-INV-03): la causa superior es de la misma investigación y no puede ser la causa misma ni una
        // que dependa de ella (el árbol no se cierra en un ciclo).
        if (! array_key_exists('parent_cause_id', $values) || $values['parent_cause_id'] === null) {
            return;
        }
        $parent = $values['parent_cause_id'];
        $inv = $this->value($values, $current, 'investigation_id');
        if (! DB::selectOne('select 1 as ok from investigation_causes where id = ? and investigation_id = ? and deleted_at is null', [$parent, $inv])) {
            $this->fail('parent_cause_id', 'La causa superior debe ser una causa de la misma investigación.');
        }
        if ($current && DB::selectOne(
            'with recursive up as (select id, parent_cause_id from investigation_causes where id = ?
                 union select c.id, c.parent_cause_id from investigation_causes c join up on c.id = up.parent_cause_id)
             select 1 as ok from up where id = ? limit 1', [$parent, $current->id])) {
            $this->fail('parent_cause_id', 'Una causa no puede depender de sí misma ni de una causa que depende de ella.');
        }
    }

    public function after(string $op, array $res, string $id, array $values, ?object $current): void
    {
        // M-INV §10: informe aprobado → aviso al comité y a gerencia.
        if ($res['table'] === 'investigations' && ($values['status'] ?? null) === 'approved' && $current?->status !== 'approved') {
            $i = DB::selectOne('select i.id, i.code, e.code as event_code from investigations i join sst_events e on e.id = i.event_id where i.id = ?', [$id]);
            Notify::users(Notify::roles(['committee_member', 'management', 'sst_manager'], 'investigations', $id), 'inv.approved', 'INV', $id, 'Informe de investigación aprobado',
                "Se aprobó la investigación {$i->code} del evento {$i->event_code}: revisa sus causas y acciones.", '/m/inv?t=investigations&open='.$id, 'normal', 'inv.approved:'.$id);
        }
        if ($res['table'] === 'sst_events' && ($op === 'create' || array_key_exists('event_type', $values) || array_key_exists('occurred_at', $values) || array_key_exists('diagnosed_on', $values))) {
            $this->obligations($id);
        }
        if ($res['table'] === 'sst_events' && ($op === 'create' || (array_key_exists('event_type', $values) && $values['event_type'] !== ($current?->event_type ?? null)))) {
            $this->notifyRegistered($id);
        }
        if ($res['table'] === 'event_people') {
            $event = DB::selectOne('select event_id from event_people where id = ?', [$id])->event_id;
            $before = (int) DB::selectOne('select lost_days from sst_events where id = ?', [$event])->lost_days;
            DB::update('update sst_events set lost_days = (select coalesce(sum(greatest(lost_days, 0)), 0) from event_people where event_id = ? and deleted_at is null and person_role in '.self::AFFECTED.'),
                        injured_count = (select count(*) from event_people where event_id = ? and deleted_at is null and person_role in '.self::AFFECTED.')
                        where id = ?', [$event, $event, $event]);
            $this->closedMonthAdjustment($event, $before);
        }
        if ($res['table'] === 'event_notifications' && in_array($values['status'] ?? null, ['sent', 'acknowledged'], true)) {
            $n = DB::selectOne('select event_id from event_notifications where id = ?', [$id]);
            DB::update("update sst_events set status = 'notified' where id = ? and status in ('reported','registered')
                         and not exists (select 1 from event_notifications where event_id = ? and status = 'pending' and deleted_at is null and (deadline_at is not null or authority = 'mtpe_sat'))", [$n->event_id, $n->event_id]);
            DB::update('update sst_events set notification_overdue = exists (select 1 from event_notifications where event_id = ? and notification_overdue and deleted_at is null) where id = ?',
                [$n->event_id, $n->event_id]);
        }
        // Evento descartado: su investigación automática (sin causas) se archiva y las notificaciones pendientes dejan de exigirse.
        if ($res['table'] === 'sst_events' && ($values['status'] ?? null) === 'discarded') {
            DB::update('update investigations set deleted_at = now() where event_id = ? and deleted_at is null
                          and not exists (select 1 from investigation_causes c where c.investigation_id = investigations.id and c.deleted_at is null)', [$id]);
            DB::update("update event_notifications set status = 'not_required', notes = concat_ws(' ', notes, '(evento descartado)') where event_id = ? and status = 'pending' and deleted_at is null", [$id]);
        }
        if ($res['table'] === 'investigations' && ($values['status'] ?? null) === 'approved') {
            DB::update("update sst_events set status = 'actions_in_progress' where id = (select event_id from investigations where id = ?) and status = 'under_investigation'", [$id]);
        }
        if ($res['table'] === 'investigations' && $op === 'create') {
            DB::update("update sst_events set status = 'under_investigation' where id = (select event_id from investigations where id = ?) and status not in ('closed','discarded')", [$id]);
        }
        if ($res['table'] === 'investigation_team') {
            self::syncLeader((string) DB::selectOne('select investigation_id from investigation_team where id = ?', [$id])?->investigation_id);
        }
    }

    public function afterDelete(array $res, object $current): void
    {
        if ($res['table'] === 'investigation_team') {
            self::syncLeader((string) $current->investigation_id);
        }
    }

    /** SCR-INV-01: el nombre del líder del equipo investigador queda en la investigación para la lista. */
    public static function syncLeader(string $invId): void
    {
        if ($invId === '') {
            return;
        }
        DB::update("update investigations set leader_name = (select coalesce(w.full_name, u.full_name, t.external_name) from investigation_team t
                       left join workers w on w.id = t.worker_id left join users u on u.id = t.user_id
                      where t.investigation_id = investigations.id and t.role = 'leader' and t.deleted_at is null order by t.created_at limit 1)
                     where id = ?", [$invId]);
    }

    /**
     * RN-INV-04: el plazo de la investigación (investigation_due_days) se cuenta desde la fecha en que ocurrió el evento
     * (hora de Lima); sin evento, desde hoy.
     */
    public static function dueOn(?string $eventId): string
    {
        $base = $eventId ? DB::selectOne("select (occurred_at at time zone 'America/Lima')::date as d from sst_events where id = ?", [$eventId])?->d : null;

        return date('Y-m-d', strtotime(($base ?? date('Y-m-d')).' +'.(int) LegalParams::number('investigation_due_days', 10).' days'));
    }

    /**
     * RN-INV-03: el representante del comité del equipo es de verdad miembro activo del comité de SST; en empresas con
     * supervisor (sst_model = supervisor), es el Supervisor SST (designado en COM o con ese rol en la empresa).
     */
    private function committeeRepresentativeOk(string $invId, ?string $model): bool
    {
        $types = $model === 'supervisor' ? "('supervisor')" : "('committee', 'subcommittee')";
        if (DB::selectOne("select 1 as ok from investigation_team t
                             join committee_members cm on cm.deleted_at is null and cm.status = 'active' and (cm.ends_on is null or cm.ends_on >= current_date)
                              and cm.worker_id in (select t.worker_id union select w.id from workers w where t.user_id is not null and w.user_id = t.user_id and w.deleted_at is null)
                             join committees c on c.id = cm.committee_id and c.deleted_at is null and c.status <> 'expired' and c.committee_type in {$types}
                            where t.investigation_id = ? and t.role = 'committee_representative' and t.deleted_at is null limit 1", [$invId])) {
            return true;
        }

        return $model === 'supervisor' && (bool) DB::selectOne(
            "select 1 as ok from investigation_team t
               join memberships m on m.status = 'active' and m.deleted_at is null and m.company_id = t.company_id
                and m.user_id in (select t.user_id union select w.user_id from workers w where w.id = t.worker_id)
               join roles r on r.id = m.role_id and coalesce(r.base_role_code, r.code) = 'sst_supervisor'
              where t.investigation_id = ? and t.role = 'committee_representative' and t.deleted_at is null limit 1", [$invId]);
    }

    private function event(string $op, array &$values, ?object $current, array &$extra): void
    {
        if ($op === 'create') {
            if (! isset($values['code'])) {
                $n = (int) DB::selectOne('select count(*) + 1 as n from sst_events where extract(year from created_at) = extract(year from now())')->n;
                do {
                    $values['code'] = sprintf('ACC-%s-%04d', date('Y'), $n++);
                } while (DB::selectOne('select 1 as ok from sst_events where code = ? and deleted_at is null', [$values['code']]));
            }
            $values['reported_at'] ??= now()->toIso8601String();
            $values['status'] = 'reported';
            $extra['reporter_user_id'] = ['?', [(string) auth()->id()]];
        }
        if (array_key_exists('photo_file_ids', $values)) {
            $ids = is_array($values['photo_file_ids']) ? $values['photo_file_ids'] : (json_decode((string) $values['photo_file_ids'], true) ?: []);
            $ids = array_values(array_filter($ids, fn ($x) => is_string($x) && Str::isUuid($x)));
            if (count($ids) > 10) {
                $this->fail('photo_file_ids', 'Adjunta hasta 10 fotos.');
            }
            $values['photo_file_ids'] = $ids;
        }
        if (($occ = $values['occurred_at'] ?? null) && strtotime($occ) > time() + 300) {
            $this->fail('occurred_at', 'La fecha del evento no puede ser futura.');
        }
        // D.S. 005-2012-TR art. 110: el plazo de la enfermedad ocupacional corre desde el diagnóstico; solo se guarda su fecha (RN-ACC-10).
        if ($this->value($values, $current, 'event_type') === 'occupational_disease' && ($op === 'create' || array_key_exists('event_type', $values) || array_key_exists('diagnosed_on', $values))) {
            $diag = $this->value($values, $current, 'diagnosed_on');
            if (! $diag) {
                $this->fail('diagnosed_on', 'Indica la fecha del diagnóstico: desde ella corre el plazo de notificación de la enfermedad ocupacional.');
            }
            if (strtotime((string) $diag) > strtotime(now('America/Lima')->toDateString())) {
                $this->fail('diagnosed_on', 'La fecha del diagnóstico no puede ser futura.');
            }
        }
        $to = $values['status'] ?? null;
        if ($op === 'update' && $to && $to !== $current->status) {
            if (! in_array($to, self::FLOW[$current->status] ?? [], true)) {
                $this->fail('status', 'Ese cambio de estado no está permitido.');
            }
            // M-ACC §9: clasificación por SST (tipo y, en accidentes, gravedad); desde aquí se registran acciones.
            if ($to === 'registered') {
                if (! $this->value($values, $current, 'event_type')) {
                    $this->fail('event_type', 'Indica el tipo de evento para clasificarlo.');
                }
                if (str_contains((string) $this->value($values, $current, 'event_type'), 'accident') && ! $this->value($values, $current, 'severity')) {
                    $this->fail('severity', 'Indica la gravedad del accidente para clasificarlo.');
                }
                $extra['classified_at'] = ['now()', []];
                $extra['classified_by'] = ['?', [(string) auth()->id()]];
            }
            if ($to === 'discarded' && ! $this->value($values, $current, 'discarded_reason')) {
                $this->fail('discarded_reason', 'Para descartar el evento indica el motivo.');
            }
            if ($to === 'discarded' && DB::selectOne('select 1 as ok from investigation_causes c join investigations i on i.id = c.investigation_id
                    where i.event_id = ? and i.deleted_at is null and c.deleted_at is null', [$current->id])) {
                $this->fail('status', 'La investigación ya tiene causas registradas: no se puede descartar el evento. Si no corresponde, ciérrala con sus conclusiones.');
            }
            if ($to === 'closed') {
                $type = $this->value($values, $current, 'event_type');
                if (in_array($type, self::NEEDS_INVESTIGATION, true)
                    && ! DB::selectOne("select 1 as ok from investigations where event_id = ? and status = 'closed' and deleted_at is null", [$current->id])) {
                    $this->fail('status', 'Este evento exige investigación: ciérrala antes de cerrar el evento.');
                }
                if (str_contains((string) $type, 'accident')
                    && ! DB::selectOne("select 1 as ok from event_people where event_id = ? and person_role in ('injured','affected') and deleted_at is null", [$current->id])) {
                    $this->fail('status', 'Registra al menos una persona afectada antes de cerrar el accidente.');
                }
                // Las notificaciones con plazo (y la del MTPE) deben estar hechas; las de plazo por confirmar no bloquean el cierre.
                if (DB::selectOne("select 1 as ok from event_notifications where event_id = ? and status in ('pending', 'overdue') and deleted_at is null and (deadline_at is not null or authority = 'mtpe_sat')", [$current->id])) {
                    $this->fail('status', 'Hay notificaciones obligatorias pendientes.');
                }
                $extra['closed_at'] = ['now()', []];
            }
        }
        if ($current && in_array($current->status, ['closed', 'discarded'], true) && $values !== []) {
            $this->invalidTransition('El evento está cerrado: no se modifica.');
        }
    }

    private function notification(array &$values, ?object $current, array &$extra): void
    {
        $eventId = $this->value($values, $current, 'event_id');
        $this->eventOpen($eventId);
        if ($current && $current->notification_overdue && array_key_exists('notified_at', $values) && strtotime((string) $values['notified_at']) !== strtotime((string) $current->notified_at)) {
            $this->invalidTransition('La notificación ya quedó fuera de plazo: su fecha no se cambia.');
        }
        $to = $values['status'] ?? null;
        // Cambiar solo la fecha de una notificación ya registrada pasa por las mismas comprobaciones.
        if ($to === null && $current && in_array($current->status, ['sent', 'acknowledged'], true) && array_key_exists('notified_at', $values)) {
            $to = $current->status;
        }
        if (in_array($to, ['sent', 'acknowledged'], true)) {
            $at = $this->value($values, $current, 'notified_at') ?? now()->toIso8601String();
            $values['notified_at'] = $at;
            $occurred = DB::selectOne('select occurred_at from sst_events where id = ?', [$eventId])?->occurred_at;
            if ($occurred && strtotime($at) < strtotime($occurred)) {
                $this->fail('notified_at', 'La fecha de notificación no puede ser anterior al evento.');
            }
            if (strtotime($at) > time() + 300) {
                $this->fail('notified_at', 'La fecha de notificación no puede ser futura.');
            }
            if (! $this->value($values, $current, 'notification_number') && ! $this->value($values, $current, 'receipt_file_id')) {
                $this->fail('notification_number', 'Indica el número de la notificación o adjunta la constancia: es la prueba de que se notificó.');
            }
            // Decisión 22/12: se acepta una fecha pasada (entre el evento y ahora), pero si no es «ahora» se explica el motivo.
            // Solo al registrar la notificación o al cambiar su fecha: las ya registradas se pueden editar sin pedirlo de nuevo.
            $dateChanged = ! $current || ! in_array($current->status, ['sent', 'acknowledged'], true) || ! $current->notified_at
                || strtotime((string) $at) !== strtotime((string) $current->notified_at);
            if ($dateChanged && strtotime($at) < time() - self::LATE_NOTICE_SECONDS
                && trim((string) $this->value($values, $current, 'late_reason')) === '') {
                $this->fail('late_reason', 'La fecha de notificación no es la de ahora: indica el motivo de la notificación tardía.');
            }
            $deadline = $this->value($values, $current, 'deadline_at');
            $extra['notified_by'] = ['?', [(string) auth()->id()]];
            $extra['notification_overdue'] = ['?::boolean', [$deadline && strtotime($at) > strtotime($deadline) ? 'true' : 'false']];
        }
    }

    private function investigation(string $op, array &$values, ?object $current, array &$extra): void
    {
        if ($op === 'create') {
            if (! isset($values['code'])) {
                $n = (int) DB::selectOne('select count(*) + 1 as n from investigations where extract(year from created_at) = extract(year from now())')->n;
                do {
                    $values['code'] = sprintf('INV-%s-%04d', date('Y'), $n++);
                } while (DB::selectOne('select 1 as ok from investigations where code = ? and deleted_at is null', [$values['code']]));
            }
            $values['started_on'] ??= date('Y-m-d');
            $values['due_on'] ??= self::dueOn($values['event_id'] ?? null);
        }
        // SCR-INV-02: cronología, entrevistas y evidencias como listas (RN-INV-07: sin datos de salud en las entrevistas).
        foreach (['chronology' => 50, 'interviews' => 30, 'evidence_file_ids' => 30] as $col => $max) {
            if (! array_key_exists($col, $values)) {
                continue;
            }
            $list = is_array($values[$col]) ? $values[$col] : (json_decode((string) $values[$col], true) ?: []);
            if (count($list) > $max) {
                $this->fail($col, "Registra hasta {$max} elementos.");
            }
            if ($col === 'evidence_file_ids') {
                $list = array_values(array_filter($list, fn ($x) => is_string($x) && Str::isUuid($x)));
            } elseif ($col === 'chronology') {
                $list = array_values(array_map(fn ($x) => ['at' => mb_substr((string) ($x['at'] ?? ''), 0, 25), 'what' => mb_substr(trim((string) ($x['what'] ?? '')), 0, 500)],
                    array_filter($list, fn ($x) => is_array($x) && trim((string) ($x['what'] ?? '')) !== '')));
            } else {
                $list = array_values(array_map(fn ($x) => ['name' => mb_substr(trim((string) ($x['name'] ?? '')), 0, 120), 'role' => mb_substr(trim((string) ($x['role'] ?? '')), 0, 60),
                    'on' => mb_substr((string) ($x['on'] ?? ''), 0, 10), 'summary' => mb_substr(trim((string) ($x['summary'] ?? '')), 0, 2000)],
                    array_filter($list, fn ($x) => is_array($x) && trim((string) ($x['name'] ?? '')) !== '')));
                // RN-INV-07: el resumen de una entrevista no lleva datos de salud (diagnósticos, enfermedades, resultados médicos).
                if (Sensitive::has(implode(' ', array_column($list, 'summary')))) {
                    $this->fail($col, 'Las entrevistas no registran datos de salud (diagnósticos, enfermedades o resultados médicos). Quítalos del resumen.');
                }
            }
            $values[$col] = $list;
        }
        $to = $values['status'] ?? null;
        if ($to && $current && $to !== $current->status) {
            if (! in_array($to, self::INV_FLOW[$current->status] ?? [], true)) {
                $this->fail('status', $current->status === 'closed' ? 'La investigación ya está cerrada.' : 'Ese cambio de estado no está permitido: apruébala antes de cerrarla.');
            }
            if ($to === 'approved') {
                $levels = array_column(DB::select('select distinct cause_level from investigation_causes where investigation_id = ? and deleted_at is null', [$current->id]), 'cause_level');
                if (! in_array('immediate', $levels, true) || ! array_intersect(['basic', 'root', 'lack_of_control'], $levels)) {
                    $this->fail('status', 'Registra al menos una causa inmediata y una causa básica (o raíz) antes de aprobar la investigación.');
                }
                if (! DB::selectOne("select 1 as ok from investigation_team where investigation_id = ? and role = 'leader' and deleted_at is null", [$current->id])) {
                    $this->fail('status', 'Indica quién lidera la investigación en el equipo investigador.');
                }
                if (trim((string) $this->value($values, $current, 'conclusions')) === '') {
                    $this->fail('conclusions', 'Escribe las conclusiones de la investigación antes de aprobarla.');
                }
                // RN-INV-02: cada causa básica o raíz lleva su acción correctiva.
                if (DB::selectOne("select 1 as ok from investigation_causes where investigation_id = ? and deleted_at is null
                                    and cause_level in ('basic', 'root', 'lack_of_control') and corrective_action_id is null", [$current->id])) {
                    $this->fail('status', 'Cada causa básica o raíz debe tener su acción correctiva antes de aprobar la investigación.');
                }
                // RN-INV-03: el equipo incluye al representante del comité (o al supervisor SST).
                $model = DB::selectOne('select sst_model from companies where id = ?', [$current->company_id])?->sst_model;
                if (! DB::selectOne("select 1 as ok from investigation_team where investigation_id = ? and role = 'committee_representative' and deleted_at is null", [$current->id])) {
                    $this->fail('status', $model === 'supervisor'
                        ? 'Agrega al supervisor de SST al equipo investigador (rol «Representante del comité»).'
                        : 'Agrega a un miembro del comité de SST al equipo investigador (rol «Representante del comité»).');
                }
                if (! $this->committeeRepresentativeOk($current->id, $model)) {
                    $this->fail('status', $model === 'supervisor'
                        ? 'El representante del comité del equipo no es el Supervisor de SST: agrega al supervisor designado en Comité SST.'
                        : 'El representante del comité del equipo no es miembro activo del comité de SST: agrega a un integrante del comité.');
                }
                // RN-INV-06: se identifica una causa de gestión (factores del trabajo, sistema de gestión o falta de control) o se justifica.
                if (! DB::selectOne("select 1 as ok from investigation_causes where investigation_id = ? and deleted_at is null
                                      and (cause_category in ('job_factor', 'management_system') or cause_level = 'lack_of_control')", [$current->id])
                    && trim((string) $this->value($values, $current, 'management_cause_justification')) === '') {
                    $this->fail('management_cause_justification', 'Identifica una causa de gestión (factor del trabajo, sistema de gestión o falta de control) o justifica por qué no la hay.');
                }
            }
            if ($to === 'approved') {
                $extra['approved_by'] = ['?', [(string) auth()->id()]];
                $extra['approved_at'] = ['now()', []];
            }
            if ($to === 'closed' && DB::selectOne("select 1 as ok from investigation_causes c join corrective_actions a on a.id = c.corrective_action_id
                    where c.investigation_id = ? and c.deleted_at is null and a.status not in ('verified','cancelled')", [$current->id])) {
                $this->fail('status', 'Hay acciones correctivas de las causas sin verificar.');
            }
        }
        // RN-INV-05: aprobado el informe, su contenido no cambia; las precisiones van como adenda (se agregan, no se reemplazan).
        if ($current && in_array($current->status, ['approved', 'closed'], true)) {
            $locked = array_diff(array_keys($values), ['status', 'addenda']);
            if ($locked !== []) {
                $this->invalidTransition('El informe de la investigación está aprobado: no se modifica. Agrega una adenda con la precisión.');
            }
            if (array_key_exists('addenda', $values)) {
                $old = json_decode((string) ($current->addenda ?? '[]'), true) ?: [];
                $new = is_array($values['addenda']) ? $values['addenda'] : (json_decode((string) $values['addenda'], true) ?: []);
                if (count($new) < count($old) || array_slice($new, 0, count($old)) != $old) {
                    $this->conflict('Las adendas anteriores no se cambian ni se borran: solo se agregan nuevas.');
                }
            }
        }
    }

    /**
     * Aviso al registrar el evento (M-ACC §10, RN-ACC-04): un accidente mortal o incidente peligroso avisa de inmediato,
     * con prioridad crítica (sin horas de silencio), al Jefe SST, la gerencia y el comité SST; un accidente incapacitante,
     * con prioridad alta, al Jefe SST y la gerencia; los demás, al Jefe SST. En todos, también al jefe del área del evento.
     * No se avisa a quien lo registró. La clave incluye el tipo: si el evento se reclasifica a más grave, se vuelve a avisar.
     */
    private function notifyRegistered(string $id): void
    {
        $e = DB::selectOne('select e.id, e.company_id, e.code, e.event_type, e.occurred_at, e.area_id, s.name as site, a.name as area,
                                   (select w.user_id from workers w where w.id = a.manager_worker_id and w.deleted_at is null) as area_lead
                              from sst_events e left join sites s on s.id = e.site_id left join areas a on a.id = e.area_id where e.id = ?', [$id]);
        [$roles, $priority, $label] = match ($e->event_type) {
            'fatal_accident' => [['sst_manager', 'management', 'committee_member'], 'critical', 'Accidente mortal'],
            'dangerous_incident' => [['sst_manager', 'management', 'committee_member'], 'critical', 'Incidente peligroso'],
            'disabling_accident' => [['sst_manager', 'management'], 'high', 'Accidente incapacitante'],
            'occupational_disease' => [['sst_manager'], 'high', 'Enfermedad ocupacional'],
            'minor_accident' => [['sst_manager'], 'normal', 'Accidente leve'],
            default => [['sst_manager'], 'normal', 'Incidente'],
        };
        $users = array_column(DB::select(
            "select distinct m.user_id from memberships m join roles r on r.id = m.role_id
              where m.company_id = ? and m.status = 'active' and m.deleted_at is null and coalesce(r.base_role_code, r.code) = any(?::text[])",
            [$e->company_id, '{'.implode(',', $roles).'}']), 'user_id');
        if ($e->area_lead) {
            $users[] = $e->area_lead;
        }
        $me = (string) auth()->id();
        $where = trim(implode(' · ', array_filter([$e->site, $e->area])));
        $body = "{$label} {$e->code} el ".date('d/m/Y H:i', strtotime($e->occurred_at)).($where !== '' ? " en {$where}" : '').'.'
            .($priority === 'critical' ? ' Atiende la notificación obligatoria y la investigación.' : '');
        foreach (array_unique(array_filter($users, fn ($u) => (string) $u !== $me)) as $u) {
            DB::insert(
                "insert into notifications (company_id, event_code, subject_type, subject_id, recipient_user_id, title, body, link, priority, dedupe_key)
                 values (?, 'acc.event_registered', 'sst_events', ?, ?, ?, ?, ?, ?, ?) on conflict do nothing",
                [$e->company_id, $e->id, $u, "{$label} registrado: {$e->code}", mb_substr($body, 0, 500), "/m/acc?t=sst_events&open={$e->id}", $priority,
                    "acc_event:{$e->id}:{$e->event_type}:{$u}"]
            );
        }
    }

    /** Plazo de notificación y apertura de la investigación según el tipo de evento. */
    private function obligations(string $id): void
    {
        $e = DB::selectOne('select * from sst_events where id = ?', [$id]);
        [$deadline, $key] = $this->deadline($e->event_type, $e->occurred_at, $e->diagnosed_on ?? null);
        DB::update('update sst_events set notification_deadline_at = ? where id = ?', [$deadline, $id]);
        // Si cambia la fecha que inicia el cómputo (ocurrencia o diagnóstico), la notificación inicial aún pendiente toma el nuevo plazo.
        if ($deadline) {
            DB::update("update event_notifications set deadline_at = ?, legal_parameter_key = ?, updated_at = now()
                         where event_id = ? and authority = 'mtpe_sat' and notification_type = 'initial' and status = 'pending' and deleted_at is null and deadline_at is distinct from ?::timestamptz",
                [$deadline, $key, $id, $deadline]);
        }
        if ($deadline && ! DB::selectOne("select 1 as ok from event_notifications where event_id = ? and notification_type = 'initial' and deleted_at is null", [$id])) {
            DB::insert(
                "insert into event_notifications (company_id, event_id, authority, notification_type, legal_parameter_key, deadline_at, status, notes, created_by, updated_by)
                 values (?, ?, 'mtpe_sat', 'initial', ?, ?, 'pending', ?, ?, ?)",
                [$e->company_id, $id, $key, $deadline, $key === 'nonfatal_accident_notification_rule' ? 'La notifica el centro médico asistencial; verifica que se haya hecho.' : null,
                    (string) auth()->id(), (string) auth()->id()]
            );
        }
        $this->extraRecipients($e);
        if (in_array($e->event_type, self::NEEDS_INVESTIGATION, true) && ! DB::selectOne('select 1 as ok from investigations where event_id = ? and deleted_at is null', [$id])) {
            $n = (int) DB::selectOne('select count(*) + 1 as n from investigations where extract(year from created_at) = extract(year from now())')->n;
            do {
                $code = sprintf('INV-%s-%04d', date('Y'), $n++);
            } while (DB::selectOne('select 1 as ok from investigations where code = ? and deleted_at is null', [$code]));
            DB::insert(
                "insert into investigations (company_id, event_id, code, method, started_on, due_on, status, created_by, updated_by)
                 values (?, ?, ?, 'cause_tree', current_date, ?::date, 'open', ?, ?)",
                [$e->company_id, $id, $code, self::dueOn($id), (string) auth()->id(), (string) auth()->id()]
            );
            DB::update("update sst_events set status = 'under_investigation' where id = ? and status = 'reported'", [$id]);
        }
    }

    /**
     * M-ACC §5/§7: además del MTPE, una notificación por destinatario según el tipo de evento (centro asistencial, aseguradora
     * del SCTR) y, en eventos de contratistas, a la empresa principal. Destinatarios y plazos son parámetros (RN-ACC-01);
     * con plazo 0 la notificación queda pendiente sin plazo hasta que se confirme. Si el destinatario no aplica, se marca «no requerida».
     */
    private function extraRecipients(object $e): void
    {
        $map = json_decode(LegalParams::text('acc_notification_recipients', '{}'), true) ?: [];
        $list = array_merge($map[$e->event_type] ?? [], $e->is_contractor_event ? ($map['contractor_event'] ?? []) : []);
        $notes = ['medical_center' => 'Aviso al centro asistencial que atendió al afectado.', 'insurer_sctr' => 'Aviso a la aseguradora del SCTR (si el trabajador tiene SCTR).',
            'principal_company' => 'Aviso del contratista a la empresa principal.'];
        foreach (array_unique(array_intersect($list, array_keys($notes))) as $r) {
            if (DB::selectOne('select 1 as ok from event_notifications where event_id = ? and authority = ? and deleted_at is null', [$e->id, $r])) {
                continue;
            }
            $hours = (int) LegalParams::number("notify_deadline_{$r}_hours", 0);
            $deadline = $hours > 0 ? (new \DateTimeImmutable($e->occurred_at))->modify("+{$hours} hours")->format(DATE_ATOM) : null;
            DB::insert("insert into event_notifications (company_id, event_id, authority, notification_type, legal_parameter_key, deadline_at, status, notes, created_by, updated_by)
                        values (?, ?, ?, 'initial', ?, ?, 'pending', ?, ?, ?)",
                [$e->company_id, $e->id, $r, "notify_deadline_{$r}_hours", $deadline, $notes[$r].($deadline ? '' : ' Plazo por confirmar.'), (string) auth()->id(), (string) auth()->id()]);
        }
    }

    /**
     * RN-ACC-07: los días perdidos de un mes estadístico cerrado no cambian en silencio: el cambio queda como ajuste del mes
     * (empresa y sede), con su motivo, y se recalculan sus índices (igual que «Ajustar» en Estadísticas).
     */
    private function closedMonthAdjustment(string $eventId, int $before): void
    {
        $e = DB::selectOne("select code, site_id, lost_days, (is_contractor_event or contractor_id is not null) as contractor, extract(year from occurred_at at time zone 'America/Lima')::int as y, extract(month from occurred_at at time zone 'America/Lima')::int as m
                              from sst_events where id = ?", [$eventId]);
        $delta = (int) $e->lost_days - $before;
        if ($delta === 0 || LegalParams::text('lost_days_allocation', 'event_month') !== 'event_month') {
            return;
        }
        $user = DB::selectOne('select full_name from users where id = ?', [(string) auth()->id()])?->full_name;
        foreach (DB::select('select * from monthly_statistics where period_year = ? and period_month = ? and is_closed and deleted_at is null and (site_id is null or site_id is not distinct from ?)',
            [$e->y, $e->m, $e->site_id]) as $ms) {
            // RN-EST-07: un mes calculado solo con personal propio no se ajusta por un evento de contratista.
            if ($e->contractor && (json_decode((string) $ms->parameters_snapshot, true)['events_population'] ?? null) === 'own') {
                continue;
            }
            $lost = max(0, (int) $ms->lost_days + $delta);
            $h = (float) $ms->hours_worked;
            $si = $h > 0 ? round($lost * (float) $ms->severity_factor / $h, 2) : null;
            $ai = $h > 0 && $ms->frequency_index !== null ? round((float) $ms->frequency_index * $si / (float) $ms->accident_rate_divisor, 2) : null;
            $adj = json_decode((string) $ms->adjustments, true) ?: [];
            $adj[] = ['at' => now()->toIso8601String(), 'user_id' => (string) auth()->id(), 'user' => $user, 'field' => 'lost_days', 'from' => (int) $ms->lost_days, 'to' => $lost,
                'reason' => "Cambio de días perdidos del evento {$e->code} después del cierre del mes"];
            DB::update('update monthly_statistics set lost_days = ?, severity_index = ?, accident_rate_index = ?, adjustments = ?::jsonb, updated_at = now() where id = ?',
                [$lost, $si, $ai, json_encode($adj, JSON_UNESCAPED_UNICODE), $ms->id]);
        }
    }

    /** @return array{0: ?string, 1: ?string} [plazo ISO, clave del parámetro] */
    private function deadline(string $type, string $occurred, ?string $diagnosed = null): array
    {
        $tz = new \DateTimeZone('America/Lima');
        $at = new \DateTimeImmutable($occurred);
        $at = $at->setTimezone($tz);
        $on = $at->format('Y-m-d');
        switch ($type) {
            case 'fatal_accident':
                return [$at->modify('+'.(int) LegalParams::number('fatal_accident_notification_hours', 24, $on).' hours')->format(DATE_ATOM), 'fatal_accident_notification_hours'];
            case 'dangerous_incident':
                return [$at->modify('+'.(int) LegalParams::number('dangerous_incident_notification_hours', 24, $on).' hours')->format(DATE_ATOM), 'dangerous_incident_notification_hours'];
            case 'occupational_disease':
                // D.S. 005-2012-TR art. 110: desde el diagnóstico (sin fecha de diagnóstico, desde la ocurrencia, como antes).
                $from = $diagnosed ? new \DateTimeImmutable(substr($diagnosed, 0, 10), $tz) : $at;
                $on = $from->format('Y-m-d');

                return [$this->businessDays($from, (int) LegalParams::number('occupational_disease_notification_business_days', 5, $on))->setTime(23, 59)->format(DATE_ATOM),
                    'occupational_disease_notification_business_days'];
            case 'disabling_accident':
            case 'minor_accident':
                return [$this->nonfatalDeadline($at, LegalParams::text('nonfatal_accident_notification_rule', 'last_business_day_next_month'))->format(DATE_ATOM),
                    'nonfatal_accident_notification_rule'];
            default:
                return [null, null];
        }
    }

    /**
     * RN-ACC-01: el plazo del accidente no mortal sale del parámetro nonfatal_accident_notification_rule.
     * Valores: «last_business_day_next_month» (D.S. 005-2012-TR, el de hoy), «business_days:N», «calendar_days:N» o «hours:N».
     * Un valor que no se reconoce usa el último día hábil del mes siguiente.
     */
    private function nonfatalDeadline(\DateTimeImmutable $at, string $rule): \DateTimeImmutable
    {
        [$kind, $n] = array_pad(explode(':', trim($rule), 2), 2, null);
        $n = max(0, (int) $n);

        return match (true) {
            $kind === 'business_days' && $n > 0 => $this->businessDays($at, $n)->setTime(23, 59),
            $kind === 'calendar_days' && $n > 0 => $at->modify("+{$n} days")->setTime(23, 59),
            $kind === 'hours' && $n > 0 => $at->modify("+{$n} hours"),
            default => (function () use ($at) {
                $d = $at->modify('first day of next month')->modify('last day of this month');
                while (! $this->isBusiness($d)) {
                    $d = $d->modify('-1 day');
                }

                return $d->setTime(23, 59);
            })(),
        };
    }

    private function businessDays(\DateTimeImmutable $from, int $days): \DateTimeImmutable
    {
        $d = $from;
        while ($days > 0) {
            $d = $d->modify('+1 day');
            if ($this->isBusiness($d)) {
                $days--;
            }
        }

        return $d;
    }

    private function isBusiness(\DateTimeImmutable $d): bool
    {
        if ((int) $d->format('N') >= 6) {
            return false;
        }

        return ! DB::selectOne("select 1 as ok from holidays where holiday_on = ? and is_non_working and scope = 'national' and deleted_at is null", [$d->format('Y-m-d')]);
    }
}
