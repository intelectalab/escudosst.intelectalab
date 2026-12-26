<?php

namespace App\Modules\AUL\Scorm;

use App\Core\Http\ApiProblem;
use App\Core\Support\FieldCipher;
use App\Core\Support\LegalParams;
use App\Core\Support\Xlsx;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\AUL\Forum\ForumAccess;
use App\Modules\AUL\Forum\Forums;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declaraciones xAPI (SCR-AUL-25) y conexión con el LRS de la empresa (SCR-AUL-26):
 *  GET  /aul/admin/xapi                 declaraciones con el participante seudonimizado {course_id?, enrollment_id?, verb?, page?}
 *  GET  /aul/admin/xapi/export.xlsx     las mismas, en Excel
 *  GET  /aul/admin/lrs                  conexión, pendientes e historial de envíos (la contraseña nunca vuelve)
 *  PUT  /aul/admin/lrs                  {base_url, statements_path, xapi_version, username?, password?, forward, enabled}
 *  POST /aul/admin/lrs/test             probar
 *  POST /aul/admin/lrs/forward          enviar ahora lo pendiente
 */
class StatementsController extends Controller
{
    private const PAGE = 50;

    private const EXPORT_MAX = 5000;

    public function index(Request $request): JsonResponse
    {
        [$from, $bind] = $this->query($request);
        $page = max(1, (int) $request->query('page', '1'));
        $total = (int) DB::selectOne("select count(*) as n {$from}", $bind)->n;
        $rows = DB::select(self::COLUMNS." {$from} order by s.statement_timestamp desc, s.id desc limit ".self::PAGE.' offset '.(($page - 1) * self::PAGE), $bind);
        [$mine, $b] = ForumAccess::staffCourses('c.id');

        return response()->json(['data' => $rows, 'meta' => ['page' => $page, 'pages' => max(1, (int) ceil($total / self::PAGE)), 'total' => $total,
            'courses' => DB::select("select c.id, c.title from courses c where c.deleted_at is null and exists (select 1 from xapi_statements s join course_enrollments e on e.id = s.enrollment_id where e.course_id = c.id){$mine} order by c.title", $b),
            'verbs' => array_column(DB::select('select distinct verb_id from xapi_statements order by 1 limit 200'), 'verb_id'),
            'can' => ['export' => ForumAccess::has('xapi_statements.export'), 'lrs' => ForumAccess::has('lms_connections.read')]]]);
    }

    public function export(Request $request): Response
    {
        [$from, $bind] = $this->query($request);
        $rows = DB::select(self::COLUMNS." {$from} order by s.statement_timestamp desc, s.id desc limit ".self::EXPORT_MAX, $bind);
        $yes = fn (?bool $v) => $v === null ? '' : ($v ? 'Sí' : 'No');
        $out = [['Declaraciones xAPI del aula'], ['El participante va con un código: sin nombre, documento ni correo.'], [],
            ['Fecha', 'Curso', 'Lección', 'Participante', 'Verbo', 'Actividad', 'Nota (0 a 100)', 'Aprobó', 'Terminó', 'Segundos', 'Anulada', 'Enviada al LRS', 'Identificador']];
        foreach ($rows as $r) {
            $out[] = [now()->parse($r->at)->setTimezone('America/Lima')->format('d/m/Y H:i'), $r->course, $r->lesson, $r->actor, $r->verb ?? $r->verb_id, $r->object ?? $r->object_id, $r->score === null ? '' : (float) $r->score, $yes($r->success), $yes($r->completion),
                $r->seconds ?? '', $r->voided ? 'Sí' : '', $r->forwarded_at ? now()->parse($r->forwarded_at)->setTimezone('America/Lima')->format('d/m/Y H:i') : ($r->forward_error ?? ''), $r->statement_uuid];
        }
        Forums::audit('aul.xapi_exported', 'xapi_statements', null, ['rows' => count($rows)]);

        return response(Xlsx::build('Declaraciones', $out, 4), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => 'attachment; filename="declaraciones-xapi.xlsx"']);
    }

    public function lrs(): JsonResponse
    {
        $k = Lrs::connection();
        $set = $k ? json_decode($k->settings ?: '{}', true) ?: [] : [];
        $history = $k ? DB::select("select a.occurred_at as at, u.full_name as actor, a.changes from audit_logs a left join users u on u.id = a.actor_user_id where a.entity_type = 'lms_connections' and a.entity_id = ? and a.action = 'lms_sync' order by a.occurred_at desc limit 50", [$k->id]) : [];

        return response()->json(['data' => [
            'connection' => $k ? ['base_url' => $k->base_url, 'statements_path' => $k->lrs_statements_endpoint, 'xapi_version' => $k->xapi_version, 'status' => $k->status, 'forward' => (bool) $k->forward_statements, 'username' => $set['username'] ?? null,
                'last_tested_at' => $k->last_tested_at, 'last_sync_at' => $k->last_sync_at, 'last_sync_status' => $k->last_sync_status, 'last_error' => $k->last_error,
                'pending' => $k->forward_statements ? (int) DB::selectOne('select count(*) as n from xapi_statements where forwarded_at is null and forward_error is null and created_at >= ?::timestamptz', [$set['forward_since'] ?? $k->created_at])->n : 0] : null,
            'forward_default' => LegalParams::flag('aul.xapi_forward_to_lrs', false),
            'history' => array_map(fn ($h) => ['at' => $h->at, 'actor' => $h->actor] + array_intersect_key(json_decode($h->changes ?? '{}', true) ?: [], array_flip(['sent', 'rejected', 'pending', 'status', 'error'])), $history),
            'can' => ['update' => ForumAccess::has('lms_connections.update'), 'test' => ForumAccess::has('lms_connections.verify'), 'sync' => ForumAccess::has('lms_connections.sync')],
        ]]);
    }

    public function saveLrs(Request $request): JsonResponse
    {
        $d = $request->validate([
            'base_url' => ['required', 'string', 'max:300', 'regex:#^https://[^\s/?\#]+[^\s?\#]*$#i'], 'statements_path' => ['required', 'string', 'max:200', 'regex:#^/[^\s?\#]*$#'], 'xapi_version' => ['required', 'regex:/^(1\.0\.[0-3]|2\.0\.0)$/'],
            'username' => ['nullable', 'string', 'max:200', 'not_regex:/:/'], 'password' => ['nullable', 'string', 'max:300'], 'forward' => ['required', 'boolean'], 'enabled' => ['required', 'boolean'],
        ], ['base_url.required' => 'Escribe la dirección del LRS.', 'base_url.regex' => 'La dirección debe empezar con https://', 'statements_path.required' => 'Escribe la ruta de declaraciones.', 'statements_path.regex' => 'La ruta empieza con /, por ejemplo /statements',
            'xapi_version.*' => 'Elige la versión de xAPI.', 'username.not_regex' => 'El usuario no puede llevar dos puntos.']);
        $k = Lrs::connection();
        $set = $k ? json_decode($k->settings ?: '{}', true) ?: [] : [];
        $url = rtrim(trim($d['base_url']), '/');
        $user = trim((string) ($d['username'] ?? ''));
        $pass = (string) ($d['password'] ?? '');
        // La contraseña guardada no viaja a otra dirección ni con otro usuario: si cambian, hay que escribirla de nuevo.
        $moved = ! $k || $k->base_url !== $url || ($set['username'] ?? '') !== $user;
        if ($user === '') {
            throw Forums::invalid('username', 'Escribe el usuario o la clave de acceso del LRS.');
        }
        if ($moved && $pass === '') {
            throw Forums::invalid('password', $k ? 'Cambiaste la dirección o el usuario: escribe de nuevo la contraseña.' : 'Escribe la contraseña o el secreto del LRS.');
        }
        $same = $k && ! $moved && $pass === '' && $k->lrs_statements_endpoint === $d['statements_path'] && $k->xapi_version === $d['xapi_version'];
        $status = ! $d['enabled'] ? 'disabled' : ($same && $k->status === 'active' ? 'active' : 'draft');
        if ($d['forward'] && ! ($k->forward_statements ?? false)) {
            $set['forward_since'] = now()->toIso8601String();   // se envía lo que llegue desde ahora, no lo anterior
        }
        $set = ['username' => $user, 'fail_count' => 0] + $set;
        $row = ['base_url' => $url, 'lrs_statements_endpoint' => $d['statements_path'], 'xapi_version' => $d['xapi_version'], 'forward_statements' => $d['forward'], 'settings' => json_encode($set, JSON_UNESCAPED_UNICODE), 'status' => $status, 'updated_by' => ForumAccess::me()]
            + ($pass !== '' ? ['token_enc' => FieldCipher::encrypt("{$user}:{$pass}")] : []);
        if ($k) {
            DB::table('lms_connections')->where('id', $k->id)->update($row);
        } else {
            DB::table('lms_connections')->insert($row + ['company_id' => app(CompanyContext::class)->companyId, 'provider' => 'lrs_xapi', 'name' => 'LRS', 'credentials_secret_ref' => 'app-encrypted://lms_connections/token_enc', 'sync_direction' => 'export',
                'sync_enrollments' => false, 'sync_grades' => false, 'created_by' => ForumAccess::me()]);
        }
        Forums::audit('lms_connection_saved', 'lms_connections', (string) Lrs::connection()?->id, ['base_url' => $url, 'password_changed' => $pass !== '', 'forward' => $d['forward'], 'status' => $status]);

        return $this->lrs();
    }

    public function testLrs(): JsonResponse
    {
        $k = Lrs::connection() ?? throw ApiProblem::notFound('Primero guarda la conexión.');
        try {
            Lrs::test($k);
            DB::update("update lms_connections set status = case when status = 'disabled' then status else 'active' end, last_tested_at = now(), last_error = null, settings = settings || '{\"fail_count\": 0}'::jsonb where id = ?", [$k->id]);

            return response()->json(['data' => ['ok' => true, 'message' => 'Conexión correcta con el LRS.']]);
        } catch (RuntimeException $e) {
            DB::update("update lms_connections set status = case when status = 'disabled' then status else 'error' end, last_tested_at = now(), last_error = ? where id = ?", [mb_substr($e->getMessage(), 0, 300), $k->id]);

            return response()->json(['data' => ['ok' => false, 'message' => mb_substr($e->getMessage(), 0, 300)]]);
        }
    }

    public function forward(): JsonResponse
    {
        $k = Lrs::connection() ?? throw ApiProblem::notFound('Primero guarda la conexión.');
        if ($k->status !== 'active' || ! $k->forward_statements) {
            throw new ApiProblem(409, 'conflict', 'El envío no está activo', 'Prueba la conexión y activa «Enviar las declaraciones».');
        }

        return response()->json(['data' => Lrs::forward($k, ForumAccess::me())]);
    }

    private const COLUMNS = 'select s.id, s.statement_uuid, s.statement_timestamp as at, s.actor_account_name as actor, s.verb_id, s.verb_display as verb, s.object_id, s.object_name as object, coalesce(round(s.result_score_scaled * 100, 2), s.result_score_raw) as score,
        s.result_success as success, s.result_completion as completion, s.result_duration_seconds as seconds, s.forwarded_at, s.forward_error, s.enrollment_id, c.title as course, l.title as lesson, s.voided_statement_uuid is not null as is_void,
        exists (select 1 from xapi_statements v where v.company_id = s.company_id and v.voided_statement_uuid = s.statement_uuid) as voided';

    /** @return array{0: string, 1: list<mixed>} */
    private function query(Request $request): array
    {
        $d = $request->validate(['course_id' => ['nullable', 'uuid'], 'enrollment_id' => ['nullable', 'uuid'], 'verb' => ['nullable', 'string', 'max:500'], 'page' => ['nullable', 'integer', 'min:1']]);
        [$mine, $bind] = ForumAccess::staffCourses('e.course_id');
        $sql = "from xapi_statements s join course_enrollments e on e.id = s.enrollment_id join courses c on c.id = e.course_id left join course_lessons l on l.id = s.lesson_id where true{$mine}";
        foreach (['course_id' => 'e.course_id', 'enrollment_id' => 's.enrollment_id', 'verb' => 's.verb_id'] as $k => $col) {
            if (! empty($d[$k])) {
                $sql .= " and {$col} = ?";
                $bind[] = $d[$k];
            }
        }

        return [$sql, $bind];
    }
}
