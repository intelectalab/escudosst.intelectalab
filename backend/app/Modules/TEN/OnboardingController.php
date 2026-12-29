<?php

namespace App\Modules\TEN;

use App\Core\Auth\Permissions;
use App\Core\Http\ApiProblem;
use App\Core\Support\Sectors;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\Consultora\MailBrand;
use App\Modules\REC\RecordsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Primeros pasos de una empresa nueva (docs/07 §3.3 «onboarding», M-TEN, M-USR):
 *  GET   /ten/onboarding           avance: datos de la empresa, sedes, áreas y puestos, trabajadores, usuarios, línea base
 *  PATCH /ten/company              datos generales de la empresa activa (SCR-TEN-02; el RUC y la razón social no cambian aquí)
 *  PUT y DELETE /ten/onboarding/steps/{paso}   «Ya lo hice» y «Desmarcar» (companies.onboarding_marks)
 *  POST  /ten/onboarding/dismiss   da por terminados los primeros pasos (companies.onboarding_completed_at)
 */
class OnboardingController extends Controller
{
    private const SECTORS = Sectors::LABELS;

    public const STEPS = ['company', 'sites', 'positions', 'workers', 'users', 'baseline'];

    public function show(): JsonResponse
    {
        $id = app(CompanyContext::class)->companyId;
        $c = DB::selectOne(
            'select id, ruc, legal_name, trade_name, ciiu_code, economic_sector, risk_level, headcount_declared, fiscal_address, district, province, department,
                    phone, email, onboarding_completed_at, legal_rep_name, legal_rep_document, sst_model, logo_file_id, onboarding_marks from companies where id = ?', [$id]);
        if (! $c) {
            throw ApiProblem::notFound('La empresa no existe.');
        }
        $c->logo_url = MailBrand::companyLogoDataUrl($id, false);
        // TEN-03: el documento del representante va cifrado (docs/04); se muestra solo con sus últimos 4 dígitos.
        $doc = RecordsService::decryptValue($c->legal_rep_document);
        $c->legal_rep_document = $doc ? '****'.substr($doc, -4) : null;
        $c->sites = DB::select("select name, address, district, is_main from sites where deleted_at is null and status = 'active' order by is_main desc, name limit 50");
        $n = fn (string $sql) => (int) DB::selectOne($sql)->n;
        $counts = [
            'sites' => $n('select count(*) as n from sites where deleted_at is null'),
            'areas' => $n('select count(*) as n from areas where deleted_at is null'),
            'positions' => $n('select count(*) as n from positions where deleted_at is null'),
            'workers' => $n('select count(*) as n from workers where deleted_at is null'),
            'users' => $n("select count(*) as n from memberships where deleted_at is null and status in ('invited','active') and not is_support_session"),
            'assessments' => $n('select count(*) as n from baseline_assessments where deleted_at is null'),
        ];
        $companyDone = $c->economic_sector !== null && $c->risk_level !== null && ($c->fiscal_address ?? '') !== '';
        $steps = [
            ['code' => 'company', 'done' => $companyDone],
            ['code' => 'sites', 'done' => $counts['sites'] > 0],
            ['code' => 'positions', 'done' => $counts['areas'] > 0 && $counts['positions'] > 0],
            ['code' => 'workers', 'done' => $counts['workers'] > 0],
            ['code' => 'users', 'done' => $counts['users'] > 1],
            ['code' => 'baseline', 'done' => $counts['assessments'] > 0],
        ];
        // Lo que el sistema detecta manda; lo demás puede estar marcado a mano («Ya lo hice»).
        $marks = json_decode($c->onboarding_marks, true) ?: [];
        unset($c->onboarding_marks);
        $steps = array_map(fn ($s) => ['code' => $s['code'], 'done' => $s['done'] || isset($marks[$s['code']]), 'auto' => $s['done']], $steps);
        $perms = Permissions::effective();

        return response()->json(['data' => [
            'company' => $c,
            'counts' => $counts,
            'steps' => $steps,
            'completed' => collect($steps)->every(fn ($s) => $s['done']),
            'dismissed_at' => $c->onboarding_completed_at,
            // Empresa nueva: sin sedes, puestos ni trabajadores (así se muestra en el inicio).
            'is_new' => $counts['sites'] === 0 || $counts['positions'] === 0 || $counts['workers'] === 0,
            'can' => [
                'company' => in_array('ten.companies.update', $perms, true),
                'sites' => in_array('ten.sites.create', $perms, true),
                'positions' => in_array('ten.positions.create', $perms, true),
                'workers' => in_array('trb.workers.create', $perms, true),
                'users' => in_array('usr.memberships.create', $perms, true),
                'baseline' => in_array('lba.baseline_assessments.create', $perms, true),
            ],
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $d = $request->validate([
            'trade_name' => ['nullable', 'string', 'max:200'],
            'ciiu_code' => ['nullable', 'string', 'regex:/^\d{4,5}$/'],
            'economic_sector' => ['nullable', 'in:'.implode(',', array_keys(self::SECTORS))],
            'risk_level' => ['nullable', 'in:low,medium,high,very_high'],
            'headcount_declared' => ['nullable', 'integer', 'min:0', 'max:500000'],
            'fiscal_address' => ['nullable', 'string', 'max:300'],
            'district' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:200'],
            'legal_rep_name' => ['nullable', 'string', 'max:200'],
            'legal_rep_document' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{8,12}$/'],
            'logo_file_id' => ['nullable', 'uuid'],
        ], [
            'legal_rep_document.regex' => 'El documento del representante tiene de 8 a 12 letras o números (DNI o carné de extranjería).',
            'ciiu_code.regex' => 'El código CIIU tiene 4 o 5 dígitos.',
            'economic_sector.in' => 'Elige un sector de la lista.',
            'risk_level.in' => 'Elige un nivel de riesgo de la lista.',
            'email.email' => 'El correo no es válido.',
            'headcount_declared.integer' => 'Indica el número de trabajadores.',
        ]);
        if ($d === []) {
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', 'No hay cambios que guardar.');
        }
        $id = app(CompanyContext::class)->companyId;
        if (! empty($d['logo_file_id'])) {
            $file = DB::selectOne('select id, mime_type from files where id = ? and deleted_at is null', [$d['logo_file_id']]);
            if (! $file || ! in_array($file->mime_type, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                throw new ApiProblem(422, 'validation_failed', 'Logo inválido', 'Sube una imagen PNG, JPG o WEBP válida.', ['logo_file_id' => ['Sube una imagen PNG, JPG o WEBP válida.']]);
            }
        }
        // El documento se guarda cifrado; vacío o «****1234» (lo que muestra la ficha) no lo cambia.
        if (array_key_exists('legal_rep_document', $d)) {
            if ($d['legal_rep_document'] === null || str_starts_with((string) $d['legal_rep_document'], '*')) {
                unset($d['legal_rep_document']);
            } else {
                $d['legal_rep_document'] = RecordsService::encryptValue(strtoupper((string) $d['legal_rep_document']));
            }
        }
        if ($d === []) {
            return $this->show();
        }
        $before = (array) DB::selectOne('select '.implode(', ', array_keys($d)).' from companies where id = ?', [$id]);
        $sets = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($d)));
        DB::update("update companies set {$sets}, updated_at = now(), updated_by = ? where id = ?", [...array_values($d), (string) auth()->id(), $id]);
        $changes = [];
        foreach ($d as $k => $v) {
            if (($before[$k] ?? null) != $v) {
                // El documento cifrado no se copia a la bitácora: solo se anota que cambió.
                $changes[$k] = $k === 'legal_rep_document' ? ['changed' => true] : ['from' => $before[$k] ?? null, 'to' => $v];
            }
        }
        if ($changes !== []) {
            $ctx = app(CompanyContext::class);
            DB::insert(
                "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
                 values (?, ?, ?, 'user', 'update', 'TEN', 'companies', ?, ?::jsonb)",
                [$id, (string) auth()->id(), $ctx->roleCode, $id, json_encode($changes, JSON_UNESCAPED_UNICODE)]
            );
        }

        return $this->show();
    }

    /** «Ya lo hice» (PUT) o «Desmarcar» (DELETE). Repetirlo no cambia nada ni deja otra línea en la bitácora. */
    public function mark(Request $request, string $step): JsonResponse
    {
        $ctx = app(CompanyContext::class);
        $actor = (string) auth()->id();
        $done = $request->isMethod('put');
        $changed = $done
            ? DB::update("update companies set onboarding_marks = onboarding_marks || jsonb_build_object(?::text, jsonb_build_object('by', ?::text, 'at', now())), updated_at = now(), updated_by = ?
                 where id = ? and not jsonb_exists(onboarding_marks, ?)", [$step, $actor, $actor, $ctx->companyId, $step])
            : DB::update('update companies set onboarding_marks = onboarding_marks - ?::text, updated_at = now(), updated_by = ? where id = ? and jsonb_exists(onboarding_marks, ?)',
                [$step, $actor, $ctx->companyId, $step]);
        if ($changed) {
            DB::insert("insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, entity_id, changes)
                 values (?, ?, ?, 'user', 'update', 'TEN', 'companies', ?, ?::jsonb)",
                [$ctx->companyId, $actor, $ctx->roleCode, $ctx->companyId, json_encode(['onboarding_step' => ['step' => $step, 'done' => $done]])]);
        }

        return $this->show();
    }

    public function dismiss(): JsonResponse
    {
        DB::update('update companies set onboarding_completed_at = coalesce(onboarding_completed_at, now()), updated_at = now(), updated_by = ? where id = ?',
            [(string) auth()->id(), app(CompanyContext::class)->companyId]);

        return $this->show();
    }
}
