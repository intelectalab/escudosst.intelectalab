<?php

namespace App\Modules\SUN;

use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Http\Controllers\Controller;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\FieldOpsRules;
use App\Modules\REC\Rules\PeopleRules;
use App\Modules\REG\RegistersController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * POST /sun/dossiers/{id}/build — arma el expediente para una inspección (M-SUN): revisa con los datos reales de la
 * empresa si cada documento o registro clave existe y está vigente en el periodo, y deja una fila por punto
 * (incluido / falta / vencido) con el registro de origen para abrirlo. El expediente queda «listo» (ready) y sus brechas quedan
 * como dato en gaps (RN-SUN-11: ningún faltante se oculta).
 * Con {worker_ids: [...]} (o {worker_id}) agrega el expediente de cada trabajador inspeccionado (inducción,
 * capacitaciones, aptitud, EPP, RISST, IPERC de su puesto y fotocheck), como lo pide SUNAFIL cuando inspecciona a una o
 * varias personas (SCR-SUN-03/04): una sección por trabajador después de los puntos de la empresa.
 *
 * docs/08 §12: la generación corre en segundo plano (BuildDossierJob). La petición valida y guarda los trabajadores, deja el
 * expediente «recolectando evidencias» y responde 202 {id, status, status_url} con la cabecera Location; el estado (M-SUN §9:
 * draft → collecting → ready; failed si el armado en segundo plano falla) se consulta con GET /sun/dossiers/{id}/status y al
 * terminar llega un aviso. Volver a armar un expediente generado o compartido abre una versión nueva (§9 «generated → draft»):
 * el recolector la toma al momento. Un expediente cerrado ya no se arma.
 */
class DossierBuilder extends Controller
{
    /** Trabajadores inspeccionados por expediente. */
    public const MAX_WORKERS = 50;

    /** Estados que cuentan como brecha (la constancia de aptitud sin aprobar del médico tampoco entra, RN-SUN-07). */
    public const GAP_STATUSES = ['missing', 'expired', 'pending_approval'];

    /** Estados del expediente ya armado (M-SUN §9): listo, generado (PDF/ZIP), compartido con el inspector o cerrado. */
    public const BUILT = ['ready', 'generated', 'shared', 'closed'];

    /** SCR-SUN-05 y §9 «ready → generated»: al generar el PDF único o el ZIP de un expediente listo, queda generado. */
    public static function markGenerated(string $dossier): void
    {
        DB::update("update inspection_dossiers set status = 'generated', updated_by = ? where id = ? and status = 'ready'", [(string) auth()->id() ?: null, $dossier]);
    }

    public function __invoke(Request $request, string $dossier): JsonResponse
    {
        $d = Str::isUuid($dossier) ? DB::selectOne('select * from inspection_dossiers where id = ? and deleted_at is null', [$dossier]) : null;
        if (! $d) {
            throw ApiProblem::notFound('El expediente no existe o es de otra empresa.');
        }
        if ($d->status === 'closed') {
            throw new ApiProblem(409, 'conflict', 'Expediente cerrado', 'El expediente está cerrado: ya no se vuelve a armar.');
        }
        // Trabajadores del expediente: los que se envían ahora (worker_ids, o worker_id) o los que quedaron guardados;
        // una lista vacía o «null» explícito los quita.
        $scope = json_decode($d->scope ?? '{}', true) ?: [];
        $ids = $request->has('worker_ids') ? (array) ($request->input('worker_ids') ?? [])
            : ($request->has('worker_id') ? array_filter([$request->input('worker_id')])
                : ($scope['worker_ids'] ?? array_filter([$scope['worker_id'] ?? null])));
        $ids = array_values(array_unique(array_map('strval', array_filter($ids))));
        if (count($ids) > self::MAX_WORKERS) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Elige hasta '.self::MAX_WORKERS.' trabajadores por expediente.', ['errors' => ['worker_ids' => ['Elige hasta '.self::MAX_WORKERS.' trabajadores por expediente.']]]);
        }
        if ($ids) {
            if (array_filter($ids, fn ($x) => ! Str::isUuid($x))) {
                $this->badWorker();
            }
            $n = (int) DB::selectOne('select count(*) as n from workers where deleted_at is null and id = any(?::uuid[])', ['{'.implode(',', $ids).'}'])->n;
            if ($n !== count($ids)) {
                $this->badWorker();
            }
        }
        $scope['worker_ids'] = $ids;
        $scope['worker_id'] = $ids[0] ?? null;
        $uid = (string) auth()->id();
        DB::update("update inspection_dossiers set scope = ?::jsonb, requested_by = coalesce(requested_by, ?), status = 'collecting', error_message = null, updated_by = ? where id = ?",
            [json_encode($scope), $uid, $uid, $dossier]);
        BuildDossierJob::dispatch($dossier, (string) $d->company_id, $uid)->afterCommit();
        $url = url("/api/v1/sun/dossiers/{$dossier}/status");

        return response()->json(['data' => ['id' => $dossier, 'status' => 'collecting', 'status_url' => $url]], 202)->header('Location', $url);
    }

    /**
     * GET /sun/dossiers/{id}/status — estado de la generación y, cuando terminó, el resumen y los ítems armados
     * (para que la pantalla muestre «Generando…» y se actualice sola).
     */
    public function status(string $dossier): JsonResponse
    {
        $d = Str::isUuid($dossier) ? DB::selectOne('select id, status, built_at, error_message, scope, requested_by, version_number from inspection_dossiers where id = ? and deleted_at is null', [$dossier]) : null;
        if (! $d) {
            throw ApiProblem::notFound('El expediente no existe o es de otra empresa.');
        }
        $scope = json_decode($d->scope ?? '{}', true) ?: [];
        $ids = array_values(array_filter((array) ($scope['worker_ids'] ?? array_filter([$scope['worker_id'] ?? null])), fn ($x) => is_string($x) && Str::isUuid($x)));
        $names = $ids ? array_column(DB::select('select id, full_name from workers where id = any(?::uuid[])', ['{'.implode(',', $ids).'}']), 'full_name', 'id') : [];
        $workers = array_values(array_map(fn ($x) => ['id' => $x, 'name' => $names[$x]], array_filter($ids, fn ($x) => isset($names[$x]))));
        $done = in_array($d->status, self::BUILT, true);
        $items = $done ? DB::select(
            "select section_code as code, title, trim(source_module) as module, source_type as \"table\", source_id as id, status, gap_description as gap, worker_id
               from dossier_items where dossier_id = ? and deleted_at is null and source_type is distinct from 'manual' order by sort_order", [$dossier]) : [];

        return response()->json(['data' => [
            'id' => $d->id, 'status' => $d->status, 'built_at' => $d->built_at, 'error_message' => $d->error_message, 'version' => (int) $d->version_number,
            // Un expediente recién registrado queda en borrador (draft): nadie pidió armarlo y la pantalla no espera nada.
            'pending' => $d->status === 'collecting',
            'items' => $items, 'total' => count($items),
            'gaps' => count(array_filter($items, fn ($i) => in_array($i->status, self::GAP_STATUSES, true))),
            'worker' => $workers[0] ?? null, 'workers' => $workers,
        ]]);
    }

    /**
     * Armado del expediente (lo corre BuildDossierJob con la empresa y el usuario fijados en la conexión): usa los
     * trabajadores guardados en el alcance. @return array{items: list<array>, gaps: int, total: int}
     */
    public static function build(string $dossier, string $userId): array
    {
        $d = DB::selectOne('select * from inspection_dossiers where id = ? and deleted_at is null for update', [$dossier]);
        if (! $d) {
            throw ApiProblem::notFound('El expediente no existe o es de otra empresa.');
        }
        $scope = json_decode($d->scope ?? '{}', true) ?: [];
        $ids = array_values(array_filter((array) ($scope['worker_ids'] ?? array_filter([$scope['worker_id'] ?? null])), fn ($x) => is_string($x) && Str::isUuid($x)));
        $found = [];
        foreach ($ids ? DB::select('select id, full_name, current_position_id, current_area_id, current_site_id from workers where deleted_at is null and id = any(?::uuid[])', ['{'.implode(',', $ids).'}']) : [] as $r) {
            $found[$r->id] = $r;
        }
        // En el orden elegido (un trabajador archivado después de pedir el armado se omite).
        $selected = array_values(array_filter(array_map(fn ($x) => $found[$x] ?? null, $ids)));
        $from = $d->period_from ?? date('Y').'-01-01';
        $to = $d->period_to ?? date('Y-m-d');
        $workers = (int) DB::selectOne("select count(*) as n from workers where deleted_at is null and status in ('active','on_leave')")->n;
        $items = [];
        $add = function (string $code, string $title, string $module, ?string $table, ?string $id, string $status, ?string $gap = null, ?string $workerId = null, ?string $register = null) use (&$items) {
            $items[] = compact('code', 'title', 'module', 'table', 'id', 'status', 'gap') + ['worker_id' => $workerId, 'register_type' => $register];
        };
        $one = fn (string $sql, array $b = []) => DB::selectOne($sql, $b);

        $p = $one("select id from sst_policies where status = 'current' and deleted_at is null limit 1");
        $add('01', 'Política de SST vigente', 'POL', 'sst_policies', $p?->id, $p ? 'included' : 'missing', $p ? null : 'No hay una política vigente.');

        $risstMin = (int) LegalParams::number('risst_threshold_workers', 20);
        $r = $one("select id from risst_versions where status = 'effective' and deleted_at is null limit 1");
        if ($workers >= $risstMin) {
            $deliv = $r ? (int) $one("select count(*) as n from risst_deliveries where risst_version_id = ? and status = 'delivered' and deleted_at is null", [$r->id])->n : 0;
            $add('02', "Reglamento Interno de SST vigente y entregado ({$deliv} de {$workers} trabajadores)", 'RIS', 'risst_versions', $r?->id,
                ! $r ? 'missing' : ($deliv < $workers ? 'missing' : 'included'), ! $r ? 'No hay RISST vigente.' : ($deliv < $workers ? 'Falta entregar el RISST a '.($workers - $deliv).' trabajador(es).' : null));
        } else {
            $add('02', "Reglamento Interno de SST (obligatorio desde {$risstMin} trabajadores)", 'RIS', null, null, 'not_applicable');
        }

        $c = $one("select id, committee_type from committees where status = 'active' and deleted_at is null order by created_at desc limit 1");
        $add('03', 'Comité o Supervisor de SST en funciones', 'COM', 'committees', $c?->id, $c ? 'included' : 'missing', $c ? null : 'No hay comité ni supervisor activo.');
        if ($c && $c->committee_type !== 'supervisor') {
            $m = (int) $one("select count(*) as n from committee_meetings where committee_id = ? and status in ('held','minutes_draft','minutes_signed') and deleted_at is null
                                and (held_at at time zone 'America/Lima')::date between ? and ?", [$c->id, $from, $to])->n;
            $add('04', "Actas de sesiones del comité en el periodo ({$m})", 'COM', 'committee_meetings', null, $m > 0 ? 'included' : 'missing', $m > 0 ? null : 'No hay sesiones realizadas en el periodo.');
        }

        $l = $one("select id from baseline_assessments where status = 'approved' and deleted_at is null order by assessment_on desc limit 1");
        $add('05', 'Diagnóstico de línea base aprobado', 'LBA', 'baseline_assessments', $l?->id, $l ? 'included' : 'missing', $l ? null : 'No hay línea base aprobada.');

        $iperc = $one("select count(*) filter (where current_version_id is not null) as ok, count(*) filter (where next_review_on < current_date) as overdue, count(*) as n
                         from iperc_matrices where status in ('active', 'review_required', 'review_overdue') and deleted_at is null");
        $add('06', "Matrices IPERC aprobadas ({$iperc->ok} de {$iperc->n})", 'IPC', 'iperc_matrices', null,
            $iperc->n > 0 && $iperc->ok === $iperc->n && (int) $iperc->overdue === 0 ? 'included' : ($iperc->overdue > 0 ? 'expired' : 'missing'),
            $iperc->n === 0 ? 'No hay matrices IPERC.' : ($iperc->ok < $iperc->n ? 'Hay matrices sin versión aprobada.' : ($iperc->overdue > 0 ? 'Hay matrices con revisión vencida.' : null)));

        $year = (int) substr($to, 0, 4);
        $pla = $one("select id from annual_plans where year = ? and status in ('approved','current','closed') and deleted_at is null limit 1", [$year]);
        $add('07', "Plan anual de SST {$year} aprobado", 'PLA', 'annual_plans', $pla?->id, $pla ? 'included' : 'missing', $pla ? null : 'No hay plan anual aprobado del año.');
        $pas = $one("select id, progress_pct from annual_programs where year = ? and status in ('approved','in_execution','closed') and deleted_at is null limit 1", [$year]);
        $add('08', "Programa anual de SST {$year} aprobado".($pas ? " (avance {$pas->progress_pct} %)" : ''), 'PAS', 'annual_programs', $pas?->id, $pas ? 'included' : 'missing',
            $pas ? null : 'No hay PASST aprobado del año.');
        $pca = $one("select id from training_programs where year = ? and status in ('approved','in_execution','closed') and deleted_at is null limit 1", [$year]);
        $add('09', "Programa de capacitación {$year} aprobado", 'PCA', 'training_programs', $pca?->id, $pca ? 'included' : 'missing', $pca ? null : 'No hay programa de capacitación aprobado.');

        $min = (int) LegalParams::number('min_trainings_per_year', 4);
        $held = (int) $one("select count(distinct t.id) as n from training_sessions s join trainings t on t.id = s.training_id
                              where s.status = 'held' and s.deleted_at is null and (s.starts_at at time zone 'America/Lima')::date between ? and ?", [$from, $to])->n;
        $add('10', "Capacitaciones realizadas en el periodo ({$held} de {$min} mínimas al año)", 'CAP', 'trainings', null, $held >= $min ? 'included' : 'missing',
            $held >= $min ? null : 'Faltan '.($min - $held).' capacitación(es) para el mínimo legal.');

        $emo = $one("select count(*) filter (where f.id is not null) as ok, count(*) as n from workers w
                       left join fitness_status f on f.worker_id = w.id and f.is_current and f.status in ('fit','fit_with_restrictions') and (f.valid_until is null or f.valid_until >= current_date) and f.deleted_at is null
                      where w.deleted_at is null and w.status = 'active'");
        $add('11', "Trabajadores con aptitud médica vigente ({$emo->ok} de {$emo->n})", 'EMO', 'fitness_status', null,
            (int) $emo->n === 0 ? 'not_applicable' : ($emo->ok === $emo->n ? 'included' : 'missing'), $emo->ok < $emo->n ? ($emo->n - $emo->ok).' trabajador(es) sin aptitud vigente.' : null);

        // RN-EPP-02: solo cuentan las entregas firmadas por el trabajador.
        $epp = (int) $one("select count(*) as n from ppe_deliveries where deleted_at is null and status <> 'pending_signature' and signature_id is not null and (delivered_at at time zone 'America/Lima')::date between ? and ?", [$from, $to])->n;
        $add('12', "Registro de entrega de EPP en el periodo ({$epp})", 'EPP', 'ppe_deliveries', null, $epp > 0 ? 'included' : 'missing', $epp > 0 ? null : 'No hay entregas de EPP registradas.');

        // M-INS §11: cuentan las realizadas (completadas, firmadas o cerradas) y se informa el estado de sus hallazgos.
        $insp = (int) $one("select count(*) as n from inspections where deleted_at is null and status in ('completed','signed','closed') and scheduled_on between ? and ?", [$from, $to])->n;
        $fd = $one("select count(*) as n, count(*) filter (where f.status in ('open','action_assigned')) as open from findings f join inspections i on i.id = f.inspection_id
                     where f.deleted_at is null and i.deleted_at is null and i.status in ('completed','signed','closed') and i.scheduled_on between ? and ?", [$from, $to]);
        $add('13', "Inspecciones internas realizadas ({$insp}; hallazgos: {$fd->n}, abiertos: {$fd->open})", 'INS', 'inspections', null, $insp > 0 ? 'included' : 'missing',
            $insp === 0 ? 'No hay inspecciones realizadas en el periodo.' : ((int) $fd->open > 0 ? "{$fd->open} hallazgo(s) aún sin atender." : null));

        $ev = $one("select count(*) as n, count(*) filter (where notification_overdue) as late,
                      count(*) filter (where nullif(trim(late_reason), '') is not null) as backdated from event_notifications where deleted_at is null and status <> 'not_required'
                      and deadline_at::date between ? and ?", [$from, $to]);
        $pending = (int) $one("select count(*) as n from event_notifications where deleted_at is null and status = 'pending'")->n;
        $add('14', "Notificaciones de accidentes e incidentes ({$ev->n}, fuera de plazo: {$ev->late})", 'ACC', 'event_notifications', null,
            $pending > 0 ? 'missing' : 'included', trim(($pending > 0 ? "{$pending} notificación(es) pendiente(s). " : '')
                // Decisión 22/12: la notificación registrada con fecha pasada lleva su motivo; el expediente dice cuántas hay.
                .((int) $ev->backdated > 0 ? "{$ev->backdated} registrada(s) con fecha pasada, con su motivo en el reporte de notificaciones del evento." : '')) ?: null);

        $acr = (int) $one("select count(*) as n from corrective_actions where deleted_at is null and status in ('open','in_progress','overdue') and due_on < current_date")->n;
        $add('15', 'Acciones correctivas sin vencer', 'ACR', 'corrective_actions', null, $acr === 0 ? 'included' : 'expired', $acr === 0 ? null : "{$acr} acción(es) vencida(s).");

        // Registros obligatorios (R.M. 050-2013-TR) e investigaciones del periodo.
        $acc = (int) $one("select count(*) as n from sst_events where deleted_at is null and status <> 'discarded' and (occurred_at at time zone 'America/Lima')::date between ? and ?", [$from, $to])->n;
        $openInv = (int) $one("select count(*) as n from investigations i join sst_events e on e.id = i.event_id where i.deleted_at is null and i.status <> 'closed'
                                 and (e.occurred_at at time zone 'America/Lima')::date between ? and ?", [$from, $to])->n;
        $add('16', "Investigaciones de los accidentes e incidentes del periodo ({$acc} eventos)", 'INV', 'investigations', null, $openInv === 0 ? 'included' : 'missing',
            $openInv === 0 ? null : "{$openInv} investigación(es) del periodo sin cerrar.");
        // M-SUN §11: cada registro obligatorio de REG entra como su propio punto, con la versión formal (generada o firmada) que
        // cubre el periodo del expediente; su copia congelada es la de esa versión.
        $n = 0;
        foreach (RegistersController::TYPES as $type => $name) {
            $n++;
            $x = $one("select id, status, period_from, period_to from register_exports where deleted_at is null and register_type = ? and status in ('generated', 'pending_signature', 'signed')
                         and period_from <= ?::date and period_to >= ?::date order by (period_from <= ?::date and period_to >= ?::date) desc, coalesce(generated_at, created_at) desc limit 1",
                [$type, $to, $from, $from, $to]);
            $whole = $x && $x->period_from <= $from && $x->period_to >= $to;
            $add(sprintf('R%02d', $n), $name.($x ? ' ('.date('d/m/Y', strtotime($x->period_from)).' al '.date('d/m/Y', strtotime($x->period_to)).')' : ''), 'REG', 'register_exports', $x?->id,
                $x ? ($whole ? 'included' : 'missing') : 'missing',
                ! $x ? 'No hay una versión formal del registro que cubra el periodo: genérala en Registros obligatorios.'
                    : ($whole ? ($x->status === 'pending_signature' ? 'La versión está pendiente de firma.' : null) : 'La versión formal cubre solo parte del periodo.'), null, $type);
        }
        // M-VUL: adecuaciones de puesto vigentes (sin la condición, que vive en la base médica); una vencida sin revisar es brecha (RN-VUL-04).
        $adj = $one("select count(*) filter (where status = 'active' and (ends_on is null or ends_on >= ?::date)) as active,
                            count(*) filter (where status = 'active' and ends_on < ?::date) as late from work_adjustments where deleted_at is null", [$to, $to]);
        if ((int) $adj->active + (int) $adj->late > 0) {
            $add('17', "Adecuaciones de puesto de trabajadores vulnerables ({$adj->active} vigentes)", 'VUL', 'work_adjustments', null, (int) $adj->late === 0 ? 'included' : 'expired',
                (int) $adj->late === 0 ? null : "{$adj->late} adecuación(es) vencida(s) sin revisar.");
        } else {
            $add('17', 'Adecuaciones de puesto de trabajadores vulnerables', 'VUL', null, null, 'not_applicable');
        }

        // M-CTR §11: evidencia de contratistas: acreditación vigente y documentos sin vencer.
        $ctr = $one("select count(*) as n,
                            count(*) filter (where exists (select 1 from contractor_accreditations a where a.contractor_id = c.id and a.deleted_at is null and a.status in ('accredited', 'expiring')
                                                             and (a.expires_on is null or a.expires_on >= current_date))) as ok,
                            (select count(*) from contractor_documents d where d.deleted_at is null and (d.status = 'expired' or (d.status = 'approved' and d.expires_on < current_date))) as expired
                       from contractors c where c.deleted_at is null and c.status = 'active'");
        if ((int) $ctr->n > 0) {
            $add('18', "Contratistas acreditados ({$ctr->ok} de {$ctr->n})", 'CTR', 'contractor_accreditations', null,
                (int) $ctr->ok === (int) $ctr->n && (int) $ctr->expired === 0 ? 'included' : ((int) $ctr->expired > 0 ? 'expired' : 'missing'),
                (int) $ctr->ok === (int) $ctr->n && (int) $ctr->expired === 0 ? null : trim(((int) $ctr->n - (int) $ctr->ok > 0 ? ((int) $ctr->n - (int) $ctr->ok).' contratista(s) sin acreditación vigente. ' : '')
                    .((int) $ctr->expired > 0 ? "{$ctr->expired} documento(s) de contratistas vencido(s)." : '')));
        } else {
            $add('18', 'Contratistas acreditados', 'CTR', null, null, 'not_applicable');
        }

        // M-POL §11: objetivos del año y constancia de difusión de la política (cargos de lectura de sus trabajadores).
        $obj = (int) $one("select count(*) as n from sst_objectives where deleted_at is null and year = ? and status not in ('draft', 'cancelled')", [$year])->n;
        $add('19', "Objetivos de SST {$year} ({$obj})", 'POL', 'sst_objectives', null, $obj > 0 ? 'included' : 'missing', $obj > 0 ? null : "No hay objetivos de SST para {$year}.");
        $polDoc = $p ? $one('select document_version_id from sst_policies where id = ?', [$p->id])?->document_version_id : null;
        $ack = $polDoc ? (int) $one('select count(distinct worker_id) as n from document_acknowledgements where document_version_id = ? and worker_id is not null', [$polDoc])->n : 0;
        $add('20', "Difusión de la política: cargos de {$ack} de {$workers} trabajadores", 'POL', 'document_acknowledgements', null,
            ! $p ? 'missing' : ($ack >= $workers && $workers > 0 ? 'included' : ($ack > 0 ? 'included' : 'missing')),
            ! $p ? 'No hay política vigente que difundir.' : ($ack >= $workers ? null : ($workers - $ack).' trabajador(es) sin cargo de lectura de la política.'));

        // M-ATS §11 y M-PTR §11: análisis de trabajo seguro y permisos de trabajo de alto riesgo del periodo.
        $ats = $one("select count(*) as n, count(*) filter (where status in ('signed_by_team', 'active', 'closed')) as ok from ats_forms where deleted_at is null and performed_on between ? and ?", [$from, $to]);
        $add('21', "ATS del periodo ({$ats->ok} firmados de {$ats->n})", 'ATS', 'ats_forms', null, (int) $ats->n === 0 ? 'not_applicable' : ((int) $ats->ok === (int) $ats->n ? 'included' : 'missing'),
            (int) $ats->n === 0 ? 'No hubo ATS en el periodo.' : ((int) $ats->ok === (int) $ats->n ? null : ((int) $ats->n - (int) $ats->ok).' ATS sin firmar.'));
        $ptr = $one("select count(*) as n, count(*) filter (where status in ('active', 'closed', 'expired', 'suspended')) as issued from work_permits where deleted_at is null and valid_from::date between ? and ?", [$from, $to]);
        $add('22', "Permisos de trabajo de alto riesgo del periodo ({$ptr->issued})", 'PTR', 'work_permits', null, (int) $ptr->issued > 0 ? 'included' : 'not_applicable',
            (int) $ptr->issued > 0 ? null : 'No hubo trabajos de alto riesgo con permiso en el periodo.');

        // M-MAG §11 y M-MAP §11: monitoreo de agentes del periodo y mapa de riesgos vigente.
        $mag = $one("select count(*) as n, count(*) filter (where result = 'exceeds_limit') as over from measurements where deleted_at is null and status = 'approved' and measured_at::date between ? and ?", [$from, $to]);
        $add('23', "Monitoreo de agentes ocupacionales ({$mag->n} mediciones".((int) $mag->over > 0 ? ", {$mag->over} sobre el límite" : '').')', 'MAG', 'measurements', null,
            (int) $mag->n > 0 ? 'included' : 'missing', (int) $mag->n > 0 ? null : 'No hay mediciones aprobadas en el periodo.');
        $map = $one("select id from risk_maps where deleted_at is null and status = 'effective' order by approved_at desc nulls last limit 1");
        $add('24', 'Mapa de riesgos vigente', 'MAP', 'risk_maps', $map?->id, $map ? 'included' : 'missing', $map ? null : 'No hay un mapa de riesgos vigente.');

        // M-MRL §12: matriz de requisitos legales con su evaluación al día.
        $mrl = $one("select count(*) as n, count(*) filter (where next_evaluation_on < current_date) as overdue from legal_requirements where deleted_at is null and status = 'active'");
        $add('25', "Matriz de requisitos legales ({$mrl->n} requisitos".((int) $mrl->overdue > 0 ? ", {$mrl->overdue} con evaluación vencida" : '').')', 'MRL', 'legal_requirements', null,
            (int) $mrl->n === 0 ? 'missing' : ((int) $mrl->overdue === 0 ? 'included' : 'expired'),
            (int) $mrl->n === 0 ? 'No hay matriz de requisitos legales.' : ((int) $mrl->overdue === 0 ? null : 'Hay requisitos con la evaluación vencida.'));

        // M-ACT §11: participación de los trabajadores (reportes de actos y condiciones del periodo).
        $act = (int) $one('select count(*) as n from substandard_reports where deleted_at is null and coalesce(occurred_at, reported_at, created_at)::date between ? and ?', [$from, $to])->n;
        $add('26', "Reportes de actos y condiciones de los trabajadores ({$act})", 'ACT', 'substandard_reports', null, $act > 0 ? 'included' : 'missing',
            $act > 0 ? null : 'No hay reportes de los trabajadores en el periodo.');

        // M-AUI §11 y M-RVD §11: auditoría del sistema y revisión por la dirección.
        $aud = $one("select id from audits where deleted_at is null and status in ('report_pending', 'closed') and coalesce(ends_on, starts_on) >= (?::date - interval '2 years') order by coalesce(ends_on, starts_on) desc limit 1", [$to]);
        $add('27', 'Auditoría del sistema de gestión de SST (últimos 2 años)', 'AUI', 'audits', $aud?->id, $aud ? 'included' : 'missing', $aud ? null : 'No hay una auditoría completada en los últimos 2 años.');
        $rvd = $one("select id from management_reviews where deleted_at is null and status in ('completed', 'closed') and (year = ? or review_on between ? and ?) order by review_on desc nulls last limit 1", [$year, $from, $to]);
        $add('28', "Revisión del sistema por la dirección {$year}", 'RVD', 'management_reviews', $rvd?->id, $rvd ? 'included' : 'missing', $rvd ? null : "No hay revisión por la dirección de {$year}.");

        // M-CH5 §11: charlas de 5 minutos realizadas en el periodo con asistencia firmada (no son obligatorias: sin charlas no es brecha).
        $ch5 = $one("select count(*) as n, count(*) filter (where exists (select 1 from talk_attendances a where a.safety_talk_id = t.id and a.deleted_at is null and a.signature_id is not null)) as signed,
                            (select count(*) from talk_attendances a join safety_talks x on x.id = a.safety_talk_id where a.deleted_at is null and x.deleted_at is null and x.status = 'closed'
                                and x.talk_on between ? and ?) as att
                       from safety_talks t where t.deleted_at is null and t.status = 'closed' and t.talk_on between ? and ?", [$from, $to, $from, $to]);
        $add('29', "Charlas de 5 minutos del periodo ({$ch5->n} charlas, {$ch5->att} asistencias)", 'CH5', 'safety_talks', null,
            (int) $ch5->n === 0 ? 'not_applicable' : ((int) $ch5->signed === (int) $ch5->n ? 'included' : 'missing'),
            (int) $ch5->n === 0 ? 'No hubo charlas registradas en el periodo.' : ((int) $ch5->signed === (int) $ch5->n ? null : ((int) $ch5->n - (int) $ch5->signed).' charla(s) sin asistencia firmada.'));

        // M-SIM §11 y RN-SIM-02: simulacros ejecutados en el año por cada sede con trabajadores (mínimo drills_per_year).
        $drMin = (int) LegalParams::number('drills_per_year', 1);
        $drSites = DB::select("select s.name, (select count(*) from drills d where d.site_id = s.id and d.deleted_at is null and d.status in ('executed', 'evaluated', 'closed')
                                    and extract(year from coalesce(d.executed_at, d.scheduled_at) at time zone 'America/Lima') = ?) as n
                                 from sites s where s.deleted_at is null and exists (select 1 from workers w where w.current_site_id = s.id and w.status = 'active' and w.deleted_at is null)
                                order by s.name", [$year]);
        $drTotal = (int) $one("select count(*) as n from drills where deleted_at is null and status in ('executed', 'evaluated', 'closed') and (coalesce(executed_at, scheduled_at) at time zone 'America/Lima')::date between ? and ?", [$from, $to])->n;
        $drLate = array_values(array_filter($drSites, fn ($s) => (int) $s->n < $drMin));
        $add('30', "Simulacros ejecutados ({$drTotal} en el periodo; mínimo {$drMin} por sede al año)", 'SIM', 'drills', null,
            ! $drSites ? 'not_applicable' : ($drLate ? 'missing' : 'included'),
            ! $drSites ? 'No hay sedes con trabajadores activos.' : ($drLate ? 'Sedes sin el mínimo de simulacros en '.$year.': '.implode(', ', array_map(fn ($s) => "{$s->name} ({$s->n})", array_slice($drLate, 0, 5))).(count($drLate) > 5 ? '…' : '').'.' : null));

        // M-SIM RN-SIM-03/04: brigadas activas con líder, el mínimo de integrantes y sus integrantes con la capacitación de brigada vigente.
        $bMin = max(1, (int) LegalParams::number('min_brigade_members', 2));
        $brig = DB::select("select b.id, b.brigade_type, b.leader_worker_id,
                                   (select count(*) from brigade_members m where m.brigade_id = b.id and m.status = 'active' and m.deleted_at is null) as members
                              from brigades b where b.deleted_at is null and b.status = 'active'");
        $bIncomplete = count(array_filter($brig, fn ($b) => ! $b->leader_worker_id || (int) $b->members < $bMin));
        $bUntrained = 0;
        foreach ($brig as $b) {
            foreach (DB::select("select worker_id, training_id from brigade_members where brigade_id = ? and status = 'active' and deleted_at is null", [$b->id]) as $m) {
                if (! FieldOpsRules::brigadeTrainingValid($m->worker_id, $b->brigade_type, $m->training_id)) {
                    $bUntrained++;
                }
            }
        }
        $add('31', 'Brigadas de emergencia conformadas ('.count($brig).' activas)', 'SIM', 'brigades', null,
            ! $brig ? 'missing' : ($bIncomplete || $bUntrained ? 'missing' : 'included'),
            ! $brig ? 'No hay brigadas de emergencia activas.' : (($bIncomplete || $bUntrained) ? trim(($bIncomplete ? "{$bIncomplete} brigada(s) sin líder o con menos de {$bMin} integrantes. " : '')
                .($bUntrained ? "{$bUntrained} brigadista(s) sin la capacitación de brigada vigente." : '')) : null));

        // M-EQE §11, RN-EQE-02/03/08: equipos de emergencia con mantenimiento, recarga e inspección al día y el mínimo de extintores por sede.
        $eqe = $one("select count(*) as n,
                            count(*) filter (where inspection_overdue or status in ('out_of_service', 'observed')
                                               or least(next_recharge_on, next_hydrostatic_test_on, next_maintenance_on, next_inspection_on, expires_on) < current_date) as late,
                            (select count(*) from equipment_checks c where c.deleted_at is null and (c.checked_at at time zone 'America/Lima')::date between ? and ?) as checks
                       from emergency_equipment where deleted_at is null and status <> 'retired'", [$from, $to]);
        // RN-EQE-08: mínimo de extintores por tipo de riesgo configurado (y el propio de la sede, si lo tiene).
        $exGap = ExtinguisherGap::below();
        $add('32', "Equipos de seguridad o emergencia ({$eqe->n} equipos, {$eqe->checks} inspecciones o mantenimientos en el periodo)", 'EQE', 'emergency_equipment', null,
            (int) $eqe->n === 0 || $exGap ? 'missing' : ((int) $eqe->late > 0 ? 'expired' : 'included'),
            (int) $eqe->n === 0 ? 'No hay equipos de emergencia registrados.' : (((int) $eqe->late > 0 || $exGap) ? trim(((int) $eqe->late > 0 ? "{$eqe->late} equipo(s) con inspección, recarga o mantenimiento vencido, o inoperativos. " : '')
                .($exGap ? 'Sedes bajo el mínimo de extintores: '.implode(', ', array_map(fn ($s) => ExtinguisherGap::label($s), array_slice($exGap, 0, 5))).'.' : '')) : null));

        foreach ($selected as $worker) {
            $w = $worker->id;
            $n = $worker->full_name;
            $ind = $one("select c.id from training_certificates c join trainings t on t.id = c.training_id where c.worker_id = ? and t.training_type = 'induction'
                           and c.status in ('validated','expired') and c.deleted_at is null order by c.issued_on desc limit 1", [$w]);
            $add('W1', "{$n}: inducción en SST", 'CAP', 'training_certificates', $ind?->id, $ind ? 'included' : 'missing', $ind ? null : 'No tiene certificado de inducción.', $w);
            $tr = (int) $one("select count(distinct s.training_id) as n from training_attendances a join training_sessions s on s.id = a.session_id
                                where a.worker_id = ? and a.attended and a.deleted_at is null and s.status = 'held' and (s.starts_at at time zone 'America/Lima')::date between ? and ?", [$w, $from, $to])->n;
            $add('W2', "{$n}: capacitaciones recibidas en el periodo ({$tr})", 'CAP', 'training_attendances', null, $tr > 0 ? 'included' : 'missing', $tr > 0 ? null : 'No registra capacitaciones en el periodo.', $w);
            $fit = $one("select id, valid_until from fitness_status where worker_id = ? and is_current and status in ('fit','fit_with_restrictions') and deleted_at is null limit 1", [$w]);
            $add('W3', "{$n}: aptitud médica (EMO)", 'EMO', 'fitness_status', $fit?->id, ! $fit ? 'missing' : ($fit->valid_until && $fit->valid_until < date('Y-m-d') ? 'expired' : 'included'),
                ! $fit ? 'No tiene aptitud médica registrada.' : ($fit->valid_until && $fit->valid_until < date('Y-m-d') ? 'La aptitud médica venció.' : null), $w);
            $ppe = (int) $one("select count(*) as n from ppe_deliveries where worker_id = ? and deleted_at is null and status <> 'pending_signature' and signature_id is not null and (delivered_at at time zone 'America/Lima')::date <= ?", [$w, $to])->n;
            $add('W4', "{$n}: entregas de EPP ({$ppe})", 'EPP', 'ppe_deliveries', null, $ppe > 0 ? 'included' : 'missing', $ppe > 0 ? null : 'No registra entregas de EPP.', $w);
            $ris = $one("select id from risst_deliveries where worker_id = ? and status = 'delivered' and deleted_at is null limit 1", [$w]);
            $add('W5', "{$n}: entrega del RISST", 'RIS', 'risst_deliveries', $ris?->id, $ris ? 'included' : ($workers >= $risstMin ? 'missing' : 'not_applicable'),
                $ris || $workers < $risstMin ? null : 'No consta la entrega del RISST.', $w);
            // M-SUN: el IPERC que corresponde es el del puesto que tuvo en cada tramo del periodo (historial de asignaciones);
            // sin historial, el puesto actual.
            $held = DB::select('select a.position_id, a.area_id, p.name as position, greatest(a.starts_on, ?::date) as from_on, least(coalesce(a.ends_on, ?::date), ?::date) as to_on
                                  from worker_assignments a left join positions p on p.id = a.position_id
                                 where a.worker_id = ? and a.is_primary and a.deleted_at is null and a.starts_on <= ?::date and (a.ends_on is null or a.ends_on >= ?::date)
                                 order by a.starts_on', [$from, $to, $to, $w, $to, $from]);
            if (! $held) {
                $held = [(object) ['position_id' => $worker->current_position_id, 'area_id' => $worker->current_area_id, 'position' => null, 'from_on' => null, 'to_on' => null]];
            }
            $mes = fn (?string $d) => $d ? ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'set', 'oct', 'nov', 'dic'][(int) substr($d, 5, 2) - 1].' '.substr($d, 0, 4) : '';
            foreach ($held as $h) {
                // Criterio 2 / RN-SUN-04: se adjunta la versión del IPERC que regía en ese tramo (aprobada y vigente al fin del tramo),
                // no la de hoy; sin tramo (sin historial), la vigente al fin del periodo.
                $at = $h->to_on ?? $to;
                $ip = $one("select v.id, v.version_number from iperc_matrices m join iperc_versions v on v.iperc_matrix_id = m.id and v.deleted_at is null
                             where m.deleted_at is null and (m.position_id = ? or (m.position_id is null and m.area_id = ?))
                               and v.status in ('current', 'obsolete') and coalesce(v.effective_on, v.approved_at::date) <= ?::date
                               and (v.obsoleted_at is null or (v.obsoleted_at at time zone 'America/Lima')::date >= ?::date)
                             order by (m.position_id is not null) desc, coalesce(v.effective_on, v.approved_at::date) desc limit 1",
                    [$h->position_id, $h->area_id, $at, $h->from_on ?? $from]);
                $label = ($h->position ? "{$n}: IPERC del puesto {$h->position}".(count($held) > 1 ? ' ('.$mes($h->from_on).' a '.$mes($h->to_on).')' : '') : "{$n}: IPERC de su puesto o área")
                    .($ip ? " · versión {$ip->version_number}" : '');
                $add('W6', $label, 'IPC', 'iperc_versions', $ip?->id, $ip ? 'included' : 'missing', $ip ? null : 'Ese puesto o su área no tenía una matriz IPERC aprobada en ese periodo.', $w);
            }
            // M-FOT §11: el fotocheck se evalúa con sus requisitos a la fecha de corte del expediente (fin del periodo, o hoy si
            // el periodo aún no termina), no con su estado de hoy.
            $cut = min($to, date('Y-m-d'));
            $cr = $one("select id, credential_type_id, valid_from, expires_on from credentials where worker_id = ? and deleted_at is null
                          and (status <> 'revoked' or (revoked_at at time zone 'America/Lima')::date > ?::date) and (issued_at is null or (issued_at at time zone 'America/Lima')::date <= ?::date)
                        order by issued_at desc nulls last limit 1", [$w, $cut, $cut]);
            if ($cr) {
                $ev = PeopleRules::credentialEvaluation($cr->credential_type_id, $w, null, $cr->expires_on ? substr((string) $cr->expires_on, 0, 10) : null, $cut);
                $ok = $ev['reasons'] === [];
                $add('W7', "{$n}: fotocheck SST (al ".date('d/m/Y', strtotime($cut)).')', 'FOT', 'credentials', $cr->id, $ok ? 'included' : 'expired',
                    $ok ? null : 'A la fecha de corte el fotocheck no estaba habilitado: '.implode(', ', array_column($ev['reasons'], 'text')).'.', $w);
            }
            // M-PTR §11: permisos de trabajo de alto riesgo del periodo en los que participó (líder ejecutante o cuadrilla, incluido el vigía).
            $pw = (int) $one("select count(*) as n from work_permits where deleted_at is null and status in ('active', 'closed', 'expired', 'suspended') and valid_from::date between ? and ?
                                and (executor_leader_worker_id = ? or exists (select 1 from jsonb_array_elements(case when jsonb_typeof(crew) = 'array' then crew else '[]'::jsonb end) c
                                                                             where c->>'worker_id' = ?::text))", [$from, $to, $w, $w])->n;
            $add('W8', "{$n}: permisos de trabajo de alto riesgo en que participó ({$pw})", 'PTR', 'work_permits', null, $pw > 0 ? 'included' : 'not_applicable',
                $pw > 0 ? null : 'No participó en trabajos de alto riesgo con permiso en el periodo.', $w);
            // M-SUN §9 (paso 2) y M-CH5/M-SIM §11: charlas y simulacros en los que participó en el periodo (firmados o marcados presentes).
            $tk = (int) $one("select count(distinct a.safety_talk_id) as n from talk_attendances a join safety_talks t on t.id = a.safety_talk_id
                                where a.worker_id = ? and a.deleted_at is null and t.deleted_at is null and t.status = 'closed' and t.talk_on between ? and ?", [$w, $from, $to])->n;
            $add('W9', "{$n}: charlas de 5 minutos en que participó ({$tk})", 'CH5', 'talk_attendances', null, $tk > 0 ? 'included' : 'not_applicable',
                $tk > 0 ? null : 'No registra charlas en el periodo.', $w);
            $dp = (int) $one("select count(distinct p.drill_id) as n from drill_participants p join drills d on d.id = p.drill_id
                                where p.worker_id = ? and p.attended and p.deleted_at is null and d.deleted_at is null and d.status in ('executed', 'evaluated', 'closed')
                                  and (coalesce(d.executed_at, d.scheduled_at) at time zone 'America/Lima')::date between ? and ?", [$w, $from, $to])->n;
            $add('W10', "{$n}: simulacros en que participó ({$dp})", 'SIM', 'drill_participants', null, $dp > 0 ? 'included' : 'not_applicable',
                $dp > 0 ? null : 'No registra participación en simulacros en el periodo.', $w);
            // M-SUN §9 (paso 2) y M-SCT: SCTR del periodo, solo si su puesto o su sede exigen SCTR (actividad de riesgo, Anexo 5).
            $needsSctr = (bool) $one('select (coalesce((select requires_sctr from positions where id = ?), false) or coalesce((select requires_sctr from sites where id = ?), false)) as r',
                [$worker->current_position_id, $worker->current_site_id])->r;
            if ($needsSctr) {
                $cov = $one("select c.id, c.covered_until from sctr_coverages c where c.worker_id = ? and c.deleted_at is null and c.status = 'covered'
                               and c.covered_from <= ? and c.covered_until >= ? order by c.covered_until desc limit 1", [$w, $to, $from]);
                $add('W11', "{$n}: SCTR del periodo", 'SCT', 'sctr_coverages', $cov?->id, $cov ? 'included' : 'missing',
                    $cov ? null : 'No tiene constancia de SCTR que cubra el periodo.', $w);
            }
        }

        // SCR-SUN-04: las exclusiones con motivo y el orden manual se conservan al volver a armar el expediente.
        $prev = [];
        foreach (DB::select("select section_code, worker_id, status, exclusion_reason, sort_order, manual_sort, source_id, approved_by, approved_at from dossier_items
                              where dossier_id = ? and deleted_at is null and source_type is distinct from 'manual'", [$dossier]) as $p) {
            $prev[$p->section_code.'|'.$p->worker_id] = $p;
        }
        // RN-SUN-07: la constancia de aptitud (W3) entra solo con la aprobación del médico ocupacional; la aprobación se conserva
        // al volver a armar mientras sea la misma aptitud (una aptitud nueva vuelve a pedirla).
        foreach ($items as &$it) {
            $it['medical'] = $it['code'] === 'W3';
            $it['approved_by'] = null;
            $it['approved_at'] = null;
            if ($it['medical'] && $it['status'] === 'included') {
                $p = $prev['W3|'.$it['worker_id']] ?? null;
                if ($p && $p->approved_by && $p->source_id === $it['id']) {
                    [$it['approved_by'], $it['approved_at']] = [$p->approved_by, $p->approved_at];
                } else {
                    $it['status'] = 'pending_approval';
                    $it['gap'] = 'Pendiente de aprobación del médico ocupacional para incluir la constancia de aptitud.';
                }
            }
        }
        unset($it);
        // Las evidencias manuales (archivos que subió la persona) se conservan al volver a armar.
        // RN-SUN-05 y §9: cada armado es una versión nueva del expediente; los ítems de la versión anterior se archivan (quedan
        // con su número de versión y su copia congelada) y las evidencias manuales pasan a la nueva.
        $version = (int) DB::selectOne('update inspection_dossiers set version_number = version_number + 1 where id = ? returning version_number', [$dossier])->version_number;
        DB::update("update dossier_items set deleted_at = now() where dossier_id = ? and deleted_at is null and source_type is distinct from 'manual'", [$dossier]);
        DB::update("update dossier_items set dossier_version = ? where dossier_id = ? and deleted_at is null and source_type = 'manual'", [$version, $dossier]);
        foreach ($items as $k => $it) {
            $p = $prev[$it['code'].'|'.$it['worker_id']] ?? null;
            $excluded = $p && $p->status === 'excluded';
            // RN-SUN-05: copia congelada de cada ítem con su huella: el registro de origen tal como estaba, o el contenido del
            // punto (título, estado y brecha) cuando no tiene un registro único. El PDF, el ZIP y la vista del inspector la leen.
            $snap = self::snapshot($it['table'] ?? null, $it['id'] ?? null);
            if ($snap[0] === null) {
                $j = json_encode(['item' => ['title' => $it['title'], 'status' => $it['status'], 'gap' => $it['gap'], 'module' => $it['module'], 'table' => $it['table']]], JSON_UNESCAPED_UNICODE);
                $snap = [$j, hash('sha256', $j)];
            }
            DB::insert(
                'insert into dossier_items (company_id, dossier_id, worker_id, section_code, register_type, title, source_module, source_type, source_id, status, gap_description, sort_order,
                        exclusion_reason, manual_sort, snapshot, snapshot_hash, frozen_at, dossier_version, is_medical_certificate, approved_by, approved_at, created_by, updated_by)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, now(), ?, ?, ?, ?, ?, ?)',
                [$d->company_id, $dossier, $it['worker_id'], $it['code'], $it['register_type'], mb_substr($it['title'], 0, 300), $it['module'], $it['table'], $it['id'], $excluded ? 'excluded' : $it['status'], $it['gap'],
                    $p && $p->manual_sort ? (int) $p->sort_order : $k + 1, $excluded ? $p->exclusion_reason : null, $p && $p->manual_sort ? 'true' : 'false',
                    $snap[0], $snap[1], $version, $it['medical'] ? 'true' : 'false', $it['approved_by'], $it['approved_at'], $userId, $userId]
            );
        }
        // Lo excluido con motivo no cuenta como brecha (sigue en el índice con su motivo).
        $gaps = array_values(array_filter($items, fn ($i) => in_array($i['status'], self::GAP_STATUSES, true)
            && ! (($prev[$i['code'].'|'.$i['worker_id']] ?? null)?->status === 'excluded')));
        DB::update("update inspection_dossiers set status = 'ready', gaps = ?::jsonb, built_at = now() where id = ?",
            [json_encode(array_map(fn ($g) => ['code' => $g['code'], 'title' => $g['title'], 'gap' => $g['gap']], $gaps), JSON_UNESCAPED_UNICODE), $dossier]);

        $items = array_map(fn ($i) => array_diff_key($i, ['medical' => 1, 'approved_by' => 1, 'approved_at' => 1]), $items);

        return ['items' => $items, 'gaps' => count($gaps), 'total' => count($items), 'version' => $version];
    }

    /** Recalcula las brechas del expediente después de revisar un ítem (sin volver a armarlo); el estado no cambia. */
    public static function refreshGaps(string $dossier): void
    {
        $gaps = DB::select('select section_code as code, title, gap_description as gap from dossier_items where dossier_id = ? and deleted_at is null
                              and status = any(?::text[]) order by sort_order', [$dossier, '{'.implode(',', self::GAP_STATUSES).'}']);
        DB::update('update inspection_dossiers set gaps = ?::jsonb where id = ?', [json_encode($gaps, JSON_UNESCAPED_UNICODE), $dossier]);
    }

    /**
     * GET /sun/dossiers/{id}/versions — RN-SUN-05 y §9: versiones del expediente (cada armado) con su fecha, quién lo armó, sus
     * ítems y brechas. Los ítems de versiones anteriores se conservan archivados con su copia congelada.
     */
    public function versions(string $dossier): JsonResponse
    {
        $d = Str::isUuid($dossier) ? DB::selectOne('select id, version_number from inspection_dossiers where id = ? and deleted_at is null', [$dossier]) : null;
        if (! $d) {
            throw ApiProblem::notFound('El expediente no existe o es de otra empresa.');
        }
        $rows = DB::select(
            "select i.dossier_version as version, min(i.created_at) as built_at, max(u.full_name) as built_by, count(*) as items,
                    count(*) filter (where i.status = any(?::text[])) as gaps, bool_and(i.deleted_at is null) as current
               from dossier_items i left join users u on u.id = i.created_by
              where i.dossier_id = ? and i.dossier_version is not null and i.source_type is distinct from 'manual'
              group by i.dossier_version order by i.dossier_version desc", ['{'.implode(',', self::GAP_STATUSES).'}', $dossier]);

        return response()->json(['data' => ['current' => (int) $d->version_number, 'versions' => array_map(fn ($r) => ['version' => (int) $r->version, 'built_at' => $r->built_at,
            'built_by' => $r->built_by, 'items' => (int) $r->items, 'gaps' => (int) $r->gaps, 'current' => (bool) $r->current], $rows)]]);
    }

    /**
     * RN-SUN-05: lo que se muestra de la copia congelada de un ítem (PDF, vista del inspector): los campos del registro de origen
     * tal como estaban al armar, con sus nombres en español; sin identificadores internos ni campos cifrados. RN-SUN-07: de la
     * constancia de aptitud solo la aptitud y su vigencia.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function frozenFields(object $item): array
    {
        $snap = is_string($item->snapshot ?? null) ? json_decode($item->snapshot, true) : null;
        if (! is_array($snap) || isset($snap['item'])) {
            return [];
        }
        $res = $item->source_type ? (Registry::data()['resources'][$item->source_type] ?? null) : null;
        if (! $res) {
            return [];
        }
        $only = ! empty($item->is_medical_certificate) ? ['status', 'valid_until'] : null;
        $out = [];
        foreach ($res['fields'] as $f) {
            $v = $snap[$f['name']] ?? null;
            if ($v === null || $v === '' || ! empty($f['encrypted']) || in_array($f['type'], ['ref', 'refs', 'file', 'json'], true) || is_array($v)
                || ($only !== null && ! in_array($f['name'], $only, true))) {
                continue;
            }
            if ($f['type'] === 'enum') {
                $v = collect($f['options'] ?? [])->firstWhere('value', $v)['label'] ?? $v;
            } elseif ($f['type'] === 'bool') {
                $v = $v ? 'Sí' : 'No';
            } elseif ($f['type'] === 'date' && is_string($v)) {
                $v = date('d/m/Y', strtotime($v));
            } elseif (in_array($f['type'], ['datetime', 'timestamp'], true) && is_string($v)) {
                $v = date('d/m/Y H:i', strtotime($v));
            }
            $out[] = ['label' => (string) $f['label'], 'value' => mb_substr((string) $v, 0, 500)];
            if (count($out) >= 15) {
                break;
            }
        }

        return $out;
    }

    /**
     * RN-SUN-05: archivos del ítem según su copia congelada (no según el registro actual), sin archivos médicos.
     *
     * @return list<object{id: string, bucket: string, object_key: string, original_name: string, mime_type: ?string}>
     */
    public static function frozenFiles(object $item): array
    {
        $ids = [];
        if ($item->source_type === 'manual' && $item->file_id) {
            $ids[] = $item->file_id;
        }
        $snap = is_string($item->snapshot ?? null) ? json_decode($item->snapshot, true) : null;
        foreach (DossierZip::FILE_COLUMNS[$item->source_type] ?? [] as $c) {
            if (is_array($snap) && is_string($snap[$c] ?? null) && Str::isUuid($snap[$c])) {
                $ids[] = $snap[$c];
            }
        }
        $out = [];
        foreach (array_unique($ids) as $fid) {
            if ($f = DB::selectOne('select id, bucket, object_key, original_name, mime_type from files where id = ? and deleted_at is null and not is_medical', [$fid])) {
                $out[] = $f;
            }
        }

        return $out;
    }

    private function badWorker(): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'El trabajador no existe en esta empresa.', ['errors' => ['worker_ids' => ['El trabajador no existe en esta empresa.'], 'worker_id' => ['El trabajador no existe en esta empresa.']]]);
    }

    /**
     * RN-SUN-05: copia congelada del registro de origen con su huella SHA-256. Solo tablas de esta base (los datos médicos
     * viven aparte y no se copian). @return array{0: ?string, 1: ?string}
     */
    public static function snapshot(?string $table, ?string $id): array
    {
        if (! $table || ! $id || ! preg_match('/^[a-z_]+$/', $table) || ! Str::isUuid($id)
            || ! DB::selectOne("select 1 as ok from information_schema.columns where table_schema = 'public' and table_name = ? and column_name = 'id'", [$table])) {
            return [null, null];
        }
        $row = DB::selectOne('select (to_jsonb(t) - \'updated_at\' - \'updated_by\')::text as j from "'.$table.'" t where t.id = ?', [$id]);
        if (! $row) {
            return [null, null];
        }

        return [$row->j, hash('sha256', $row->j)];
    }
}
