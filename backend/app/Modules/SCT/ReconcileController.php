<?php

namespace App\Modules\SCT;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Http\ApiProblem;
use App\Core\Support\UploadGuard;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\DOC\FilesController;
use App\Modules\NOT\Notify;
use App\Modules\TRB\SheetReader;
use App\Modules\TRB\WorkerAppAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /sct/reconcile {sctr_policy_id, from, to, file? | documents?, apply?} — M-SCT SCR-SCT-02 y RN-SCT-04: concilia la lista de
 * asegurados del periodo (Excel/CSV o números de documento pegados) con los trabajadores activos.
 *  - Asegurados que son trabajadores activos: con «apply» se les registra la cobertura del periodo (RN-SCT-03: dentro de la
 *    vigencia de la póliza; RN-SCT-08: sin duplicar trabajador, tipo de cobertura y periodo).
 *  - Asegurados que no están activos (cesados) o que no son trabajadores de la empresa.
 *  - Trabajadores activos que requieren SCTR (RN-SCT-01: puesto o sede de riesgo) y no están en la lista ni tienen cobertura
 *    de ese tipo en el periodo.
 * Solo pólizas propias: las de contratistas se controlan con sus trabajadores (RN-SCT-06).
 */
class ReconcileController extends Controller
{
    private const MAX = 5000;

    public function __invoke(Request $request): JsonResponse
    {
        $apply = $request->boolean('apply');
        $this->can($apply ? 'sct.sctr_coverages.create' : 'sct.sctr_coverages.read');
        $d = $request->validate([
            'sctr_policy_id' => ['required', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'file' => ['nullable', 'file', 'max:5120'],
            'documents' => ['nullable', 'string', 'max:200000'],
        ], ['sctr_policy_id.required' => 'Elige la póliza.', 'to.after_or_equal' => 'El fin del periodo no puede ser anterior al inicio.', 'file.max' => 'El archivo pesa más de 5 MB.']);
        $p = DB::selectOne('select id, coverage_kind, insurer_name, policy_number, starts_on, ends_on, contractor_id from sctr_policies where id = ? and deleted_at is null', [$d['sctr_policy_id']])
            ?? throw ApiProblem::notFound('La póliza no existe o es de otra empresa.');
        if ($p->contractor_id) {
            $this->fail('sctr_policy_id', 'Esa póliza es de un contratista: su cobertura se controla con los trabajadores del contratista.');
        }
        // RN-SCT-03: el periodo se recorta a la vigencia de la póliza.
        $from = max($d['from'], $p->starts_on);
        $to = min($d['to'], $p->ends_on);
        if ($from > $to) {
            $this->fail('from', 'El periodo está fuera de la vigencia de la póliza ('.date('d/m/Y', strtotime($p->starts_on)).' al '.date('d/m/Y', strtotime($p->ends_on)).').');
        }
        $docs = $this->documents($request);
        if ($docs === []) {
            $this->fail('file', 'Sube la lista de asegurados (Excel o CSV) o pega los números de documento, uno por línea.');
        }
        if (count($docs) > self::MAX) {
            $this->fail('file', 'Carga hasta '.self::MAX.' asegurados por vez.');
        }

        $matched = [];
        $inactive = [];
        $unknown = [];
        $ids = [];
        foreach ($docs as $doc) {
            $w = DB::selectOne(
                "select w.id, w.full_name, w.status, ps.name as position, s.name as site from workers w
                   left join positions ps on ps.id = w.current_position_id left join sites s on s.id = w.current_site_id
                  where w.deleted_at is null and encode(w.document_number_hash, 'hex') = any(?::text[]) limit 1",
                ['{'.implode(',', WorkerAppAccess::documentHashes($doc)).'}']);
            $masked = '****'.substr($doc, -4);
            if (! $w) {
                $unknown[] = ['document' => $masked];
            } elseif (in_array($w->status, ['active', 'on_leave'], true)) {
                if (! isset($ids[$w->id])) {
                    $ids[$w->id] = true;
                    $matched[] = ['worker_id' => $w->id, 'full_name' => $w->full_name, 'document' => $masked, 'position' => $w->position, 'site' => $w->site,
                        'already' => (bool) $this->covered($w->id, $p->coverage_kind, $from, $to)];
                }
            } else {
                $inactive[] = ['full_name' => $w->full_name, 'document' => $masked, 'status' => $w->status];
            }
        }
        $required = DB::select(
            "select w.id, w.full_name, '****' || w.document_last4 as document, ps.name as position, s.name as site,
                    (select mw.user_id from areas ar join workers mw on mw.id = ar.manager_worker_id where ar.id = w.current_area_id) as manager_user_id
               from workers w left join positions ps on ps.id = w.current_position_id left join sites s on s.id = w.current_site_id
              where w.deleted_at is null and w.status = 'active' and (coalesce(ps.requires_sctr, false) or coalesce(s.requires_sctr, false))
              order by w.full_name");
        $missing = array_filter($required, fn ($w) => ! isset($ids[$w->id]) && ! $this->covered($w->id, $p->coverage_kind, $from, $to));
        $uncovered = array_values(array_map(fn ($w) => ['full_name' => $w->full_name, 'document' => $w->document, 'position' => $w->position, 'site' => $w->site], $missing));

        $created = 0;
        $fileId = null;
        if ($apply) {
            $uid = (string) auth()->id();
            $company = app(CompanyContext::class)->companyId;
            // SCR-SCT-02: la lista de asegurados que se subió queda guardada como sustento de las coberturas del periodo.
            if ($f = $request->file('file')) {
                $mime = UploadGuard::realMime($f);
                $ext = strtolower($f->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
                $fileId = FilesController::put($f, $ext === 'csv' ? 'text/csv' : $mime, $ext, 'SCT', 'sctr_policies', $p->id);
            }
            DB::transaction(function () use ($matched, $p, $from, $to, $uid, $company, $fileId, &$created) {
                foreach ($matched as $m) {
                    if ($m['already']) {
                        continue;
                    }
                    // M-SCT §5: origen «planilla importada».
                    DB::insert("insert into sctr_coverages (company_id, sctr_policy_id, worker_id, covered_from, covered_until, file_id, source, status, created_by, updated_by)
                                values (?, ?, ?, ?, ?, ?, 'imported_payroll', 'covered', ?, ?)", [$company, $p->id, $m['worker_id'], $from, $to, $fileId, $uid, $uid]);
                    $created++;
                }
            });
        }

        // M-SCT §10: «Trabajador sin cobertura» → jefe de área y Jefe SST al conciliar (al guardar la conciliación del periodo).
        if ($apply) {
            foreach ($missing as $w) {
                Notify::users(array_filter([$w->manager_user_id, ...Notify::roles(['sst_manager'])]), 'sct.worker_uncovered', 'SCT', $w->id,
                    'Trabajador sin SCTR', "{$w->full_name} requiere SCTR y no figura como asegurado en la constancia del periodo ".date('d/m/Y', strtotime($from)).' al '.date('d/m/Y', strtotime($to)).'.',
                    '/m/sct?t=sctr_coverages&worker='.$w->id, 'high', 'sct.worker_uncovered:'.$w->id.':'.$from);
            }
        }

        return response()->json(['data' => [
            'policy' => ['coverage_kind' => $p->coverage_kind, 'insurer_name' => $p->insurer_name, 'policy_number' => $p->policy_number],
            'period' => ['from' => $from, 'to' => $to],
            'listed' => count($docs),
            'matched' => array_map(fn ($m) => array_diff_key($m, ['worker_id' => 1]), $matched),
            'inactive' => $inactive,
            'unknown' => $unknown,
            'uncovered' => $uncovered,
            'created' => $created,
            'applied' => $apply,
            'file_id' => $fileId,
        ]]);
    }

    /**
     * POST /sct/certificate {sctr_policy_id, from, to, file (PDF), worker_ids[], constancy_number?} — SCR-SCT-02: la constancia del
     * periodo en PDF queda guardada como evidencia y, leyéndola, se registra a mano la cobertura de cada trabajador que figura en
     * ella (origen «constancia»). La lectura automática del PDF no se hace: depende del formato de cada aseguradora.
     */
    public function certificate(Request $request): JsonResponse
    {
        $this->can('sct.sctr_coverages.create');
        $d = $request->validate([
            'sctr_policy_id' => ['required', 'uuid'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'file' => ['required', 'file', 'max:15360'],
            'worker_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'worker_ids.*' => ['uuid'],
            'constancy_number' => ['nullable', 'string', 'max:60'],
        ], ['file.required' => 'Sube la constancia en PDF.', 'worker_ids.required' => 'Marca los trabajadores que figuran en la constancia.',
            'worker_ids.min' => 'Marca los trabajadores que figuran en la constancia.', 'to.after_or_equal' => 'El fin del periodo no puede ser anterior al inicio.']);
        $p = DB::selectOne('select id, coverage_kind, starts_on, ends_on, contractor_id from sctr_policies where id = ? and deleted_at is null', [$d['sctr_policy_id']])
            ?? throw ApiProblem::notFound('La póliza no existe o es de otra empresa.');
        if ($p->contractor_id) {
            $this->fail('sctr_policy_id', 'Esa póliza es de un contratista: su cobertura se controla con los trabajadores del contratista.');
        }
        // RN-SCT-03: la cobertura no sale de la vigencia de la póliza.
        if ($d['from'] < $p->starts_on || $d['to'] > $p->ends_on) {
            $this->fail('from', 'El periodo está fuera de la vigencia de la póliza ('.date('d/m/Y', strtotime($p->starts_on)).' al '.date('d/m/Y', strtotime($p->ends_on)).').');
        }
        $mime = UploadGuard::assertType($request->file('file'), ['application/pdf'], 'file', 'La constancia debe ser un PDF.');
        $ids = array_values(array_unique($d['worker_ids']));
        $found = (int) DB::selectOne('select count(*) as n from workers where deleted_at is null and id = any(?::uuid[])', ['{'.implode(',', $ids).'}'])->n;
        if ($found !== count($ids)) {
            $this->fail('worker_ids', 'Algún trabajador no existe en esta empresa.');
        }
        $uid = (string) auth()->id();
        $company = app(CompanyContext::class)->companyId;
        $fileId = FilesController::put($request->file('file'), $mime, 'pdf', 'SCT', 'sctr_policies', $p->id);
        $created = 0;
        $skipped = 0;
        DB::transaction(function () use ($ids, $p, $d, $uid, $company, $fileId, &$created, &$skipped) {
            foreach ($ids as $w) {
                // RN-SCT-08: sin duplicar trabajador, tipo de cobertura y periodo.
                if ($this->covered($w, $p->coverage_kind, $d['from'], $d['to'])) {
                    $skipped++;

                    continue;
                }
                DB::insert("insert into sctr_coverages (company_id, sctr_policy_id, worker_id, covered_from, covered_until, constancy_number, file_id, source, status, created_by, updated_by)
                            values (?, ?, ?, ?, ?, ?, ?, 'certificate', 'covered', ?, ?)", [$company, $p->id, $w, $d['from'], $d['to'], $d['constancy_number'] ?? null, $fileId, $uid, $uid]);
                $created++;
            }
        });

        return response()->json(['data' => ['file_id' => $fileId, 'created' => $created, 'already' => $skipped]], 201);
    }

    /** Cobertura del mismo tipo que se cruza con el periodo (RN-SCT-08). */
    private function covered(string $workerId, string $kind, string $from, string $to): ?object
    {
        return DB::selectOne(
            "select 1 as ok from sctr_coverages c join sctr_policies p on p.id = c.sctr_policy_id
              where c.worker_id = ? and c.deleted_at is null and c.status <> 'expired' and p.coverage_kind = ?
                and c.covered_from <= ? and c.covered_until >= ? limit 1", [$workerId, $kind, $to, $from]);
    }

    /** Números de documento de la lista: del archivo (la primera celda de cada fila con 8 a 12 caracteres y números) o pegados. */
    private function documents(Request $request): array
    {
        $norm = fn ($v) => strtoupper(preg_replace('/[\s.\-]/', '', (string) $v));
        $ok = fn (string $v) => (bool) preg_match('/^(?=.*\d)[A-Z0-9]{8,12}$/', $v);
        $cells = [];
        if ($file = $request->file('file')) {
            // docs/10 §6: extensión y tipo real del contenido (magic bytes), no solo el nombre del archivo.
            UploadGuard::spreadsheet($file, 'file', 'Sube la lista en Excel (.xlsx) o CSV.');
            try {
                $sheet = SheetReader::read($file->getRealPath(), $file->getClientOriginalName());
            } catch (\Throwable) {
                $this->fail('file', 'No pudimos leer el archivo. Revisa que sea un Excel (.xlsx) o CSV.');
            }
            foreach ($sheet as $row) {
                foreach ($row as $c) {
                    if ($ok($v = $norm($c))) {
                        $cells[] = $v;
                        break;
                    }
                }
            }
        }
        foreach (preg_split('/[\r\n,;\t]+/', (string) $request->input('documents')) as $line) {
            if ($ok($v = $norm($line))) {
                $cells[] = $v;
            }
        }

        return array_values(array_unique($cells));
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede conciliar el SCTR.');
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }
}
