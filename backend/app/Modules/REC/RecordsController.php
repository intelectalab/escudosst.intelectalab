<?php

namespace App\Modules\REC;

use App\Core\Auth\SupportPrivacy;
use App\Core\Http\ApiProblem;
use App\Core\Http\Middleware\FeatureGate;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\NOT\Notify;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Registros de los módulos SST con empresa activa (RLS por app.company_id):
 *
 *  GET    /records/{module}                         pestañas del módulo: tablas, campos y lo que el rol puede hacer
 *  GET    /records/{module}/{table}                 lista (q, f[campo]=valor, page, per_page)
 *  GET    /records/{module}/{table}/{id}            detalle (con datos cifrados solo si puede editar)
 *  POST   /records/{module}/{table}                 alta
 *  PATCH  /records/{module}/{table}/{id}            edición
 *  DELETE /records/{module}/{table}/{id}            archivo (borrado lógico)
 *  GET    /records/{module}/{table}/options/{field} opciones de una referencia (q, id)
 *  GET    /records/{module}/{table}/{id}/trace      trazabilidad: de dónde viene y qué generó
 *  GET    /records/{module}/{table}/{id}/history    historial del registro (bitácora): quién cambió qué y cuándo
 *
 * Plan: el módulo debe estar habilitado (en solo lectura, solo se lee). Permisos: {módulo}.{tabla}.{acción}.
 */
class RecordsController extends Controller
{
    public function __construct(private RecordsService $records) {}

    public function schema(Request $request, string $module): JsonResponse
    {
        $this->gate($request, $module);
        $tables = Registry::tables($module);
        $out = [];
        foreach ($tables as $table) {
            $res = Registry::resource($module, $table);
            $can = $this->records->abilities($res);
            if (! $can['read']) {
                continue;
            }
            $out[] = [
                'table' => $table,
                'title' => $res['title'],
                'tab' => $res['tab'],
                'hybrid' => $res['hybrid'],
                'immutable' => $res['immutable'],
                'label' => $res['label'],
                'columns' => $res['columns'] ?? [],
                'fields' => self::formFields($res, self::approvalOptions($res, $can)),
                'can' => $can,
                'intro' => FieldHelp::intro($table),
                'importable' => RecordImport::allows($table) && $can['create'],
            ];
        }
        $mode = DB::selectOne('select mode from feature_flags where module_code = ? and deleted_at is null', [strtoupper($module)])?->mode;
        // M-VTA RN-VTA-21: desactivado por la empresa, el módulo se consulta en solo lectura.
        if ($mode === 'disabled_by_company' && in_array(strtoupper($module), FeatureGate::READ_ONLY_WHEN_DISABLED, true)) {
            $mode = 'read_only';
        }

        return response()->json(['module' => strtoupper($module), 'mode' => $mode, 'resources' => $out]);
    }

    /** Lo que el formulario necesita saber de cada campo: el código es opcional porque el sistema lo genera si se deja vacío. */
    private static function formFields(array $res, array $fields): array
    {
        $auto = AutoCode::field($res);

        return array_map(function ($f) use ($auto, $res) {
            if ($help = FieldHelp::for($res['table'], $f['name'])) {
                $f['help'] = $help;
            }
            if ($f['name'] === $auto) {
                unset($f['required']);
                $f['auto'] = true;
            }
            if ($f['name'] === 'status' && isset(RecordsService::START_STATES[$res['table']])) {
                $f['start'] = RecordsService::START_STATES[$res['table']];
            }

            return $f;
        }, $fields);
    }

    public function index(Request $request, string $module, string $table): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'read');
        if ($request->query('export') === '1' && (int) $request->query('page', 1) <= 1) {
            $this->exportNotice($res);
        }

        return response()->json($this->records->list($res, $request->query()));
    }

    /**
     * M-AUD §10 «Exportación masiva de datos personales»: al exportar la lista completa de una tabla con datos personales
     * (trabajadores, contratistas, participantes externos o con campos cifrados) queda en la bitácora y se avisa por correo
     * a los administradores de la cuenta.
     */
    private function exportNotice(array $res): void
    {
        $personal = in_array($res['table'], ['workers', 'contractor_workers', 'external_learners'], true)
            || collect($res['fields'] ?? [])->contains(fn ($f) => ! empty($f['encrypted']));
        try {
            $ctx = app(CompanyContext::class);
            // M-AUD: toda exportación de una lista queda en la bitácora (con sus filtros); la de datos personales además avisa.
            DB::insert(
                "insert into audit_logs (company_id, actor_user_id, actor_role, actor_type, action, module_code, entity_type, changes, ip, user_agent)
                 values (?, ?, ?, 'user', 'export', ?, ?, ?::jsonb, ?::inet, ?)",
                [$ctx->companyId, (string) auth()->id(), $ctx->roleCode, $res['module'], $res['table'],
                    json_encode(['personal_data' => $personal, 'filters' => array_diff_key(request()->query(), array_flip(['export', 'page', 'per_page']))], JSON_UNESCAPED_UNICODE),
                    request()->ip(), mb_substr((string) request()->userAgent(), 0, 300)]
            );
            if (! $personal) {
                return;
            }
            $who = DB::selectOne('select full_name from users where id = ?', [(string) auth()->id()])?->full_name ?? 'Un usuario';
            $label = $res['title'] ?? $res['table'];
            Notify::users(Notify::roles(['account_admin']), 'aud.mass_export', 'AUD', $ctx->companyId, 'Exportación de datos personales',
                "{$who} exportó la lista completa de «{$label}», que tiene datos personales.", '/configuracion/auditoria', 'high',
                'aud.mass_export:'.auth()->id().':'.$res['table'].':'.now()->format('YmdHi'), null, true);
        } catch (\Throwable) {
        }
    }

    public function show(Request $request, string $module, string $table, string $id): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'read');
        $data = $this->records->find($res, $id, decrypt: $this->records->abilities($res)['update']);
        AuditorWorkspace::viewed($res['table'], (string) $data['id']);

        return $this->versioned($res, $data);
    }

    public function store(Request $request, string $module, string $table): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'create');

        return response()->json(['data' => $this->records->create($res, $request->all())], 201);
    }

    /**
     * PATCH con control de concurrencia (docs/08 §6): If-Match con el ETag que entregó la ficha, o «row_version» en el cuerpo.
     * Si otra persona cambió el registro entretanto → 409 conflict y no se guarda. Sin ninguno de los dos, se guarda como siempre.
     */
    public function update(Request $request, string $module, string $table, string $id): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'update');
        $input = $request->all();
        $expected = RecordsService::ifMatch($request->header('If-Match')) ?? (is_string($input['row_version'] ?? null) ? $input['row_version'] : null);
        unset($input['row_version'], $input['sole_reason']);   // sole_reason lo lee Approvers::secondPerson

        return $this->versioned($res, $this->records->update($res, $id, $input, $expected));
    }

    /** Respuesta de un registro con su versión (data.row_version) y la cabecera ETag para el siguiente If-Match. */
    private function versioned(array $res, array $data): JsonResponse
    {
        $v = RecordsService::rowVersion($res, (string) $data['id']);
        if ($v === null) {
            return response()->json(['data' => $data]);
        }

        return response()->json(['data' => $data + ['row_version' => $v]])->header('ETag', '"'.$v.'"');
    }

    public function destroy(Request $request, string $module, string $table, string $id): Response
    {
        $res = $this->resource($request, $module, $table, 'delete');
        $this->records->delete($res, $id);

        return response()->noContent();
    }

    public function trace(Request $request, string $module, string $table, string $id): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'read');
        $this->records->find($res, $id);

        return response()->json(['data' => app(TraceService::class)->trace($res, $id)]);
    }

    /**
     * Historial del registro (docs/07 §3.2, pestaña «Historial»): línea de tiempo desde la bitácora. Lo ve quien puede
     * ver el registro. Los valores de campos cifrados no se muestran (solo que cambiaron).
     */
    public function history(Request $request, string $module, string $table, string $id): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'read');
        $this->records->find($res, $id);
        $hidden = [...array_column(array_filter($res['fields'], fn ($f) => ! empty($f['encrypted'])), 'name'), ...SupportPrivacy::hiddenFields($table)];
        $fields = array_column($res['fields'], null, 'name');
        $show = function (string $k, mixed $v) use ($fields): mixed {
            if ($v === null || ! is_scalar($v)) {
                return $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            foreach ($fields[$k]['options'] ?? [] as $o) {
                if ((string) $o['value'] === (string) $v) {
                    return $o['label'];
                }
            }

            return is_bool($v) ? ($v ? 'Sí' : 'No') : $v;
        };
        $rows = DB::select('select a.occurred_at, a.action, a.changes, a.actor_role, a.is_support_session, u.full_name as actor_name
            from audit_logs a left join users u on u.id = a.actor_user_id
            where a.entity_type = ? and a.entity_id = ? order by a.occurred_at desc, a.chain_seq desc limit 100', [$table, $id]);

        return response()->json(['data' => array_map(function ($r) use ($hidden, $fields, $show) {
            $out = [];
            foreach ((array) (json_decode((string) $r->changes, true) ?: []) as $k => $v) {
                if ($k === 'sole_reason') {
                    $out[] = ['field' => 'Lo aprobó quien lo preparó, por ser la única persona con permiso. Motivo', 'from' => null, 'to' => (string) $v];

                    continue;
                }
                if (in_array($k, ['updated_at', 'updated_by', 'created_at', 'created_by', 'company_id', 'id', 'row_version'], true) || ! isset($fields[$k])) {
                    continue;
                }
                $secret = in_array($k, $hidden, true) || ($fields[$k]['type'] ?? '') === 'ref';
                $pair = is_array($v) && array_key_exists('to', $v) ? $v : ['from' => null, 'to' => $v];
                $out[] = ['field' => $fields[$k]['label'] ?? $k, 'from' => $secret ? null : $show($k, $pair['from']), 'to' => $secret ? null : $show($k, $pair['to'])];
            }

            return ['occurred_at' => $r->occurred_at, 'action' => $r->action, 'actor' => $r->actor_name ?? 'Sistema', 'actor_role' => $r->actor_role, 'support' => (bool) $r->is_support_session, 'changes' => array_slice($out, 0, 12)];
        }, $rows)]);
    }

    public function options(Request $request, string $module, string $table, string $field): JsonResponse
    {
        $res = $this->resource($request, $module, $table, 'read');

        return response()->json(['data' => $this->records->options($res, $field, $request->query('q'), $request->query('id'))]);
    }

    /** Sin permiso de aprobar, los estados de aprobación se ven pero no se eligen (RecordsService::APPROVAL_STATES). */
    private static function approvalOptions(array $res, array $can): array
    {
        $states = RecordsService::APPROVAL_STATES[$res['table']] ?? [];
        if ($states === [] || $can['approve']) {
            return $res['fields'];
        }

        return array_map(fn ($f) => $f['name'] !== 'status' ? $f : ['options' => array_map(
            fn ($o) => in_array($o['value'], $states, true) ? array_merge($o, ['disabled' => true, 'label' => $o['label'].' (lo aprueba otro rol)']) : $o, $f['options'] ?? [])] + $f, $res['fields']);
    }

    public function resource(Request $request, string $module, string $table, string $action): array
    {
        $res = Registry::resource($module, $table);
        $this->gate($request, $module);
        $this->records->authorize($res, $action);

        return $res;
    }

    /** Mismo control de plan que el middleware module:XXX (habilitado / solo lectura / bloqueado). */
    public function gate(Request $request, string $module): void
    {
        if (Registry::tables($module) === []) {
            throw ApiProblem::notFound('Ese módulo no tiene registros.');
        }
        app(FeatureGate::class)->handle($request, fn () => new Response, strtoupper($module));
    }
}
