<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Auth\Scope;
use App\Core\Auth\SupportPrivacy;
use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\RichText;
use App\Core\Tenancy\CompanyContext;
use App\Modules\API\Webhooks;
use App\Modules\CTR\ContractorStatus;
use App\Modules\DSH\Services\KpiService;
use App\Modules\ING\GateController;
use App\Modules\NOT\FichaEvents;
use App\Modules\OFF\Services\SyncService;
use App\Modules\PSE\SectorPacks;
use App\Modules\REC\Rules\RecordRules;
use App\Modules\SUS\Services\PlanLimits;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Motor de registros de los módulos SST: listar, ver, crear, editar y archivar
 * cualquier tabla del catálogo (Registry) de la empresa activa.
 *
 * - Todo corre en la conexión de la app dentro de la transacción de SetTenantContext:
 *   RLS limita cada consulta a la empresa activa (y a los registros globales en tablas híbridas).
 * - Los nombres de tablas y columnas salen solo del catálogo, nunca de la petición.
 * - Los campos [CIFRADO EN APLICACIÓN] se guardan cifrados y solo se descifran con permiso de edición.
 * - Cada cambio queda en audit_logs.
 */
final class RecordsService
{
    public const PER_PAGE = 25;

    /**
     * Rol «trabajador»: en estos módulos solo ve sus propios registros (salud, capacitaciones, EPP, fotocheck, legajo).
     * Ley 29733 y Ley 29783 art. 71: los datos de salud y personales de un trabajador no se muestran a sus compañeros.
     */
    private const SELF_ONLY_MODULES = ['EMO', 'DES', 'VUL', 'VMD', 'CAP', 'FOT', 'EPP', 'TRB', 'CH5', 'AUL', 'SCT'];

    /** Tablas que el trabajador solo consulta: no registra su propia asistencia ni su nota. */
    private const WORKER_READ_ONLY = ['training_attendances', 'training_evaluations', 'training_certificates', 'fitness_status', 'medical_exam_orders', 'credentials', 'ppe_deliveries',
        // Resultados del aula: los escribe el reproductor del curso (AulController), nunca el alumno a mano.
        'quiz_attempts', 'course_enrollments', 'learning_activity_sessions', 'completion_commitments'];

    /**
     * Ethical hacking (BOLA): el trabajador y el participante externo solo ven y tocan SUS filas en estas tablas, en
     * cualquier módulo (lista, detalle, edición y archivo). :me = su usuario, :w = su trabajador. Las tablas comunes
     * (cursos, procedimientos, IPERC, charlas, elecciones) siguen visibles como antes.
     */
    private const OWN_ROWS = [
        'worker' => [
            'workers' => 't.id = :w or t.user_id = :me',
            'worker_id' => ['worker_assignments', 'worker_documents', 'worker_consents', 'arco_requests', 'absences', 'fitness_status', 'medical_exam_orders',
                'ppe_deliveries', 'credentials', 'training_attendances', 'training_certificates', 'training_evaluations', 'talk_attendances', 'drill_participants',
                'ats_participants', 'risst_deliveries', 'ergonomic_assessments', 'course_recommendations', 'event_people', 'bulk_import_rows'],
            'course_enrollments' => 't.worker_id = :w or t.user_id = :me',
            'devices' => 't.worker_id = :w or t.user_id = :me',
            'sync_batches' => 't.user_id = :me',
            'sync_conflicts' => 't.created_by = :me',
            'bulk_imports' => 't.created_by = :me',
            'enrollment' => ['quiz_attempts', 'learning_activity_sessions', 'completion_commitments'],
            'notifications' => 't.recipient_user_id = :me or t.recipient_worker_id = :w',
            'notification_deliveries' => 't.notification_id in (select n.id from notifications n where n.recipient_user_id = :me or n.recipient_worker_id = :w)',
            'user_notification_prefs' => 't.user_id = :me',
            'signatures' => 't.signer_user_id = :me or t.signer_worker_id = :w',
            'signature_requests' => 't.signer_user_id = :me or t.signer_worker_id = :w',
            'document_acknowledgements' => 't.user_id = :me or t.worker_id = :w',
            'sst_events' => 't.reporter_user_id = :me or t.created_by = :me',
            'event_notifications' => 't.responsible_user_id = :me or t.created_by = :me',
            'substandard_reports' => 't.reporter_user_id = :me or t.reporter_worker_id = :w or t.created_by = :me',
        ],
        'external_learner' => [
            'external_learners' => 't.user_id = :me',
            'orders' => 't.external_learner_id in (select x.id from external_learners x where x.user_id = :me)',
            'order_items' => 't.order_id in (select o.id from orders o join external_learners x on x.id = o.external_learner_id where x.user_id = :me)',
            'sales_documents' => 't.order_id in (select o.id from orders o join external_learners x on x.id = o.external_learner_id where x.user_id = :me)',
            'license_assignments' => 't.external_learner_id in (select x.id from external_learners x where x.user_id = :me) or t.course_license_id in (select l.id from course_licenses l where l.manager_user_id = :me)',
            'course_licenses' => 't.manager_user_id = :me',
            'course_enrollments' => 't.user_id = :me',
            'enrollment' => ['quiz_attempts', 'learning_activity_sessions', 'completion_commitments'],
            'course_recommendations' => 'false',
            'signatures' => 't.signer_user_id = :me',
            'notifications' => 't.recipient_user_id = :me',
            'user_notification_prefs' => 't.user_id = :me',
        ],
    ];

    /** Etiquetas compuestas para tablas cuya columna de nombre no identifica a la persona o registro ({a} = alias). */
    private const LABEL_SQL = [
        // Qué mide y cada cuánto (ESC-POL-04).
        'kpi_definitions' => "concat({a}.name, ' · ', case {a}.granularity when 'daily' then 'diario' when 'monthly' then 'mensual' when 'quarterly' then 'trimestral' else 'anual' end, case when {a}.unit <> '' then ', en ' || {a}.unit end)",
        'contractor_workers' => "concat_ws(' ', {a}.first_name, {a}.paternal_last_name, case when {a}.document_last4 is not null then '· ****' || {a}.document_last4 end)",
        'sctr_policies' => "concat_ws(' · ', case {a}.coverage_kind when 'health' then 'Salud' when 'pension' then 'Pensión' end, {a}.insurer_name, {a}.policy_number)",
        'committee_meetings' => "concat('Sesión N.° ', {a}.number, ' · ', case {a}.meeting_type when 'ordinary' then 'Ordinaria' when 'extraordinary' then 'Extraordinaria' else {a}.meeting_type end)",
        'iperc_versions' => "concat('Versión ', {a}.version_number, case {a}.status when 'current' then ' (vigente)' when 'draft' then ' (borrador)' when 'obsolete' then ' (obsoleta)' else '' end)",
        'iperc_rows' => "concat('Fila ', {a}.row_number, ' · ', coalesce({a}.task, {a}.activity, ''), ' · ', coalesce({a}.hazard, ''))",
        'access_events' => "concat(to_char({a}.occurred_at at time zone 'America/Lima', 'DD/MM/YYYY HH24:MI'), ' · ', case {a}.direction when 'in' then 'Ingreso' when 'out' then 'Salida' else {a}.direction end)",
    ];

    /**
     * M-ACT RN-ACT-08: la identidad de quien reporta (nombre/contacto, trabajador o usuario) solo la ven los roles SST.
     * Para los demás se devuelve vacía y marcada en «_reserved»; la interfaz la muestra como «Reservado».
     */
    public const RESERVED_FIELDS = ['substandard_reports' => ['reporter_contact', 'reporter_worker_id', 'reporter_user_id']];

    public const SST_ROLES = ['sst_manager', 'sst_supervisor', 'consultant'];

    /**
     * docs/05 §2 nivel «A» y la tabla de permisos de cada ficha: pasar el registro a estos estados es aprobar y exige
     * «<módulo>.<tabla>.approve», no basta poder editar (M-PET RN-PET-02, M-INV, M-MOC, M-MAG). El plan, el PASST, el programa
     * de capacitación y el RISST no van aquí (M-LBA y M-MAP sí: los aprueba el comité o el supervisor, y hoy también el Jefe SST; la cuenta puede quitárselo con un rol personalizado): los aprueba el comité en sesión o el supervisor con su firma, y quien lo registra
     * debe citar esa sesión o tener esa firma (ImprovementRules, ProgramRules, DocsFieldRules).
     */
    public const APPROVAL_STATES = [
        'procedure_versions' => ['approved'], 'investigations' => ['approved'], 'change_requests' => ['approved'], 'measurements' => ['approved'], 'baseline_assessments' => ['approved'], 'risk_maps' => ['approved'], 'sst_objectives' => ['approved'],
        // M-CTR §3: acreditar al contratista lo decide quien tiene ctr.contractor_accreditations.approve (Jefe SST); quien solo edita no acredita.
        'contractor_accreditations' => ['accredited'],
    ];

    /**
     * Estados con los que puede nacer un registro que sigue un proceso. Los demás se alcanzan con los botones del registro, que
     * revisan lo que falta: así nadie crea una investigación ya cerrada o un documento ya vigente. Las tablas que no están aquí
     * fijan su estado inicial en sus propias reglas o no siguen un proceso.
     */
    public const START_STATES = [
        'investigations' => ['open'], 'baseline_assessments' => ['draft'], 'committees' => ['forming'], 'committee_meetings' => ['scheduled', 'held'],
        'documents' => ['draft'], 'trainings' => ['draft', 'scheduled'], 'inspections' => ['scheduled', 'in_progress'],
        'contractor_documents' => ['pending', 'submitted'], 'contractor_accreditations' => ['draft', 'submitted'],
    ];

    /** M-COM RN-COM-02 a 06: padrón, votos y resultados solo los mueve el proceso electoral (COM/ElectionController), nunca un formulario. */
    public const PROCESS_ONLY = ['elections', 'election_candidates'];

    private static function assertNotProcessOnly(array $res): void
    {
        if (in_array($res['table'], self::PROCESS_ONLY, true)) {
            throw new ApiProblem(409, 'conflict', 'Se hace desde la elección', 'La elección, sus candidatos y sus votos se manejan en Comité SST › Elección, no desde esta lista.');
        }
    }

    private function assertStartState(array $res, ?string $status): void
    {
        $start = self::START_STATES[$res['table']] ?? null;
        if ($start === null || $status === null || in_array($status, $start, true)) {
            return;
        }
        $names = array_column(Registry::field($res, 'status')['options'] ?? [], 'label', 'value');
        $msg = 'Un registro nuevo empieza como «'.implode('» o «', array_map(fn ($x) => $names[$x] ?? $x, $start)).'». Después se cambia con los botones del registro.';
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['status' => [$msg]]]);
    }

    /**
     * M-FIR RN-FIR-03: campos que acompañan a una transición de estado y no cuentan como edición del registro firmado
     * (tabla => «origen>destino», con * para cualquier origen => campos). M-PTR RN-PTR-06: suspender con su motivo y reanudar con la nueva medición de gases.
     */
    private const TRANSITION_FIELDS = [
        'work_permits' => ['*>suspended' => ['suspended_reason'], 'suspended>active' => ['gas_measurements', 'activated_at']],
    ];

    /** Campos de la tabla que el rol activo no puede ver (ni filtrar ni cambiar). */
    public static function reservedFields(string $table): array
    {
        if ($health = SupportPrivacy::hiddenFields($table)) {
            return $health;
        }
        $fields = self::RESERVED_FIELDS[$table] ?? [];
        if ($fields === [] || in_array(app(CompanyContext::class)->roleCode, self::SST_ROLES, true)) {
            return [];
        }

        return $fields;
    }

    /** Cifrado de los campos [CIFRADO EN APLICACIÓN]: el mismo para el motor de registros y las altas directas (QR, WhatsApp). */
    public static function encryptValue(string $v): string
    {
        return FieldCipher::encrypt($v);
    }

    /** Descifra un campo cifrado; null si no se puede (valor dañado o con otra clave). */
    public static function decryptValue(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        try {
            return FieldCipher::decrypt($v);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function labelSql(string $table, string $alias): ?string
    {
        return isset(self::LABEL_SQL[$table]) ? str_replace('{a}', $alias, self::LABEL_SQL[$table]) : null;
    }

    /**
     * Administrador de contratista (contractor_admin): solo ve y toca lo de SU contratista (membership_scopes
     * «contractor»). Tablas con contractor_id → solo las suyas; la tabla de contratistas → solo su fila; los requisitos
     * (catálogo de lo que se exige) se leen; cualquier otra tabla queda vacía para este rol.
     */
    private function contractorScope(array $res): ?array
    {
        if (app(CompanyContext::class)->roleCode !== 'contractor_admin') {
            return null;
        }
        $cid = ContractorStatus::scopedContractorId();
        if (! $cid) {
            return ['false', []];
        }
        if ($res['table'] === 'contractors') {
            return ['t.id = ?', [$cid]];
        }
        if (in_array('contractor_id', array_column($res['fields'], 'name'), true)) {
            return ['t.contractor_id = ?', [$cid]];
        }

        return $res['table'] === 'contractor_requirements' ? null : ['false', []];
    }

    /**
     * Condición «solo lo suyo» para el rol trabajador o el contratista; para los demás, el alcance por sede/área de la
     * membresía (App\Core\Auth\Scope: docs/03 §3, M-USR criterio 4). null si no aplica.
     */
    private function selfScope(array $res): ?array
    {
        if ($c = $this->contractorScope($res)) {
            return $c;
        }
        $ctx = app(CompanyContext::class);
        if ($own = self::ownRows($res['table'], $ctx)) {
            return $own;
        }
        if ($ctx->roleCode !== 'worker' || ! in_array($res['module'], self::SELF_ONLY_MODULES, true)
            || ! in_array('worker_id', array_column($res['fields'], 'name'), true)) {
            return Scope::condition($res['table'], 't');
        }
        $worker = DB::selectOne('select worker_id from memberships where id = ?', [$ctx->membershipId])?->worker_id;

        return $worker ? ['t.worker_id = ?', [$worker]] : ['false', []];
    }

    /**
     * Ethical hacking: el administrador de contratista sube sus documentos y arma su acreditación, pero no los aprueba
     * ni se habilita a sí mismo: aprobar, acreditar, la aptitud médica y el permiso de ingreso los decide la empresa.
     */
    private function assertContractorFields(array $res, array $input, ?object $current): void
    {
        if (app(CompanyContext::class)->roleCode !== 'contractor_admin') {
            return;
        }
        $changes = fn (string $k) => array_key_exists($k, $input) && (string) ($input[$k] ?? '') !== (string) ($current->{$k} ?? '');
        $deny = fn () => throw ApiProblem::forbidden('Esta revisión la hace la empresa: como contratista no puedes aprobar, acreditar ni habilitar el ingreso.');
        $allowed = ['contractor_documents' => ['pending', 'submitted'], 'contractor_accreditations' => ['draft', 'submitted']][$res['table']] ?? null;
        if ($allowed !== null && $changes('status') && ! in_array($input['status'], $allowed, true)) {
            $deny();
        }
        // M-HOM: el proveedor solo responde su autoevaluación en borrador y la envía (puntajes y «enviada»); validarla
        // («completed»), aprobarla o volver a calificar después lo hacen SST y gerencia.
        if ($res['table'] === 'vendor_evaluations' && ($current === null || $current->status !== 'draft'
            || array_diff(array_keys($input), ['scores', 'status']) !== [] || ($changes('status') && $input['status'] !== 'submitted'))) {
            $deny();
        }
        if ($res['table'] === 'contractor_workers') {
            if ($current === null) {
                if (! in_array($input['emo_fitness'] ?? null, [null, '', 'pending', 'unknown'], true) || ! empty($input['emo_valid_until']) || filter_var($input['access_enabled'] ?? false, FILTER_VALIDATE_BOOL)) {
                    $deny();
                }
            } elseif ($changes('emo_fitness') || $changes('emo_valid_until') || ($changes('access_enabled') && filter_var($input['access_enabled'], FILTER_VALIDATE_BOOL) !== (bool) $current->access_enabled)
                || ($current->status === 'blocked' && $changes('status'))) {
                $deny();
            }
        }
    }

    /** Condición OWN_ROWS de la tabla para el rol actual (null si la tabla no es personal o el rol no se recorta). */
    private static function ownRows(string $table, CompanyContext $ctx): ?array
    {
        $map = self::OWN_ROWS[$ctx->roleCode] ?? null;
        if ($map === null) {
            return null;
        }
        $sql = $map[$table] ?? null;
        if ($sql === null && in_array($table, $map['worker_id'] ?? [], true)) {
            $sql = 't.worker_id = :w';
        }
        if ($sql === null && in_array($table, $map['enrollment'] ?? [], true)) {
            $sql = $ctx->roleCode === 'worker'
                ? 't.enrollment_id in (select e.id from course_enrollments e where e.worker_id = :w or e.user_id = :me)'
                : 't.enrollment_id in (select e.id from course_enrollments e where e.user_id = :me)';
        }
        if ($sql === null) {
            return null;
        }
        $me = (string) auth()->id();
        $w = str_contains($sql, ':w') ? DB::selectOne('select worker_id from memberships where id = ?', [$ctx->membershipId])?->worker_id : null;
        $bind = [];
        $sql = preg_replace_callback('/:(me|w)\b/', function ($m) use (&$bind, $me, $w) {
            $bind[] = $m[1] === 'me' ? $me : $w;

            return '?::uuid';
        }, $sql);

        return ['('.$sql.')', $bind];
    }

    /** Permisos del usuario sobre una tabla: read, create, update, delete. */
    public function abilities(array $res): array
    {
        $effective = Permissions::effective();
        $p = strtolower($res['module']).'.'.$res['table'].'.';
        $can = fn (string $a) => in_array($p.$a, $effective, true);

        $workerReadOnly = in_array(app(CompanyContext::class)->roleCode, ['worker', 'external_learner'], true) && in_array($res['table'], self::WORKER_READ_ONLY, true);

        $workerReadOnly = $workerReadOnly || in_array($res['table'], self::PROCESS_ONLY, true);

        return [
            'read' => $can('read'),
            'create' => $can('create') && ! $workerReadOnly,
            // M-ACR RN-ACR-06: la gerencia (acr.corrective_actions.approve) entra a editar solo para aprobar ampliaciones de plazo.
            // M-POL §4: la gerencia (pol.sst_objectives.approve) entra solo para aprobar el objetivo (PlanningRules limita qué cambia).
            'update' => ($can('update') || (in_array($res['table'], ['corrective_actions', 'sst_objectives'], true) && $can('approve'))) && ! $res['immutable'] && ! $workerReadOnly,
            'approve' => $can('approve'),
            'delete' => $can('delete') && ! $res['immutable'] && ! $workerReadOnly,
            'export' => $can('export') && (! $workerReadOnly || in_array($res['table'], self::PROCESS_ONLY, true)),
        ];
    }

    /** Aprobar (pasar a un estado de APPROVAL_STATES) exige el permiso «approve» del recurso. */
    private function assertCanApprove(array $res, ?string $to, ?string $from): void
    {
        if ($to === null || $to === $from || ! in_array($to, self::APPROVAL_STATES[$res['table']] ?? [], true)) {
            return;
        }
        if (! in_array(strtolower($res['module']).'.'.$res['table'].'.approve', Permissions::effective(), true)) {
            RoleHint::remember(strtolower($res['module']).'.'.$res['table'].'.approve');
            throw ApiProblem::forbidden('Tu rol no aprueba este registro: puedes prepararlo y enviarlo a revisión.');
        }
    }

    public function authorize(array $res, string $action): void
    {
        if (! ($this->abilities($res)[$action] ?? false)) {
            RoleHint::remember(strtolower($res['module']).'.'.$res['table'].'.'.$action);
            throw ApiProblem::forbidden($action === 'read'
                ? 'Tu rol no puede ver estos registros.'
                : 'Tu rol no puede hacer este cambio.');
        }
    }

    /** Lista paginada con búsqueda y filtros por opciones, referencias y sí/no. */
    public function list(array $res, array $query): array
    {
        [$select, $from] = $this->selectSql($res, forList: true);
        [$where, $bind] = $this->whereSql($res, $query);

        $page = max(1, (int) ($query['page'] ?? 1));
        $per = min(100, max(5, (int) ($query['per_page'] ?? self::PER_PAGE)));
        $total = (int) DB::selectOne("select count(*) as n {$from} {$where}", $bind)->n;
        $order = $res['updated_at'] ? 't.updated_at desc, t.id desc' : 't.id desc';
        $rows = DB::select("select {$select} {$from} {$where} order by {$order} limit {$per} offset ".(($page - 1) * $per), $bind);

        return [
            'data' => array_map(fn ($r) => $this->present($res, $r, forList: true), $rows),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'pages' => (int) max(1, ceil($total / $per))],
        ];
    }

    /**
     * docs/08 §6 «Enviar If-Match: <ETag>; si otro usuario cambió el registro → 409»: versión del registro = huella de sus campos
     * editables (los que calcula el sistema, como avances o puntajes, no cuentan: no generan conflictos falsos).
     *
     * @param  list<string>  $ids
     * @return array<string, string> id → versión
     */
    public static function rowVersions(array $res, array $ids): array
    {
        $ids = array_values(array_filter($ids, fn ($i) => Str::isUuid((string) $i)));
        $cols = array_values(array_filter($res['fields'], fn ($f) => empty($f['readonly']) && ! in_array($f['type'], ['source'], true)));
        if ($ids === [] || $cols === []) {
            return [];
        }
        // jsonb_build_object admite hasta 100 argumentos: se arma por tramos y se concatenan.
        $parts = [];
        foreach (array_chunk($cols, 45) as $chunk) {
            $parts[] = 'jsonb_build_object('.implode(', ', array_map(fn ($f) => "'".$f['name']."', t.\"".$f['name'].'"', $chunk)).')';
        }
        $out = [];
        foreach (DB::select('select t.id, md5(('.implode(' || ', $parts).')::text) as v from "'.$res['table'].'" t where t.id = any(?::uuid[])', ['{'.implode(',', $ids).'}']) as $r) {
            $out[$r->id] = $r->v;
        }

        return $out;
    }

    public static function rowVersion(array $res, string $id): ?string
    {
        return self::rowVersions($res, [$id])[$id] ?? null;
    }

    /** Valor de If-Match (ETag con o sin comillas y prefijo W/; «*» = cualquiera). */
    public static function ifMatch(?string $header): ?string
    {
        $v = trim((string) $header);
        if ($v === '' || $v === '*') {
            return null;
        }

        return trim((string) preg_replace('#^W/#', '', $v), '"');
    }

    public function find(array $res, string $id, bool $decrypt = false): array
    {
        $row = $this->row($res, $id);

        return $this->present($res, $row, decrypt: $decrypt);
    }

    /** true mientras se revisa una fila de Excel: corre todas las validaciones y reglas, y se detiene antes de guardar. */
    private bool $checking = false;

    /**
     * Revisa un alta (sin $id) o una edición con las mismas reglas que al guardar, sin dejar nada escrito. Si algo no
     * cumple lanza el mismo ApiProblem que lanzaría al guardar.
     */
    public function check(array $res, ?string $id, array $input): void
    {
        $this->checking = true;
        DB::beginTransaction();
        try {
            $id === null ? $this->create($res, $input) : $this->update($res, $id, $input);
        } finally {
            DB::rollBack();
            $this->checking = false;
        }
    }

    public function create(array $res, array $input): array
    {
        if (app(CompanyContext::class)->roleCode === 'contractor_admin') {
            $cid = ContractorStatus::scopedContractorId();
            if (! $cid || $res['table'] === 'contractors' || ! in_array('contractor_id', array_column($res['fields'], 'name'), true)) {
                throw ApiProblem::forbidden('Como contratista solo registras información de tu propia empresa.');
            }
            $input['contractor_id'] = $cid;
        }
        self::assertNotProcessOnly($res);
        $this->assertContractorFields($res, $input, null);
        $rules = RecordRules::for($res['table']);
        $input = AutoCode::fill($res, $input);
        if ($res['table'] === 'course_recommendations') {
            $input['dedupe_key'] ??= 'manual:'.Str::uuid();   // clave interna: no se pide en el formulario
        }
        $values = $this->validate($res, $input, creating: true);
        $this->assertStartState($res, $values['status'] ?? null);
        $this->assertCanApprove($res, $values['status'] ?? null, null);
        $extra = [];
        $rules?->prepare('create', $res, $values, null, $extra);
        // docs/03 §8: al llegar al límite del plan (trabajadores, sedes, puntos QR) no se crean más; lo existente sigue igual.
        if (($kind = PlanLimits::kindForTable($res['table'])) && PlanLimits::occupies($res['table'], $extra + $values)) {
            PlanLimits::assertCanCreate($kind);
        }
        $this->assertInScope($res, $extra + $values, null);
        $this->checkUniques($res, $values, null);
        if ($this->checking) {
            return [];
        }

        $ctx = app(CompanyContext::class);
        $user = (string) auth()->id();
        $cols = ['company_id'];
        $exprs = ['?'];
        $bind = [$ctx->companyId];
        if ($res['stamps']) {
            $cols[] = 'created_by';
            $exprs[] = '?';
            $bind[] = $user;
        }
        if ($res['updated_by'] ?? $res['stamps']) {
            $cols[] = 'updated_by';
            $exprs[] = '?';
            $bind[] = $user;
        }
        foreach ($this->writeParts($res, $values, $extra) as [$col, $expr, $b]) {
            $cols[] = $col;
            $exprs[] = $expr;
            array_push($bind, ...$b);
        }

        $id = $this->guard(fn () => DB::selectOne(
            'insert into "'.$res['table'].'" ('.implode(', ', array_map(fn ($c) => '"'.$c.'"', $cols)).') values ('.implode(', ', $exprs).') returning id',
            $bind
        )->id);

        $rules?->after('create', $res, $id, $values, null);
        FichaEvents::after('create', $res['table'], $id, $values, null);
        $this->audit($res, 'create', $id, $this->auditable($res, $values));
        Webhooks::queue($res['table'], 'create', $id, $values);

        return $this->find($res, $id, decrypt: true) + ($rules?->reveal($res, $id) ?? []);
    }

    /** @param ?string $expectedVersion versión que la persona tenía al editar (If-Match o row_version): si cambió → 409 */
    public function update(array $res, string $id, array $input, ?string $expectedVersion = null): array
    {
        self::assertNotProcessOnly($res);
        $current = $this->row($res, $id);
        if ($expectedVersion !== null && $expectedVersion !== '') {
            // Bloquea la fila hasta terminar la escritura: nadie la cambia entre la comparación y el guardado.
            DB::selectOne('select 1 as ok from "'.$res['table'].'" where id = ? for update', [$id]);
            $now = self::rowVersion($res, $id);
            if ($now !== null && ! hash_equals($now, $expectedVersion)) {
                throw new ApiProblem(409, 'conflict', 'El registro cambió', 'Otra persona modificó este registro mientras lo editabas. Vuelve a abrirlo para ver los cambios y guarda de nuevo.',
                    ['current_version' => $now]);
            }
        }
        if ($res['hybrid'] && $current->company_id === null) {
            throw ApiProblem::forbidden('Este registro es del catálogo general de EscudoSST: no se puede editar. Crea uno propio.');
        }
        SectorPacks::assertEditable($res['table'], $id);
        $this->assertContractorFields($res, $input, $current);
        // docs/16 §6: un conflicto de sincronización sin resolver impide cerrar el registro.
        SyncService::assertNoOpenConflict($res['table'], $id, $input, (string) ($current->status ?? ''));
        $rules = RecordRules::for($res['table']);
        $values = $this->validate($res, $input, creating: false);
        $this->assertCanApprove($res, $values['status'] ?? null, $current->status ?? null);
        $extra = [];
        $rules?->prepare('update', $res, $values, $current, $extra);
        // Reactivar (p. ej. un trabajador cesado o una sede inactiva) ocupa un cupo del plan igual que crear.
        if (($kind = PlanLimits::kindForTable($res['table'])) && ! PlanLimits::occupies($res['table'], (array) $current)
            && PlanLimits::occupies($res['table'], $extra + $values + (array) $current)) {
            PlanLimits::assertCanCreate($kind);
        }
        $this->assertInScope($res, $extra + $values + (array) $current, $current);
        // M-FIR RN-FIR-03: con todas sus firmas completas el registro queda bloqueado (solo puede seguir su flujo de estados).
        // Los datos que pone el propio flujo de estados (quién aprobó, cuándo se publicó o cerró) no cuentan como edición.
        $stamps = ['approved_by', 'approved_at', 'published_at', 'closed_by', 'closed_at', 'obsoleted_at', 'effective_on'];
        // Los datos propios de una transición permitida tampoco: M-PTR RN-PTR-06, el permiso firmado siempre se puede suspender (con su
        // motivo) y reanudar (con la nueva medición de gases).
        $to = $values['status'] ?? null;
        $map = self::TRANSITION_FIELDS[$res['table']] ?? [];
        $transition = $to && $to !== ($current->status ?? null) ? ($map[($current->status ?? '').'>'.$to] ?? $map['*>'.$to] ?? []) : [];
        if (array_diff(array_keys($values), ['status', 'effective_on'], $transition) !== [] || array_diff(array_keys($extra), $stamps) !== []) {
            $this->assertNotFullySigned($res['table'], $id);
        }
        $this->checkUniques($res, $values, $current);
        if ($this->checking) {
            return [];
        }

        $sets = [];
        $bind = [];
        foreach ($this->writeParts($res, $values, $extra) as [$col, $expr, $b]) {
            $sets[] = '"'.$col.'" = '.$expr;
            array_push($bind, ...$b);
        }
        if ($sets === []) {
            return $this->find($res, $id, decrypt: true);
        }
        if ($res['updated_by'] ?? $res['stamps']) {
            $sets[] = 'updated_by = ?';
            $bind[] = (string) auth()->id();
        }
        $bind[] = $id;
        $this->guard(fn () => DB::update('update "'.$res['table'].'" set '.implode(', ', $sets).' where id = ?', $bind));

        $rules?->after('update', $res, $id, $values, $current);
        FichaEvents::after('update', $res['table'], $id, $values, $current);
        $this->audit($res, 'update', $id, $this->diff($res, $values, $current));
        Webhooks::queue($res['table'], 'update', $id, $values);

        return $this->find($res, $id, decrypt: true);
    }

    /**
     * Alcance por sede/área al escribir (docs/05 §2 «G: dentro de su alcance»): el registro actual debe estar en el alcance
     * (los de toda la empresa, sin sede ni área, no los modifica quien tiene alcance) y la sede/área que queda también.
     */
    private function assertInScope(array $res, array $row, ?object $current): void
    {
        $t = $res['table'];
        if (! Scope::restricted() || ! Scope::appliesTo($t) || $this->contractorScope($res) !== null) {
            return;
        }
        if ($current !== null && ($c = Scope::condition($t, 't', strict: true))
            && ! DB::selectOne("select 1 as ok from \"{$t}\" t where t.id = ? and {$c[0]}", array_merge([$current->id], $c[1]))) {
            throw ApiProblem::forbidden('Este registro es de toda la empresa o de una sede o área fuera de tu alcance: no puedes modificarlo.');
        }
        if ($t === 'sites') {
            if ($current === null) {
                throw ApiProblem::forbidden('Tu acceso está limitado a algunas sedes: no puedes crear sedes nuevas.');
            }

            return;
        }
        // Tabla hija (sin sede ni área propias): el registro padre elegido debe estar en el alcance.
        if ($t !== 'areas' && Scope::columns($t) === [null, null]) {
            if (! Scope::allowsParentOf($t, $row)) {
                $field = Scope::parent($t)[0];
                $msg = 'El registro elegido es de toda la empresa o de una sede o área fuera del alcance de tu acceso.';
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
            }

            return;
        }
        [$sc, $ac] = $t === 'areas' ? ['site_id', 'parent_area_id'] : Scope::columns($t);
        $site = $sc ? ($row[$sc] ?? null) : null;
        $area = $ac ? ($row[$ac] ?? null) : null;
        if (($t === 'areas' && $area === null && Scope::areaMode()) || ! Scope::allows($site, $area)) {
            $field = ($area !== null || ! $sc) && $ac ? $ac : $sc;
            $msg = $site === null && $area === null ? 'Elige una sede o un área de tu alcance.' : 'La sede o el área elegida está fuera del alcance de tu acceso.';
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
        }
    }

    /** RN-FIR-03: un registro con firmas pedidas y todas firmadas no se edita; se corrige con una versión o anexo. */
    private function assertNotFullySigned(string $table, string $id): void
    {
        if ($table === 'signature_requests') {
            return;
        }
        $s = DB::selectOne("select count(*) as n, count(*) filter (where status = 'signed') as signed from signature_requests
                             where subject_type = ? and subject_id = ? and deleted_at is null and status <> 'cancelled'", [$table, $id]);
        if ($s && (int) $s->n > 0 && (int) $s->n === (int) $s->signed) {
            throw new ApiProblem(409, 'invalid_transition', 'Registro firmado', 'El registro ya tiene todas sus firmas: no se edita. Para corregirlo crea una nueva versión o un anexo.');
        }
    }

    public function delete(array $res, string $id): void
    {
        self::assertNotProcessOnly($res);
        $current = $this->row($res, $id);
        if ($res['hybrid'] && $current->company_id === null) {
            throw ApiProblem::forbidden('Este registro es del catálogo general de EscudoSST: no se puede archivar.');
        }
        SectorPacks::assertEditable($res['table'], $id);
        $this->assertInScope($res, (array) $current, $current);
        RecordRules::for($res['table'])?->prepareDelete($res, $current);
        $this->assertNotFullySigned($res['table'], $id);

        $this->guard(fn () => $res['soft_delete']
            ? DB::update('update "'.$res['table'].'" set deleted_at = now()'.(($res['updated_by'] ?? $res['stamps']) ? ', updated_by = ?' : '').' where id = ?',
                ($res['updated_by'] ?? $res['stamps']) ? [(string) auth()->id(), $id] : [$id])
            : DB::delete('delete from "'.$res['table'].'" where id = ?', [$id]));

        RecordRules::for($res['table'])?->afterDelete($res, $current);
        $label = $res['label'] !== 'id' ? ($current->{$res['label']} ?? null) : null;
        $this->audit($res, 'delete', $id, ['label' => $label]);
    }

    /** Opciones para un campo de referencia: [{id, label}] de la tabla destino (RLS aplica). */
    public function options(array $res, string $fieldName, ?string $q, ?string $id = null, int $limit = 50): array
    {
        $f = Registry::field($res, $fieldName);
        if (! $f || ! in_array($f['type'], ['ref', 'refs'], true)) {
            throw ApiProblem::notFound('Ese campo no tiene opciones.');
        }
        $target = $f['ref'];

        if ($target === 'users') {
            $sql = "select u.id, u.full_name as label from users u
                      join memberships m on m.user_id = u.id and m.company_id = ? and m.deleted_at is null and m.status = 'active'
                     where u.deleted_at is null";
            $bind = [app(CompanyContext::class)->companyId];
            if (in_array(app(CompanyContext::class)->roleCode, ['contractor_admin', 'external_learner'], true)) {
                $sql .= ' and u.id = ?';   // no se les muestra el personal de la empresa
                $bind[] = (string) auth()->id();
            }
            $labelExpr = 'u.full_name';
            $alias = 'u';
        } else {
            $label = Registry::labelColumn($target) ?? 'id';
            $labelExpr = 'r."'.$label.'"::text';
            $code = Registry::has($target) && Registry::field(Registry::data()['resources'][$target], 'code') && $label !== 'code';
            if ($code) {
                $labelExpr = "concat_ws(' · ', r.\"code\", r.\"{$label}\")";
            }
            $labelExpr = self::labelSql($target, 'r') ?? $labelExpr;
            $sql = "select r.id, {$labelExpr} as label from \"{$target}\" r where true";
            $bind = [];
            $alias = 'r';
            if (Registry::softDelete($target)) {
                $sql .= ' and r.deleted_at is null';
            }
            // Catálogo híbrido: si la empresa tiene su propia copia (mismo código), se ofrece solo esa.
            $targetRes = Registry::data()['resources'][$target] ?? null;
            if ($targetRes && $targetRes['hybrid'] && Registry::field($targetRes, 'code')) {
                $sql .= " and not (r.company_id is null and exists (select 1 from \"{$target}\" o where o.company_id is not null and o.code = r.code"
                    .(Registry::softDelete($target) ? ' and o.deleted_at is null' : '').'))';
            }
            // Para registros nuevos no se ofrecen cesados (RN-TRB-07) ni sedes temporales ya terminadas (RN-TEN-07);
            // su historial sigue mostrando la etiqueta (búsqueda por id).
            if ($id === null && $target === 'workers') {
                $sql .= " and r.status <> 'terminated'";
            }
            if ($id === null && $target === 'iperc_rows') {
                $sql .= " and exists (select 1 from iperc_versions v where v.id = r.iperc_version_id and v.status = 'current' and v.deleted_at is null)";
            }
            // SCR-IPC-04: un control se vincula a EPP activos del catálogo, PETS activos y capacitaciones no anuladas.
            if ($id === null && $res['table'] === 'iperc_controls') {
                $sql .= match ($target) {
                    'ppe_items' => ' and r.is_active',
                    'procedures' => " and r.status = 'active'",
                    'trainings' => " and r.status <> 'cancelled'",
                    default => '',
                };
            }
            // ESC-POL-04: solo indicadores que el sistema ya calcula, con su unidad y cada cuánto se miden.
            if ($id === null && $target === 'kpi_definitions') {
                $sql .= " and r.id = any('{".implode(',', array_column(KpiService::available(), 'id'))."}'::uuid[])";
            }
            if ($id === null && $target === 'sites') {
                $sql .= " and not (coalesce(r.is_temporary, false) and r.ends_on < (now() at time zone 'America/Lima')::date)";
            }
            // Alcance por sede/área: para registros nuevos solo se ofrecen las sedes y áreas del alcance, y de las demás tablas
            // los registros que el usuario puede ver. La etiqueta de un valor ya guardado (búsqueda por id) se sigue mostrando.
            if ($id === null && ($c = Scope::condition($target, 'r', strict: in_array($target, ['sites', 'areas'], true)))) {
                $sql .= " and {$c[0]}";
                array_push($bind, ...$c[1]);
            }
            // Ethical hacking: el contratista, el trabajador y el participante externo solo ven como opciones las filas que
            // podrían ver en la lista de esa tabla (no los trabajadores de otro contratista ni el padrón completo).
            if ($id === null && $targetRes && ($c = $this->selfScope($targetRes + ['table' => $target]))
                && in_array(app(CompanyContext::class)->roleCode, ['contractor_admin', 'worker', 'external_learner'], true)) {
                $sql .= ' and '.preg_replace('/\bt\./', 'r.', $c[0]);
                array_push($bind, ...$c[1]);
            }
        }
        if ($id !== null) {
            if (! Str::isUuid($id)) {
                return [];
            }
            $sql .= " and {$alias}.id = ?";
            $bind[] = $id;
        } elseif ($q !== null && trim($q) !== '') {
            // SCR-ACC-01 y demás: a un trabajador también se le encuentra por DNI, número de fotocheck o el QR del fotocheck.
            $person = $target === 'workers' ? GateController::resolveCode(trim($q)) : null;
            if ($person && $person['type'] === 'worker') {
                $sql .= " and ({$labelExpr} ilike ? or {$alias}.id = ?)";
                array_push($bind, '%'.addcslashes(trim($q), '%_\\').'%', $person['id']);
            } else {
                $sql .= " and {$labelExpr} ilike ?";
                $bind[] = '%'.addcslashes(trim($q), '%_\\').'%';
            }
        }

        return array_map(fn ($r) => ['id' => $r->id, 'label' => (string) $r->label],
            DB::select($sql.' order by 2 limit '.$limit, $bind));
    }

    // ── Lectura ───────────────────────────────────────────────────────────────

    private function row(array $res, string $id): object
    {
        if (! Str::isUuid($id)) {
            throw ApiProblem::notFound('El registro no existe.');
        }
        [$select, $from] = $this->selectSql($res, forList: false);
        $scope = $this->selfScope($res);
        $row = DB::selectOne("select {$select} {$from} where t.id = ?".($res['soft_delete'] ? ' and t.deleted_at is null' : '').($scope ? " and {$scope[0]}" : ''),
            array_merge([$id], $scope[1] ?? []));
        if ($row === null) {
            throw ApiProblem::notFound('El registro no existe o es de otra empresa.');
        }

        return $row;
    }

    private function selectSql(array $res, bool $forList): array
    {
        $parts = ['t.id', 't.company_id'];
        if ($res['updated_at']) {
            $parts[] = 't.updated_at';
        }
        foreach ($res['fields'] as $f) {
            $c = $f['name'];
            // Los obligatorios (p. ej. el código) también viajan en la lista: la exportación a Excel los muestra.
            $exportable = ! empty($f['required']) && ! in_array($f['type'], ['json', 'file'], true) && ! RichText::isRichField($c);
            if ($forList && empty($f['list']) && ! $exportable && ! in_array($f['type'], ['enum', 'bool', 'ref'], true)) {
                continue;
            }
            if ($forList && ! empty($f['encrypted'])) {
                continue;
            }
            $parts[] = match ($f['type']) {
                'tags', 'refs' => "array_to_json(t.\"{$c}\") as \"{$c}\"",
                'time' => "to_char(t.\"{$c}\", 'HH24:MI') as \"{$c}\"",
                default => "t.\"{$c}\"",
            };
            if ($f['type'] === 'file') {
                $parts[] = "(select r.original_name from files r where r.id = t.\"{$c}\") as \"{$c}__label\"";
            }
            // Varias referencias (p. ej. puestos objetivo): sus nombres, en el orden guardado.
            if ($f['type'] === 'refs' && (! $forList || ! empty($f['list']) || $exportable)) {
                $target = $f['ref'];
                $label = $target === 'users' ? 'full_name' : (Registry::labelColumn($target) ?? 'id');
                $expr = self::labelSql($target, 'r') ?? "r.\"{$label}\"::text";
                $parts[] = "(select json_agg(json_build_object('id', r.id, 'label', {$expr}) order by array_position(t.\"{$c}\", r.id)) from \"{$target}\" r where r.id = any(t.\"{$c}\")) as \"{$c}__labels\"";
            }
            if ($f['type'] === 'ref' && (! $forList || ! empty($f['list']) || $exportable)) {
                $target = $f['ref'];
                $label = $target === 'users' ? 'full_name' : (Registry::labelColumn($target) ?? 'id');
                $expr = self::labelSql($target, 'r') ?? "r.\"{$label}\"::text";
                $parts[] = "(select {$expr} from \"{$target}\" r where r.id = t.\"{$c}\") as \"{$c}__label\"";
            }
        }

        return [implode(', ', $parts), 'from "'.$res['table'].'" t'];
    }

    private function whereSql(array $res, array $query): array
    {
        $where = [];
        $bind = [];
        if ($res['soft_delete']) {
            $where[] = 't.deleted_at is null';
        }
        $q = trim((string) ($query['q'] ?? ''));
        if ($q !== '') {
            $or = [];
            // RN-ACT-08: la búsqueda libre tampoco mira los campos que el rol no ve (como en filter()), para no deducirlos.
            $reserved = self::reservedFields($res['table']);
            foreach ($res['fields'] as $f) {
                if (in_array($f['type'], ['text', 'longtext'], true) && empty($f['encrypted']) && empty($f['nosearch']) && ! in_array($f['name'], $reserved, true)) {
                    $or[] = "t.\"{$f['name']}\" ilike ?";
                    $bind[] = '%'.addcslashes($q, '%_\\').'%';
                } elseif ($f['type'] === 'ref' && ($f['ref'] ?? null) === 'workers' && ! in_array($f['name'], $reserved, true)) {
                    // El trabajador se busca por su nombre, que es lo que muestra la lista (fotochecks, aptitudes, entregas…).
                    $or[] = "t.\"{$f['name']}\" in (select w.id from workers w where w.full_name ilike ?)";
                    $bind[] = '%'.addcslashes($q, '%_\\').'%';
                }
            }
            if ($or !== []) {
                $where[] = '('.implode(' or ', $or).')';
            }
        }
        foreach ((array) ($query['f'] ?? []) as $key => $value) {
            [$where, $bind] = $this->filter($res, (string) $key, $value, $where, $bind);
        }
        if (($query['own'] ?? null) === '1' && $res['hybrid']) {
            $where[] = 't.company_id is not null';
        }
        if ($scope = $this->selfScope($res)) {
            $where[] = $scope[0];
            array_push($bind, ...$scope[1]);
        }

        return [$where ? 'where '.implode(' and ', $where) : '', $bind];
    }

    /**
     * Un filtro de la lista. Formas (llegan como f[clave]=valor, p. ej. desde el tablero):
     *  - campo=valor             igualdad (opción, referencia, sí/no); «a,b» en opciones = cualquiera de ellas
     *  - campo__lt / __lte / __gt / __gte = valor   comparación en fechas y números; «today» es la fecha de hoy (Lima)
     *  - campo__null = 1 | 0     vacío o con valor
     *  - source_id=uuid          registros generados desde otro (acciones correctivas y similares)
     */
    private function filter(array $res, string $key, mixed $value, array $where, array $bind): array
    {
        if ($value === '' || $value === null || is_array($value)) {
            return [$where, $bind];
        }
        // RN-ACT-08: quien no ve la identidad del reportante tampoco puede deducirla filtrando por ella.
        if (in_array(preg_replace('/__(lt|lte|gt|gte|null)$/', '', $key), self::reservedFields($res['table']), true)) {
            return [$where, $bind];
        }
        $value = (string) $value;
        [$name, $op] = array_pad(explode('__', $key, 2), 2, null);
        if ($name === 'source_id' && $op === null && Registry::field($res, 'source_type') && Str::isUuid($value)) {
            $where[] = 't.source_id = ?';
            $bind[] = $value;

            return [$where, $bind];
        }
        $f = Registry::field($res, $name);
        if (! $f) {
            return [$where, $bind];
        }
        $col = "t.\"{$f['name']}\"";
        if ($op === 'null' && in_array($value, ['1', '0'], true)) {
            $where[] = $col.($value === '1' ? ' is null' : ' is not null');

            return [$where, $bind];
        }
        if (in_array($op, ['lt', 'lte', 'gt', 'gte'], true) && in_array($f['type'], ['date', 'datetime', 'int', 'number'], true)) {
            $sym = ['lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='][$op];
            if ($value === 'today' && in_array($f['type'], ['date', 'datetime'], true)) {
                $where[] = "{$col} {$sym} (now() at time zone 'America/Lima')::date";
            } elseif (in_array($f['type'], ['date', 'datetime'], true) ? (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) : is_numeric($value)) {
                $where[] = "{$col} {$sym} ?";
                $bind[] = $value;
            }

            return [$where, $bind];
        }
        if ($op !== null) {
            return [$where, $bind];
        }
        if ($f['type'] === 'enum') {
            $vals = array_values(array_intersect(explode(',', $value), array_column($f['options'], 'value')));
            if ($vals !== []) {
                $where[] = "{$col} in (".implode(',', array_fill(0, count($vals), '?')).')';
                array_push($bind, ...$vals);
            }
        } elseif ($f['type'] === 'ref' && Str::isUuid($value)) {
            $where[] = "{$col} = ?";
            $bind[] = $value;
        } elseif ($f['type'] === 'bool' && in_array($value, ['true', 'false', '1', '0'], true)) {
            $where[] = "{$col} = ?";
            $bind[] = in_array($value, ['true', '1'], true) ? 'true' : 'false';
        }

        return [$where, $bind];
    }

    private function present(array $res, object $row, bool $forList = false, bool $decrypt = false): array
    {
        $out = ['id' => $row->id, 'own' => $row->company_id !== null];
        $reserved = self::reservedFields($res['table']);
        if ($reserved !== []) {
            $out['_reserved'] = $reserved;
        }
        if (property_exists($row, 'updated_at')) {
            $out['updated_at'] = $row->updated_at;
        }
        // docs/16 §6: la versión del registro editable; la app la envía como base_version al editar sin señal.
        if (property_exists($row, 'version') && $row->version !== null) {
            $out['version'] = (int) $row->version;
        }
        foreach ($res['fields'] as $f) {
            $c = $f['name'];
            if (! property_exists($row, $c)) {
                continue;
            }
            $v = $row->{$c};
            if (! empty($f['encrypted']) && $v !== null) {
                $v = $decrypt ? self::decryptValue($v) : '••••';
            } elseif (in_array($f['type'], ['json', 'tags', 'refs'], true) && is_string($v)) {
                $v = json_decode($v, true);
            } elseif ($f['type'] === 'bool' && $v !== null) {
                $v = (bool) $v;
            } elseif (in_array($f['type'], ['int'], true) && $v !== null) {
                $v = (int) $v;
            } elseif ($f['type'] === 'number' && $v !== null) {
                $v = (float) $v;
            }
            // Ingresos antiguos con motivos médicos: fuera de la base médica se ven como «Requisito pendiente» (RN-ING-02).
            if ($c === 'deny_reasons' && $res['table'] === 'access_events' && is_array($v)
                && ! in_array(app(CompanyContext::class)->roleCode, ['occupational_doctor', 'health_staff'], true)) {
                $v = GateController::safeReasons($v);
            }
            if (in_array($c, $reserved, true)) {
                $out[$c] = null;
                if (property_exists($row, $c.'__label')) {
                    $out[$c.'__label'] = null;
                }

                continue;
            }
            $out[$c] = $v;
            if (property_exists($row, $c.'__label')) {
                $out[$c.'__label'] = $row->{$c.'__label'};
            }
            if (property_exists($row, $c.'__labels')) {
                $out[$c.'__labels'] = json_decode((string) $row->{$c.'__labels'}, true) ?? [];
            }
        }

        return $out;
    }

    // ── Escritura ─────────────────────────────────────────────────────────────

    /**
     * Valida la entrada contra el catálogo y la normaliza.
     *
     * @return array<string, mixed> solo los campos enviados (en edición) o todos los editables (en alta)
     */
    private function validate(array $res, array $input, bool $creating): array
    {
        $errors = [];
        $values = [];
        // RN-ACT-08: quien no ve la identidad del reportante no la cambia (en edición, esos campos se ignoran).
        $reserved = $creating ? [] : self::reservedFields($res['table']);
        foreach ($res['fields'] as $f) {
            $c = $f['name'];
            if (! empty($f['readonly']) || in_array($c, $reserved, true)) {
                continue;
            }
            $present = array_key_exists($c, $input);
            // Lo que no se envía no se toca: en una alta, la base pone su valor por defecto.
            if (! $present && (! $creating || empty($f['required']))) {
                continue;
            }
            $v = $present ? $input[$c] : null;
            if (is_string($v)) {
                $v = trim($v);
                if ($v === '') {
                    $v = null;
                }
            }
            if ($v === null) {
                if (! empty($f['required']) && ($creating || $present)) {
                    $errors[$c][] = "Completa «{$f['label']}».";
                }
                if ($present || $creating) {
                    $values[$c] = null;
                }

                continue;
            }
            $msg = $this->checkType($f, $v);
            if ($msg !== null) {
                $errors[$c][] = $msg;

                continue;
            }
            $values[$c] = $v;
        }
        if ($creating) {
            // En alta, los campos opcionales sin valor no se envían: la base pone su valor por defecto.
            $values = array_filter($values, fn ($v, $c) => $v !== null || ! empty(Registry::field($res, $c)['required']), ARRAY_FILTER_USE_BOTH);
        }
        if ($errors !== []) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Hay campos por corregir.', ['errors' => $errors]);
        }

        // Referencias: deben existir y ser visibles para la empresa (RLS).
        foreach ($values as $c => &$v) {
            $f = Registry::field($res, $c);
            if ($f['type'] === 'ref' && $v !== null && ! $this->refExists($f['ref'], $v)) {
                $errors[$c][] = "El valor elegido en «{$f['label']}» no existe.";
            }
            if ($f['type'] === 'refs' && is_array($v)) {
                foreach ($v as $one) {
                    if (! $this->refExists($f['ref'], $one)) {
                        $errors[$c][] = "Uno de los valores elegidos en «{$f['label']}» no existe.";
                        break;
                    }
                }
            }
        }
        unset($v);
        if ($errors !== []) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'Hay campos por corregir.', ['errors' => $errors]);
        }

        return $values;
    }

    private function checkType(array $f, mixed &$v): ?string
    {
        $label = $f['label'];
        switch ($f['type']) {
            case 'text':
            case 'longtext':
                if (! is_string($v) && ! is_numeric($v)) {
                    return "«{$label}» debe ser texto.";
                }
                $v = (string) $v;
                $max = $f['max'] ?? ($f['type'] === 'text' ? 500 : 20000);
                // Columnas con editor tipo Word (*_html y política de reembolso): se guarda solo HTML seguro y el límite
                // se mide en texto visible.
                if ($f['type'] === 'longtext' && RichText::isRichField((string) ($f['name'] ?? ''))) {
                    $v = RichText::clean($v);
                    if (mb_strlen($v) > max($max * 4, 400000) || RichText::textLength($v) > $max) {
                        return "«{$label}» admite hasta {$max} caracteres.";
                    }

                    return null;
                }
                if (mb_strlen($v) > $max) {
                    return "«{$label}» admite hasta {$max} caracteres.";
                }

                return null;
            case 'int':
                if (filter_var($v, FILTER_VALIDATE_INT) === false) {
                    return "«{$label}» debe ser un número entero.";
                }
                $v = (int) $v;

                return $v < -2147483648 || $v > 2147483647 ? "«{$label}» está fuera de rango." : null;
            case 'number':
                if (! is_numeric($v)) {
                    return "«{$label}» debe ser un número.";
                }
                $v = (float) $v;

                return null;
            case 'bool':
                $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($b === null) {
                    return "«{$label}» debe ser sí o no.";
                }
                $v = $b;

                return null;
            case 'date':
                return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))
                    ? null : "«{$label}» debe ser una fecha válida.";
            case 'datetime':
                return is_string($v) && strtotime($v) !== false ? null : "«{$label}» debe ser una fecha y hora válida.";
            case 'time':
                return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v) ? null : "«{$label}» debe ser una hora (HH:MM).";
            case 'enum':
                return in_array($v, array_column($f['options'], 'value'), true) ? null : "Elige una opción válida en «{$label}».";
            case 'file':
                return is_string($v) && Str::isUuid($v) && DB::selectOne('select 1 as ok from files where id = ? and deleted_at is null', [$v])
                    ? null : "El archivo de «{$label}» no existe; vuelve a subirlo.";
            case 'ref':
            case 'source':
                return is_string($v) && Str::isUuid($v) ? null : "Elige una opción válida en «{$label}».";
            case 'refs':
                if (! is_array($v)) {
                    return "«{$label}» debe ser una lista.";
                }
                $v = array_values(array_unique(array_filter(array_map(fn ($x) => is_string($x) ? trim($x) : '', $v), fn ($x) => $x !== '')));
                foreach ($v as $x) {
                    if (! Str::isUuid($x)) {
                        return "Elige opciones válidas en «{$label}».";
                    }
                }

                return count($v) > 200 ? "«{$label}» admite hasta 200 elementos." : null;
            case 'json':
                if (! is_array($v)) {
                    return "«{$label}» tiene un formato no válido.";
                }

                return strlen((string) json_encode($v)) > 20000 ? "«{$label}» es demasiado grande." : null;
            case 'tags':
                if (! is_array($v)) {
                    return "«{$label}» debe ser una lista.";
                }
                $v = array_values(array_filter(array_map(fn ($x) => is_scalar($x) ? trim((string) $x) : '', $v), fn ($x) => $x !== ''));
                if (in_array($f['item'] ?? 'text', ['integer', 'smallint'], true)) {
                    foreach ($v as $x) {
                        if (filter_var($x, FILTER_VALIDATE_INT) === false) {
                            return "«{$label}» solo admite números enteros.";
                        }
                    }
                }

                return count($v) > 200 ? "«{$label}» admite hasta 200 elementos." : null;
        }

        return "«{$label}» no se puede editar aquí.";
    }

    private function refExists(string $table, string $id): bool
    {
        if ($table === 'users') {
            return DB::selectOne('select 1 as ok from memberships where user_id = ? and company_id = ? and deleted_at is null',
                [$id, app(CompanyContext::class)->companyId]) !== null;
        }

        return DB::selectOne('select 1 as ok from "'.$table.'" where id = ?'.(Registry::softDelete($table) ? ' and deleted_at is null' : ''), [$id]) !== null;
    }

    /** Pares [columna, expresión SQL, valores] para insert/update. */
    private function writeParts(array $res, array $values, array $extra): array
    {
        $parts = [];
        foreach ($values as $c => $v) {
            $f = Registry::field($res, $c);
            if ($v === null) {
                $parts[] = [$c, 'null', []];

                continue;
            }
            if (! empty($f['encrypted'])) {
                $parts[] = [$c, '?', [self::encryptValue((string) $v)]];

                continue;
            }
            $parts[] = match ($f['type']) {
                'bool' => [$c, '?::boolean', [$v ? 'true' : 'false']],
                'json' => [$c, '?::jsonb', [json_encode($v, JSON_UNESCAPED_UNICODE)]],
                'tags' => [$c, "array(select json_array_elements_text(?::json))::{$f['item']}[]", [json_encode($v, JSON_UNESCAPED_UNICODE)]],
                'refs' => [$c, 'array(select json_array_elements_text(?::json))::uuid[]', [json_encode(array_values($v))]],
                default => [$c, '?', [$v]],
            };
        }
        foreach ($extra as $c => [$expr, $bind]) {
            $parts[] = [$c, $expr, $bind];
        }

        return $parts;
    }

    /** Unicidad (código, nombre…) con un mensaje claro antes de que lo rechace la base. */
    private function checkUniques(array $res, array $values, ?object $current): void
    {
        foreach ($res['uniques'] as $cols) {
            $fields = array_map(fn ($c) => Registry::field($res, $c), $cols);
            // Los únicos con estado o sí/no suelen ser índices parciales (p. ej. «una sola vigente»): los valida la base.
            if (in_array(null, $fields, true) || array_filter($fields, fn ($f) => in_array($f['type'], ['bool', 'json', 'tags'], true) || ! empty($f['encrypted']) || $f['name'] === 'status')) {
                continue;
            }
            if (! array_filter($cols, fn ($c) => array_key_exists($c, $values))) {
                continue;
            }
            // Índice parcial con otra condición (p. ej. «una sola versión vigente», «una asignación abierta»): lo valida la base.
            if ($this->isPartialUnique($res['table'], $cols)) {
                continue;
            }
            $where = [];
            $bind = [];
            foreach ($cols as $c) {
                $v = array_key_exists($c, $values) ? $values[$c] : ($current?->{$c} ?? null);
                if ($v === null) {
                    continue 2;
                }
                $where[] = "\"{$c}\" = ?";
                $bind[] = $v;
            }
            $sql = 'select 1 as ok from "'.$res['table'].'" where '.implode(' and ', $where);
            if ($res['soft_delete']) {
                $sql .= ' and deleted_at is null';
            }
            if ($res['hybrid']) {
                $sql .= ' and company_id is not null';
            }
            if ($current) {
                $sql .= ' and id <> ?';
                $bind[] = $current->id;
            }
            if (DB::selectOne($sql, $bind)) {
                $last = end($fields);
                $names = implode(' y ', array_map(fn ($f) => '«'.$f['label'].'»', $fields));
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', "Ya existe un registro con ese mismo {$names}.",
                    ['errors' => [$last['name'] => ["Ya existe un registro con ese mismo {$names}."]]]);
            }
        }
    }

    /** ¿El único de esas columnas es un índice parcial con una condición distinta de «no archivado»? */
    private function isPartialUnique(string $table, array $cols): bool
    {
        static $cache = [];
        $cache[$table] ??= DB::select(
            "select array_to_string(array(select a.attname from unnest(i.indkey) k join pg_attribute a on a.attrelid = i.indrelid and a.attnum = k where a.attname <> 'company_id' order by a.attname), ',') as cols,
                    coalesce(pg_get_expr(i.indpred, i.indrelid), '') as pred
               from pg_index i where i.indisunique and i.indrelid = ?::regclass",
            ['public.'.$table]
        );
        $want = $cols;
        sort($want);
        foreach ($cache[$table] as $ix) {
            if ($ix->cols === implode(',', $want)) {
                $pred = trim(preg_replace('/\(?\s*deleted_at IS NULL\s*\)?/i', '', $ix->pred), " ()\t\n");
                if ($pred !== '' && ! preg_match('/^(AND\s*)?$/i', $pred)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Traduce los rechazos de la base (reglas, únicos, referencias) a mensajes claros. */
    private function guard(\Closure $fn): mixed
    {
        try {
            return $fn();
        } catch (QueryException $e) {
            $state = $e->errorInfo[0] ?? $e->getCode();
            $detail = match ($state) {
                '23505' => 'Ya existe un registro con esos mismos datos (por ejemplo, el mismo código).',
                '23514' => 'Algunos datos no cumplen las reglas del registro (por ejemplo, fechas en orden o valores obligatorios según el tipo).',
                '23503' => 'Uno de los datos relacionados no existe o está en uso por otros registros.',
                '23502' => 'Falta completar un dato obligatorio.',
                '22P02', '22007', '22008', '22003' => 'Hay un valor con formato no válido.',
                'P0001' => trim(preg_replace('/^.*ERROR:\s*|\(Connection.*$|CONTEXT:.*$/s', '', $e->getMessage())) ?: 'La operación no está permitida.',
                default => null,
            };
            if ($detail === null) {
                throw $e;
            }
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $detail);
        }
    }

    // ── Auditoría ─────────────────────────────────────────────────────────────

    private function auditable(array $res, array $values): array
    {
        $out = [];
        foreach ($values as $c => $v) {
            $out[$c] = ! empty(Registry::field($res, $c)['encrypted']) ? '[cifrado]' : $v;
        }

        return $out;
    }

    private function diff(array $res, array $values, object $current): array
    {
        $out = [];
        foreach ($values as $c => $v) {
            $f = Registry::field($res, $c);
            $old = $current->{$c} ?? null;
            if (! empty($f['encrypted'])) {
                $out[$c] = '[cifrado]';

                continue;
            }
            if (in_array($f['type'], ['json', 'tags'], true) && is_string($old)) {
                $old = json_decode($old, true);
            }
            $norm = fn ($x) => match (true) {
                $x === null => null,
                is_bool($x) => $x ? '1' : '0',
                is_array($x) => json_encode($x, JSON_UNESCAPED_UNICODE),
                is_float($x) || is_int($x) || is_numeric($x) => (string) (0 + $x),
                default => (string) $x,
            };
            if ($norm($f['type'] === 'bool' && $old !== null ? (bool) $old : $old) !== $norm($v)) {
                $out[$c] = ['from' => $old, 'to' => $v];
            }
        }

        return $out;
    }

    private function audit(array $res, string $action, string $id, array $changes): void
    {
        $ctx = app(CompanyContext::class);
        DB::insert(
            "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes, ip, user_agent)
             values (?, ?, ?, 'user', ?, ?, ?, ?, ?::jsonb, ?::inet, ?)",
            [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $action, $res['module'], $res['table'], $id,
                json_encode($changes, JSON_UNESCAPED_UNICODE), request()->ip(), mb_substr((string) request()->userAgent(), 0, 300) ?: null]
        );
    }
}
