<?php

namespace App\Modules\ISO;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\CompanySettings;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sistema integrado ISO (ISO) y paquetes sectoriales (PSE):
 *  POST /iso/assess {standard}       evalúa cada cláusula con los datos reales de los módulos y deja la evidencia
 *  GET  /pse/packs                   paquetes disponibles y cuáles tiene la empresa
 *  POST /pse/packs/{id}/apply        aplica un paquete: crea las capacitaciones del sector y activa sus plantillas
 */
class IsoPseController extends Controller
{
    /** Evidencia por módulo: [consulta que cuenta registros que valen como evidencia, qué se cuenta]. */
    private const EVIDENCE = [
        'LBA' => ["select count(*) as n from baseline_assessments where deleted_at is null and status = 'approved'", 'línea base aprobada'],
        'MRL' => ['select count(*) as n from requirement_evaluations where deleted_at is null', 'evaluaciones de requisitos legales'],
        'POL' => ["select count(*) as n from sst_policies where deleted_at is null and status = 'current'", 'política vigente'],
        'COM' => ["select count(*) as n from committees where deleted_at is null and status = 'active'", 'comité o supervisor activo'],
        'IPC' => ['select count(*) as n from iperc_matrices where deleted_at is null and current_version_id is not null', 'matrices IPERC aprobadas'],
        'PLA' => ["select count(*) as n from annual_plans where deleted_at is null and status in ('approved','current')", 'plan anual aprobado'],
        'MOC' => ['select count(*) as n from change_requests where deleted_at is null', 'cambios gestionados'],
        'CAP' => ["select count(*) as n from training_sessions where deleted_at is null and status = 'held'", 'capacitaciones realizadas'],
        'DOC' => ["select count(*) as n from document_versions where deleted_at is null and status = 'current'", 'documentos vigentes'],
        'NOT' => ['select count(*) as n from notifications', 'avisos enviados'],
        'PTR' => ["select count(*) as n from work_permits where deleted_at is null and status = 'closed'", 'permisos de alto riesgo cerrados'],
        'PET' => ["select count(*) as n from procedure_versions where deleted_at is null and status = 'current'", 'procedimientos vigentes'],
        'CTR' => ["select count(*) as n from contractor_accreditations where deleted_at is null and status = 'accredited'", 'contratistas acreditados'],
        'SIM' => ["select count(*) as n from drills where deleted_at is null and status in ('executed','evaluated','closed')", 'simulacros realizados'],
        'EPP' => ['select count(*) as n from ppe_deliveries where deleted_at is null', 'entregas de EPP'],
        'EST' => ['select count(*) as n from monthly_statistics where deleted_at is null', 'meses con estadísticas'],
        'AUI' => ["select count(*) as n from audits where deleted_at is null and status in ('report_pending','closed')", 'auditorías completadas'],
        'MAG' => ['select count(*) as n from measurements where deleted_at is null', 'mediciones de agentes'],
        'RVD' => ["select count(*) as n from management_reviews where deleted_at is null and status in ('completed','closed')", 'revisiones por la dirección'],
        'ACR' => ["select count(*) as n from corrective_actions where deleted_at is null and status = 'verified'", 'acciones verificadas'],
        'INV' => ["select count(*) as n from investigations where deleted_at is null and status = 'closed'", 'investigaciones cerradas'],
        'ACC' => ["select count(*) as n from sst_events where deleted_at is null and status <> 'discarded'", 'eventos registrados'],
    ];

    /**
     * GET /iso/matrix?standard= — SCR-ISO-01: matriz de cláusulas guardada (sin recalcular) con su semáforo. Las cláusulas
     * comunes del Anexo SL (mismo número en varias normas) comparten las evidencias vinculadas (RN-ISO-02).
     * GET /iso/matrix.xlsx?standard= — la misma matriz de cumplimiento en Excel.
     */
    public function matrix(Request $request): JsonResponse
    {
        $this->can('iso.iso_evidences.read');

        return response()->json(['data' => $this->matrixData((string) $request->query('standard', ''))]);
    }

    public function matrixXlsx(Request $request): Response
    {
        $this->can('iso.iso_evidences.read');
        $d = $this->matrixData((string) $request->query('standard', ''));
        $cov = ['covered' => 'Cubierta', 'review' => 'Por revisar', 'none' => 'Sin evidencia', 'not_applicable' => 'No aplica'];
        $out = [["Matriz de cumplimiento · {$d['standard']}"], ["{$d['covered']} de {$d['total']} cláusulas cubiertas al ".date('d/m/Y').'.'], [],
            ['Cláusula', 'Título', 'Estado', 'Común con otras normas', 'Evidencia', 'Última revisión']];
        foreach ($d['clauses'] as $c) {
            $out[] = [$c['clause'], $c['title'], $cov[$c['coverage']] ?? $c['coverage'], $c['shared'] ? 'Sí' : 'No', $c['evidence'], (string) $c['reviewed_on']];
        }

        return response(Xlsx::build('Matriz ISO', $out, 4), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="matriz-'.strtolower(preg_replace('/\W+/', '-', $d['code'])).'.xlsx"',
        ]);
    }

    /**
     * RN-ISO-03: evidencia obsoleta. La de un documento, si el documento quedó obsoleto, archivado o eliminado. La de un registro
     * (con origen y sin documento), si la empresa fijó iso_record_evidence_max_age_months y no se revisó en esos meses; sin ese
     * ajuste, la evidencia de un registro no queda obsoleta.
     */
    private static function obsolete(): \Closure
    {
        $months = CompanySettings::value('iso_record_evidence_max_age_months');
        $limit = $months ? now('America/Lima')->subMonths($months)->toDateString() : null;

        return fn ($e) => $e->document_id
            ? ($e->doc_deleted || in_array($e->doc_status, ['obsolete', 'archived'], true))
            : ($limit !== null && $e->source_type !== null && substr((string) ($e->last_reviewed_on ?? $e->created_at), 0, 10) < $limit);
    }

    /** Cláusulas cubiertas y aplicables de una norma, con la misma regla de la matriz; null si la norma no está cargada. */
    public static function coverage(string $code): ?array
    {
        if (! DB::selectOne('select 1 as ok from iso_standards where code = ? and deleted_at is null', [$code])) {
            return null;
        }
        $m = (new self)->matrixData($code);

        return ['covered' => $m['covered'], 'applicable' => count(array_filter($m['clauses'], fn ($c) => $c['coverage'] !== 'not_applicable'))];
    }

    private function matrixData(string $code): array
    {
        $std = ($code !== '' ? DB::selectOne('select id, code, name from iso_standards where code = ? and deleted_at is null', [$code]) : null)
            ?? DB::selectOne('select id, code, name from iso_standards where deleted_at is null order by code limit 1');
        if (! $std) {
            throw ApiProblem::notFound('No hay normas ISO cargadas en el catálogo.');
        }
        $out = [];
        foreach (DB::select('select id, clause_code, title from iso_clauses where iso_standard_id = ? and deleted_at is null order by sort_order', [$std->id]) as $c) {
            $ev = DB::select('select e.status, e.description, e.last_reviewed_on, e.created_at, e.iso_clause_id = ? as own, e.document_id, e.source_type, d.status as doc_status, d.deleted_at as doc_deleted
                                from iso_evidences e left join documents d on d.id = e.document_id
                               where e.deleted_at is null and (e.iso_clause_id = ? or (e.iso_clause_id in (select x.id from iso_clauses x where x.clause_code = ? and x.deleted_at is null)
                                     and (e.source_type is not null or e.document_id is not null)))', [$c->id, $c->id, $c->clause_code]);
            $auto = collect($ev)->first(fn ($e) => $e->own && $e->source_type === null && $e->document_id === null);
            $obsolete = self::obsolete();
            $valid = array_filter($ev, fn ($e) => in_array($e->status, ['implemented', 'verified', 'in_progress'], true) && ! $obsolete($e));
            $coverage = $auto?->status === 'not_applicable' ? 'not_applicable' : ($valid ? 'covered' : (array_filter($ev, $obsolete) ? 'review' : 'none'));
            $shared = (int) DB::selectOne('select count(distinct iso_standard_id) as n from iso_clauses where clause_code = ? and deleted_at is null', [$c->clause_code])->n > 1;
            $out[] = ['clause' => $c->clause_code, 'title' => $c->title, 'coverage' => $coverage, 'shared' => $shared,
                'evidence' => implode(' · ', array_filter(array_map(fn ($e) => $e->description, $ev))) ?: 'Sin evidencia registrada.',
                'reviewed_on' => collect($ev)->max('last_reviewed_on')];
        }

        return ['code' => $std->code, 'standard' => $std->name, 'clauses' => $out, 'total' => count($out),
            'covered' => count(array_filter($out, fn ($o) => $o['coverage'] === 'covered')), 'review' => count(array_filter($out, fn ($o) => $o['coverage'] === 'review'))];
    }

    public function assess(Request $request): JsonResponse
    {
        $this->can('iso.iso_evidences.create');
        $code = (string) $request->input('standard', 'ISO45001');
        $std = DB::selectOne('select id, code, name from iso_standards where (code = ? or code ilike ?) and deleted_at is null limit 1', [$code, '%'.preg_replace('/\D/', '', $code).'%'])
            ?? DB::selectOne('select id, code, name from iso_standards where deleted_at is null order by code limit 1');
        if (! $std) {
            throw ApiProblem::notFound('No hay normas ISO cargadas en el catálogo.');
        }
        $company = app(CompanyContext::class)->companyId;
        $out = [];
        foreach (DB::select('select id, clause_code, title, mapped_modules from iso_clauses where iso_standard_id = ? and deleted_at is null order by sort_order', [$std->id]) as $c) {
            $mods = array_filter(explode(',', trim((string) $c->mapped_modules, '{}')));
            $found = [];
            foreach ($mods as $m) {
                if (isset(self::EVIDENCE[$m])) {
                    $n = (int) (DB::selectOne(self::EVIDENCE[$m][0])->n ?? 0);
                    if ($n > 0) {
                        $found[] = "{$m}: {$n} ".self::EVIDENCE[$m][1];
                    }
                }
            }
            $status = $found === [] ? 'not_started' : (count($found) >= max(1, (int) ceil(count($mods) / 2)) ? 'implemented' : 'in_progress');
            $desc = $found ? 'Evidencia en EscudoSST: '.implode('; ', $found).'.' : 'Sin evidencia todavía en los módulos '.implode(', ', $mods).'.';
            $ev = DB::selectOne('select id, status from iso_evidences where iso_clause_id = ? and deleted_at is null and source_type is null limit 1', [$c->id]);
            if ($ev) {
                // Una cláusula verificada o marcada «no aplica» por la persona no se pisa.
                if (! in_array($ev->status, ['verified', 'not_applicable'], true)) {
                    DB::update('update iso_evidences set status = ?, description = ?, last_reviewed_on = current_date, updated_by = ? where id = ?', [$status, $desc, (string) auth()->id(), $ev->id]);
                }
            } else {
                DB::insert('insert into iso_evidences (company_id, iso_clause_id, description, status, last_reviewed_on, created_by, updated_by) values (?, ?, ?, ?, current_date, ?, ?)',
                    [$company, $c->id, $desc, $status, (string) auth()->id(), (string) auth()->id()]);
            }
            $final = $ev && in_array($ev->status, ['verified', 'not_applicable'], true) ? $ev->status : $status;
            // RN-ISO-01/03: cubierta con al menos una evidencia vigente; «por revisar» si su evidencia quedó obsoleta (documento
            // obsoleto o eliminado); si no, sin evidencia. Cuentan la evidencia automática y las que la persona vinculó.
            $manual = DB::select('select e.status, e.document_id, e.source_type, e.last_reviewed_on, e.created_at, d.status as doc_status, d.deleted_at as doc_deleted from iso_evidences e
                                    left join documents d on d.id = e.document_id
                                   where e.iso_clause_id in (select x.id from iso_clauses x where x.clause_code = ? and x.deleted_at is null) and e.deleted_at is null
                                     and (e.source_type is not null or e.document_id is not null)', [$c->clause_code]);
            $obsolete = self::obsolete();
            $current = in_array($final, ['implemented', 'verified'], true) || ($found && $final !== 'not_applicable')
                || array_filter($manual, fn ($m) => in_array($m->status, ['implemented', 'verified'], true) && ! $obsolete($m));
            $coverage = $final === 'not_applicable' ? 'not_applicable' : ($current ? 'covered' : (array_filter($manual, $obsolete) ? 'review' : 'none'));
            $out[] = ['clause' => $c->clause_code, 'title' => $c->title, 'status' => $final, 'coverage' => $coverage, 'evidence' => $desc];
        }

        return response()->json(['data' => ['standard' => $std->name, 'clauses' => $out,
            'implemented' => count(array_filter($out, fn ($o) => $o['coverage'] === 'covered')),
            'review' => count(array_filter($out, fn ($o) => $o['coverage'] === 'review')), 'total' => count($out)]]);
    }

    public function packs(): JsonResponse
    {
        $this->can('pse.company_sector_packs.read');

        return response()->json(['data' => DB::select(
            "select p.id, p.code, p.name, p.sector, p.description, p.version_number,
                    (select count(*) from sector_pack_items i where i.sector_pack_id = p.id and i.deleted_at is null) as items,
                    (select c.applied_at from company_sector_packs c where c.sector_pack_id = p.id and c.status <> 'uninstalled' and c.deleted_at is null limit 1) as applied_at
               from sector_packs p where p.deleted_at is null and p.status = 'published' order by p.name"
        )]);
    }

    public function apply(string $id, RecordsService $records): JsonResponse
    {
        $this->can('pse.company_sector_packs.create');
        $p = Str::isUuid($id) ? DB::selectOne('select * from sector_packs where id = ? and deleted_at is null', [$id]) : null;
        if (! $p) {
            throw ApiProblem::notFound('El paquete no existe.');
        }
        if (DB::selectOne("select 1 as ok from company_sector_packs where sector_pack_id = ? and status <> 'uninstalled' and deleted_at is null", [$id])) {
            throw new ApiProblem(409, 'conflict', 'Ya aplicado', 'Tu empresa ya tiene este paquete.');
        }
        $applied = [];
        $trainingsRes = Registry::resource('CAP', 'trainings');
        foreach (DB::select('select item_type, code, name, payload from sector_pack_items where sector_pack_id = ? and deleted_at is null order by sort_order', [$id]) as $it) {
            $pl = json_decode($it->payload ?? '{}', true) ?: [];
            if ($it->item_type === 'training_topic') {
                $topic = (string) ($pl['topic'] ?? $it->name);
                if (DB::selectOne('select 1 as ok from trainings where title = ? and deleted_at is null', [$topic])) {
                    continue;
                }
                $records->create($trainingsRes, ['title' => $topic, 'training_type' => in_array($pl['training_type'] ?? '', ['induction', 'specific', 'general', 'refresher'], true) ? $pl['training_type'] : 'specific',
                    'modality' => 'in_person', 'duration_minutes' => 60]);
                $applied[] = ['type' => 'Capacitación', 'name' => $topic];
            } else {
                $label = ['inspection_template' => 'Plantilla de inspección', 'hazard' => 'Peligros del catálogo', 'permit_type' => 'Tipo de permiso'][$it->item_type] ?? $it->item_type;
                $applied[] = ['type' => $label, 'name' => $it->name ?: json_encode($pl, JSON_UNESCAPED_UNICODE)];
            }
        }
        DB::insert("insert into company_sector_packs (company_id, sector_pack_id, pack_version, applied_at, applied_by, items_applied, status, created_by, updated_by)
                    values (?, ?, ?, now(), ?, ?::jsonb, 'installed', ?, ?)",
            [app(CompanyContext::class)->companyId, $id, (int) $p->version_number, (string) auth()->id(), json_encode($applied, JSON_UNESCAPED_UNICODE), (string) auth()->id(), (string) auth()->id()]);

        return response()->json(['data' => ['pack' => $p->name, 'applied' => $applied]]);
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede hacer esto.');
        }
    }
}
