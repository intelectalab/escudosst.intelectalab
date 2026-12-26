<?php

namespace App\Modules\API;

use App\Core\Http\ApiProblem;
use App\Core\Tenancy\CompanyContext;
use App\Core\Tenancy\DbContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\REC\RecordsService;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\WorkerRules;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * API para integraciones de la empresa (complemento API). Contrato: api/openapi.yaml.
 * Se sirve en /api/public/v1 (vigente) y en /api/v1/ext/v1 (compatibilidad); las rutas están en public_routes.php.
 *  GET /ext/v1/{resource}?updated_since=AAAA-MM-DDTHH:MM:SS&limit=100&cursor=…   (paginación por cursor, docs/08 §5; «page» se
 *      mantiene por compatibilidad). meta: {limit, has_more, next_cursor} y page (sin cursor).
 *  recursos: workers, sites, areas, positions, events, actions, inspections, trainings, training_sessions, attendances, credentials (fotochecks),
 *  access_events (ingresos en garita) y
 *  fitness_status (solo la aptitud: estado, restricciones laborales y vigencia; RN-API-01: alcance «fitness.read» explícito y
 *  aprobado por la empresa; «read» o «*» no la abren).
 * Cabeceras: X-Company-Id (ID de la empresa), X-Api-Key (ck_…) y X-Api-Secret (sk_…), que se crean en
 * «API e integraciones › Clientes». El cliente debe estar activo, sin vencer, con permiso para el recurso
 * («workers.read», «credentials.read»…; «read» o «*» dan lectura de todos) y, si tiene IPs permitidas, llamar desde una
 * de ellas. Nunca se devuelven datos de salud (RN-API-01) ni documentos completos. Cada consulta suma al uso del cliente
 * por día y recurso (§11).
 */
class ExternalApiController extends Controller
{
    private const RESOURCES = [
        'workers' => ['select id, full_name, document_last4, status, current_site_id as site_id, current_area_id as area_id, current_position_id as position_id, updated_at
                         from workers where deleted_at is null', 'updated_at'],
        // ESC-API-05: la estructura de la empresa, para enlazar a cada trabajador con su sede, área y puesto.
        'sites' => ['select id, code, name, status, updated_at from sites where deleted_at is null', 'updated_at'],
        'areas' => ['select id, site_id, parent_area_id, code, name, status, updated_at from areas where deleted_at is null', 'updated_at'],
        'positions' => ['select id, area_id, code, name, description, functions, occupational_group, is_critical, requires_emo, requires_sctr, status, updated_at
                           from positions where deleted_at is null', 'updated_at'],
        // RN-API-01: solo la aptitud vigente (apto / apto con restricciones / no apto / pendiente / vencida), la restricción en términos
        // laborales y su vigencia. Nunca diagnósticos, resultados ni datos del examen.
        'fitness_status' => ['select id, worker_id, status, work_restrictions, valid_from, valid_until, updated_at
                                from fitness_status where deleted_at is null and is_current', 'updated_at'],
        'events' => ['select id, code, event_type, occurred_at, site_id, area_id, status, lost_days, injured_count, notification_deadline_at, updated_at
                        from sst_events where deleted_at is null', 'updated_at'],
        'actions' => ['select id, code, title, source_type, priority, status, due_on, effectiveness, completed_at, verified_at, updated_at
                         from corrective_actions where deleted_at is null', 'updated_at'],
        'inspections' => ['select id, code, title, inspection_type, site_id, scheduled_on, completed_at, score_pct, status, updated_at
                             from inspections where deleted_at is null', 'updated_at'],
        'trainings' => ['select id, code, title, training_type, modality, duration_minutes, status, updated_at from trainings where deleted_at is null', 'updated_at'],
        'training_sessions' => ['select id, training_id, session_number, starts_at, ends_at, site_id, location, instructor_name, capacity, status, updated_at
                                   from training_sessions where deleted_at is null', 'updated_at'],
        'attendances' => ['select id, session_id, worker_id, contractor_worker_id, attended, check_in_at, check_in_method, hours, source, updated_at
                             from training_attendances where deleted_at is null', 'updated_at'],
        // M-FOT: estado del fotocheck (sin el token del QR).
        'credentials' => ['select id, credential_number, credential_type_id, worker_id, contractor_worker_id, valid_from, expires_on, status, blocking_reasons, updated_at
                             from credentials where deleted_at is null', 'updated_at'],
        // M-ING: ingresos y salidas registrados en garita.
        'access_events' => ['select id, access_point_id, occurred_at, direction, subject_type, worker_id, contractor_worker_id, credential_id, result, deny_codes, is_offline
                               from access_events where true', 'occurred_at'],
    ];

    /** RN-API-01: recursos que nunca salen por la API (datos de salud). */
    private const MEDICAL = ['medical_exams', 'medical_exam_orders', 'medical_exam_results', 'clinical_notes', 'emo', 'fitness'];

    /** Recursos que no se abren con «read» ni «*»: piden su alcance propio y la aprobación de la empresa (RN-API-01). */
    private const EXPLICIT = ['fitness_status' => 'fitness.read'];

    /** Recursos que se leen y escriben con el alcance de otro: sesiones y asistencias van con el de capacitaciones. */
    private const SCOPE_OF = ['training_sessions' => 'trainings', 'attendances' => 'trainings', 'sites' => 'areas'];

    /**
     * docs/09 §7: escrituras de capacitaciones, sesiones y asistencias (alcance trainings.write), con las mismas reglas que las
     * pantallas de CAP (RecordsService). Campos que acepta cada una; los de solo lectura (origen, minutos en el aula…) no.
     */
    private const WRITES = [
        'areas' => ['areas', ['site_id', 'parent_area_id', 'code', 'name', 'status'], 'TEN'],
        'positions' => ['positions', ['area_id', 'code', 'name', 'description', 'functions', 'occupational_group', 'is_critical', 'requires_emo', 'requires_sctr', 'status'], 'TEN'],
        'trainings' => ['trainings', ['code', 'title', 'training_type', 'topic', 'description', 'is_legal_mandatory', 'modality', 'duration_minutes',
            'provider_type', 'provider_name', 'provider_ruc', 'instructor_name', 'passing_score', 'certificate_validity_months', 'status']],
        'training_sessions' => ['training_sessions', ['training_id', 'session_number', 'starts_at', 'ends_at', 'site_id', 'location', 'virtual_url',
            'instructor_name', 'capacity', 'status', 'out_of_hours_reason']],
        'attendances' => ['training_attendances', ['session_id', 'worker_id', 'contractor_worker_id', 'attended', 'check_in_at', 'check_in_method', 'hours']],
    ];

    private const MAX_LIMIT = 200;

    public function index(Request $request, string $resource): JsonResponse
    {
        if (in_array($resource, self::MEDICAL, true)) {
            throw ApiProblem::forbidden('Los datos de salud no se entregan por la API.');
        }
        [$sql, $col] = self::RESOURCES[$resource] ?? throw ApiProblem::notFound('Recurso desconocido. Disponibles: '.implode(', ', array_keys(self::RESOURCES)).'.');

        return $this->authenticated($request, $resource, function () use ($request, $sql, $col, $resource) {
            $bind = [];
            if ($since = $request->query('updated_since')) {
                if (! strtotime((string) $since)) {
                    throw ApiProblem::badRequest('updated_since debe ser una fecha y hora (ISO 8601).');
                }
                $sql .= " and {$col} >= ?";
                $bind[] = date(DATE_ATOM, strtotime((string) $since));
            }
            $limitIn = $request->query('limit');
            if ($limitIn !== null && (! ctype_digit((string) $limitIn) || (int) $limitIn < 1 || (int) $limitIn > self::MAX_LIMIT)) {
                throw ApiProblem::badRequest('limit va de 1 a '.self::MAX_LIMIT.'.');
            }
            $limit = $limitIn === null ? 100 : (int) $limitIn;
            $meta = ['limit' => $limit];
            // docs/08 §5: paginación por cursor (opaco). «page» queda por compatibilidad con integraciones anteriores.
            if (($cursor = $request->query('cursor')) !== null) {
                [$after, $afterId] = self::decodeCursor((string) $cursor);
                $sql .= " and ({$col}, id) > (?::timestamptz, ?::uuid)";
                array_push($bind, $after, $afterId);
                $offset = 0;
            } else {
                $page = max(1, (int) $request->query('page', 1));
                $offset = ($page - 1) * $limit;
                $meta['page'] = $page;
            }
            $rows = DB::select($sql." order by {$col}, id limit ".($limit + 1).' offset '.$offset, $bind);
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            if ($resource === 'workers' && $rows) {
                // Versión de cada trabajador para If-Match en PATCH /ext/v1/workers/{id} (docs/08 §6).
                $v = RecordsService::rowVersions(Registry::resource('TRB', 'workers'), array_column($rows, 'id'));
                foreach ($rows as $r) {
                    $r->row_version = $v[$r->id] ?? null;
                }
            }
            $last = end($rows);
            $meta += ['has_more' => $more, 'next_cursor' => $more && $last ? self::encodeCursor((string) $last->{$col}, (string) $last->id) : null];

            return response()->json(['data' => $rows, 'meta' => $meta]);
        });
    }

    private static function encodeCursor(string $value, string $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$value, $id])), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string} */
    private static function decodeCursor(string $cursor): array
    {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $v = $raw === false ? null : json_decode($raw, true);
        if (! is_array($v) || count($v) !== 2 || ! is_string($v[0]) || ! strtotime($v[0]) || ! is_string($v[1]) || ! Str::isUuid($v[1])) {
            throw ApiProblem::badRequest('El cursor no es válido: usa el valor next_cursor de la respuesta anterior.');
        }

        return $v;
    }

    /**
     * Credenciales: «Authorization: Bearer at_…» (token OAuth2 de POST /ext/oauth/token) o X-Api-Key + X-Api-Secret; siempre con
     * X-Company-Id. $action read|write: leer pide «recurso.read», «read» o «*»; escribir pide «recurso.write», «write» o «*».
     */
    private function authenticated(Request $request, string $resource, callable $fn, string $action = 'read'): JsonResponse
    {
        $company = (string) $request->header('X-Company-Id');
        $bearer = (string) $request->bearerToken();
        $key = (string) $request->header('X-Api-Key');
        $secret = (string) $request->header('X-Api-Secret');
        $useToken = str_starts_with($bearer, 'at_');
        if (! Str::isUuid($company) || (! $useToken && ($key === '' || $secret === ''))) {
            throw new ApiProblem(401, 'unauthenticated', 'Faltan credenciales', 'Envía X-Company-Id y un token Bearer (POST /ext/oauth/token) o X-Api-Key y X-Api-Secret.');
        }
        $limiterKey = 'ext-api-any:'.($useToken ? substr(hash('sha256', $bearer), 0, 24) : $key);
        // Tope general por credencial antes de tocar la base (protege contra claves inventadas).
        if (RateLimiter::tooManyAttempts($limiterKey, 600)) {
            throw new ApiProblem(429, 'too_many_requests', 'Demasiadas consultas', 'Espera un minuto antes de seguir consultando.');
        }
        RateLimiter::hit($limiterKey, 60);

        $out = DB::transaction(function () use ($company, $key, $secret, $bearer, $useToken, $request, $fn, $resource, $action) {
            DbContext::setCompany($company);
            if ($useToken) {
                $t = DB::selectOne('select api_client_id from api_access_tokens where token_hash = ? and revoked_at is null and expires_at > now()', [hash('sha256', $bearer)]);
                $c = $t ? DB::selectOne('select * from api_clients where id = ? and deleted_at is null', [$t->api_client_id]) : null;
                if (! $c) {
                    throw new ApiProblem(401, 'unauthenticated', 'Token no válido', 'El token no existe, venció o es de otra empresa: pide uno nuevo.');
                }
            } else {
                $c = DB::selectOne('select * from api_clients where client_key = ? and deleted_at is null', [$key]);
                if (! $c || ! hash_equals((string) $c->secret_hash, hash('sha256', $secret))) {
                    throw new ApiProblem(401, 'unauthenticated', 'Credenciales no válidas', 'La clave o el secreto no son correctos para esta empresa.');
                }
            }
            if ($c->status !== 'active' || ($c->expires_at && strtotime($c->expires_at) < time())) {
                throw new ApiProblem(401, 'unauthenticated', 'Cliente inactivo', 'El cliente de la API está revocado o vencido.');
            }
            $scopes = self::scopesOf($c);
            $scoped = self::SCOPE_OF[$resource] ?? $resource;
            $need = isset(self::EXPLICIT[$resource]) ? [self::EXPLICIT[$resource]]
                : ($action === 'write' ? ['write', '*', $scoped.'.write'] : ['read', '*', $scoped.'.read']);
            if (! array_intersect($need, $scopes)) {
                // Se registra el intento rechazado (se confirma la transacción) y luego se responde 403.
                $this->usage($c, $resource, true);

                return null;
            }
            if (! self::ipAllowed($c, (string) $request->ip())) {
                throw new ApiProblem(403, 'forbidden', 'IP no permitida', 'Esta IP no está en la lista de IPs permitidas del cliente.');
            }
            // RN-API-05: límite de consultas por minuto de cada cliente (rate_limit_per_minute; 120 si no se indica).
            $limit = max(1, (int) ($c->rate_limit_per_minute ?: 120));
            if (RateLimiter::tooManyAttempts('ext-api:'.$c->id, $limit)) {
                throw new ApiProblem(429, 'too_many_requests', 'Demasiadas consultas', "Este cliente admite {$limit} consultas por minuto: espera un momento.",
                    ['retry_after' => RateLimiter::availableIn('ext-api:'.$c->id)]);
            }
            RateLimiter::hit('ext-api:'.$c->id, 60);
            // RN-API-01: la aptitud, además del alcance, necesita la aprobación expresa de la empresa.
            if (isset(self::EXPLICIT[$resource]) && empty($c->fitness_approved_at)) {
                throw new ApiProblem(403, 'forbidden', 'Falta la aprobación', 'La lectura de la aptitud por la API aún no fue aprobada por la empresa (administrador de la cuenta o médico ocupacional).');
            }
            DB::update('update api_clients set last_used_at = now() where id = ?', [$c->id]);
            $this->usage($c, $resource, false);
            $module = DB::selectOne("select mode from feature_flags where module_code = 'API' and deleted_at is null")?->mode;
            if ($module !== 'enabled') {
                throw new ApiProblem(403, 'module_not_in_plan', 'API no activa', 'El complemento API no está activo para esta empresa.');
            }

            return $fn($c);
        });

        $verb = $action === 'write' ? 'escribir en' : 'leer';
        $scope = self::EXPLICIT[$resource] ?? (self::SCOPE_OF[$resource] ?? $resource).".{$action}";

        return $out ?? throw new ApiProblem(403, 'forbidden', 'Sin permiso', "El cliente no tiene permiso para {$verb} «{$resource}» (alcance {$scope}).");
    }

    private static function scopesOf(object $c): array
    {
        return array_map('trim', array_filter(explode(',', trim((string) $c->scopes, '{}'))));
    }

    /**
     * POST /ext/oauth/token — OAuth2 «client credentials» (M-API flujo 2): grant_type=client_credentials, client_id (la clave
     * esc_…) y client_secret, con X-Company-Id. Devuelve {access_token, token_type: Bearer, expires_in, scope}.
     */
    public function token(Request $request): JsonResponse
    {
        $company = (string) $request->header('X-Company-Id');
        $id = (string) ($request->input('client_id') ?? $request->getUser() ?? '');
        $secret = (string) ($request->input('client_secret') ?? $request->getPassword() ?? '');
        if ($request->input('grant_type') !== 'client_credentials') {
            return response()->json(['error' => 'unsupported_grant_type', 'error_description' => 'Solo se admite grant_type=client_credentials.'], 400);
        }
        if (! Str::isUuid($company) || $id === '' || $secret === '') {
            return response()->json(['error' => 'invalid_request', 'error_description' => 'Envía X-Company-Id, client_id y client_secret.'], 400);
        }
        if (RateLimiter::tooManyAttempts('ext-token:'.$id, 30)) {
            return response()->json(['error' => 'slow_down', 'error_description' => 'Demasiados intentos: espera un minuto.'], 429);
        }
        RateLimiter::hit('ext-token:'.$id, 60);

        $ip = (string) request()->ip();

        return DB::transaction(function () use ($company, $id, $secret, $ip) {
            DbContext::setCompany($company);
            $c = DB::selectOne('select * from api_clients where client_key = ? and deleted_at is null', [$id]);
            if (! $c || ! hash_equals((string) $c->secret_hash, hash('sha256', $secret)) || $c->status !== 'active' || ($c->expires_at && strtotime($c->expires_at) < time())) {
                return response()->json(['error' => 'invalid_client', 'error_description' => 'Cliente, secreto o empresa no válidos, o cliente revocado.'], 401);
            }
            if (! self::ipAllowed($c, $ip)) {
                return response()->json(['error' => 'access_denied', 'error_description' => 'Esta IP no está en la lista de IPs permitidas del cliente.'], 403);
            }
            $ttl = max(5, (int) config('escudo.api_token_minutes', 60));
            $token = 'at_'.Str::random(48);
            $scopes = self::scopesOf($c);
            DB::insert('insert into api_access_tokens (company_id, api_client_id, token_hash, scopes, expires_at) values (?, ?, ?, ?::text[], now() + make_interval(mins => ?::int))',
                [$c->company_id, $c->id, hash('sha256', $token), '{'.implode(',', $scopes).'}', $ttl]);

            return response()->json(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl * 60, 'scope' => implode(' ', $scopes)]);
        });
    }

    /** M-API: la IP de origen está en la lista de IP permitidas del cliente (IP sola o rango CIDR); sin lista, se acepta cualquiera. */
    private static function ipAllowed(object $c, string $ip): bool
    {
        $ips = array_values(array_filter(array_map('trim', explode(',', trim((string) $c->allowed_ips, '{}')))));

        return $ips === [] || IpUtils::checkIp($ip, $ips);
    }

    /** Campos que un sistema externo (planillas, ERP) puede escribir en un trabajador. Nunca datos de salud. */
    private const WORKER_FIELDS = ['document_type', 'document_number', 'first_name', 'paternal_last_name', 'maternal_last_name', 'birth_on', 'sex', 'nationality',
        'phone_e164', 'personal_email', 'employee_code', 'hire_on', 'termination_on', 'termination_reason', 'employment_type', 'contract_type',
        'current_site_id', 'current_area_id', 'current_position_id', 'status'];

    /** POST /ext/v1/workers — alta de un trabajador (alcance workers.write); acepta Idempotency-Key (RN-API-06). */
    public function storeWorker(Request $request): JsonResponse
    {
        return $this->authenticated($request, 'workers', fn (object $c) => $this->idempotent($request, $c, function () use ($request, $c) {
            $row = $this->asClient($c, fn () => app(RecordsService::class)->create(Registry::resource('TRB', 'workers'),
                array_intersect_key($request->all(), array_flip(self::WORKER_FIELDS))));

            return [201, ['data' => ['id' => $row['id'], 'full_name' => $row['full_name'] ?? null, 'status' => $row['status'] ?? null]]];
        }), 'write');
    }

    /**
     * PATCH /ext/v1/workers/{id} — cambio de datos laborales (cargo, área, sede, cese…), con las mismas reglas que la ficha.
     * Concurrencia (docs/08 §6): con «If-Match: <row_version>» (el ETag o row_version de la lista), si el trabajador cambió
     * entretanto responde 409 conflict y no escribe. La respuesta trae el ETag nuevo.
     */
    public function updateWorker(Request $request, string $id): JsonResponse
    {
        $res = $this->authenticated($request, 'workers', fn (object $c) => $this->idempotent($request, $c, function () use ($request, $c, $id) {
            if (! Str::isUuid($id)) {
                throw ApiProblem::notFound('El trabajador no existe.');
            }
            $resource = Registry::resource('TRB', 'workers');
            $row = $this->asClient($c, fn () => app(RecordsService::class)->update($resource, $id,
                array_intersect_key($request->all(), array_flip(array_diff(self::WORKER_FIELDS, ['document_type', 'document_number']))),
                RecordsService::ifMatch($request->header('If-Match'))));

            return [200, ['data' => ['id' => $row['id'], 'full_name' => $row['full_name'] ?? null, 'status' => $row['status'] ?? null,
                'row_version' => RecordsService::rowVersion($resource, $row['id'])]]];
        }), 'write');
        $v = $res->getData(true)['data']['row_version'] ?? null;

        return $v ? $res->header('ETag', '"'.$v.'"') : $res;
    }

    private const BATCH_MAX = 100;

    /**
     * POST /public/v1/workers/batch — hasta 100 trabajadores en una llamada (ESC-API-05). Cada fila se busca por su documento: si
     * existe se actualiza (con termination_on queda cesado, sin borrar nada) y si no, se da de alta. Una fila con error no detiene
     * a las demás: la respuesta y GET /workers/batch/{id} traen el detalle, para corregir y reenviar solo las que fallaron.
     */
    public function storeWorkerBatch(Request $request): JsonResponse
    {
        return $this->authenticated($request, 'workers', fn (object $c) => $this->idempotent($request, $c, function () use ($request, $c) {
            $rows = $request->input('rows');
            if (! is_array($rows) || ! array_is_list($rows) || $rows === [] || count($rows) > self::BATCH_MAX) {
                $msg = 'Envía en «rows» una lista de 1 a '.self::BATCH_MAX.' trabajadores.';
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['rows' => [$msg]]]);
            }
            $id = $this->asClient($c, fn () => [$this->runBatch($c, $rows)])[0];

            return [200, ['data' => $this->batchOut($c, $id)]];
        }), 'write');
    }

    /** GET /public/v1/workers/batch/{id} — resultado por fila de un lote de este mismo cliente. */
    public function workerBatch(Request $request, string $id): JsonResponse
    {
        return $this->authenticated($request, 'workers', fn (object $c) => response()->json(['data' => $this->batchOut($c, $id)]), 'write');
    }

    /** @param list<mixed> $rows */
    private function runBatch(object $c, array $rows): string
    {
        $uid = (string) auth()->id();
        $batch = DB::selectOne("insert into bulk_imports (company_id, import_type, template_version, mode, status, total_rows, options, started_by, started_at, created_by, updated_by)
                                values (?, 'workers', 'API', 'upsert', 'importing', ?, ?::jsonb, ?, now(), ?, ?) returning id",
            [$c->company_id, count($rows), json_encode(['api_client_id' => $c->id, 'api_client' => $c->name], JSON_UNESCAPED_UNICODE), $uid, $uid, $uid])->id;
        $n = ['created' => 0, 'updated' => 0, 'terminated' => 0, 'error' => 0];
        foreach ($rows as $i => $row) {
            $row = is_array($row) ? $row : [];
            $doc = is_scalar($row['document_number'] ?? null) ? trim((string) $row['document_number']) : '';
            $type = is_string($row['document_type'] ?? null) ? strtoupper($row['document_type']) : 'DNI';
            $worker = null;
            $errors = [];
            try {
                // Cada fila en su propio punto de guardado: la que falla se deshace sola.
                [$result, $worker] = DB::transaction(fn () => $this->batchRow($row, $type, $doc));
            } catch (ApiProblem $e) {
                $result = 'error';
                $errors = $e->extra['errors'] ?? ['row' => [$e->detail ?? $e->title]];
            } catch (QueryException $e) {
                report($e);
                $result = 'error';
                $errors = ['row' => ['No se pudo guardar esta fila: revisa sus datos.']];
            }
            $n[$result]++;
            $name = trim(implode(' ', array_filter(array_map(fn ($k) => $row[$k] ?? null, ['first_name', 'paternal_last_name', 'maternal_last_name']), 'is_string')));
            $payload = ['document' => $doc !== '' ? mb_substr($type, 0, 20).' ****'.substr($doc, -4) : '', 'name' => mb_substr($name, 0, 200), 'action' => $result, 'result' => $result,
                'reference' => is_scalar($row['reference'] ?? null) ? mb_substr((string) $row['reference'], 0, 100) : null];
            DB::insert('insert into bulk_import_rows (company_id, bulk_import_id, row_number, payload, status, errors, worker_id, created_by, updated_by) values (?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?, ?)',
                [$c->company_id, $batch, $i + 1, json_encode($payload, JSON_UNESCAPED_UNICODE), $result === 'error' ? 'error' : 'ok', $errors ? json_encode($errors, JSON_UNESCAPED_UNICODE) : null, $worker, $uid, $uid]);
        }
        $ok = count($rows) - $n['error'];
        DB::update('update bulk_imports set status = ?, ok_rows = ?, error_rows = ?, options = options || ?::jsonb, finished_at = now() where id = ?',
            [$ok === 0 ? 'failed' : ($n['error'] ? 'completed_with_errors' : 'completed'), $ok, $n['error'], json_encode(array_diff_key($n, ['error' => 0])), $batch]);

        return $batch;
    }

    /** @return array{0: string, 1: string} resultado y trabajador */
    private function batchRow(array $row, string $type, string $doc): array
    {
        if ($doc === '') {
            $msg = 'Falta el número de documento.';
            throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['document_number' => [$msg]]]);
        }
        $res = Registry::resource('TRB', 'workers');
        $values = array_intersect_key($row, array_flip(self::WORKER_FIELDS));
        $w = DB::selectOne("select id, status from workers where document_number_hash = decode(?, 'hex') and deleted_at is null", [WorkerRules::documentHash($type, $doc)]);
        if (! $w) {
            return ['created', app(RecordsService::class)->create($res, ['document_type' => $type, 'document_number' => $doc] + $values)['id']];
        }
        $after = app(RecordsService::class)->update($res, $w->id, array_diff_key($values, ['document_type' => 1, 'document_number' => 1]));

        return [($after['status'] ?? null) === 'terminated' && $w->status !== 'terminated' ? 'terminated' : 'updated', $w->id];
    }

    private function batchOut(object $c, string $id): array
    {
        $b = Str::isUuid($id) ? DB::selectOne("select id, status, total_rows, ok_rows, error_rows, finished_at from bulk_imports where id = ? and options ->> 'api_client_id' = ? and deleted_at is null", [$id, $c->id]) : null;
        if (! $b) {
            throw ApiProblem::notFound('El lote no existe o lo envió otro cliente.');
        }
        $rows = DB::select('select row_number, payload, errors, worker_id from bulk_import_rows where bulk_import_id = ? order by row_number', [$b->id]);

        return (array) $b + ['rows' => array_map(function ($r) {
            $p = json_decode($r->payload, true);

            return ['row' => $r->row_number, 'reference' => $p['reference'] ?? null, 'result' => $p['result'], 'worker_id' => $r->worker_id, 'errors' => $r->errors ? json_decode($r->errors, true) : null];
        }, $rows)];
    }

    public function storeArea(Request $request): JsonResponse
    {
        return $this->storeRecord($request, 'areas');
    }

    public function updateArea(Request $request, string $id): JsonResponse
    {
        return $this->updateRecord($request, 'areas', $id);
    }

    public function storePosition(Request $request): JsonResponse
    {
        return $this->storeRecord($request, 'positions');
    }

    public function updatePosition(Request $request, string $id): JsonResponse
    {
        return $this->updateRecord($request, 'positions', $id);
    }

    public function storeTraining(Request $request): JsonResponse
    {
        return $this->storeRecord($request, 'trainings');
    }

    public function updateTraining(Request $request, string $id): JsonResponse
    {
        return $this->updateRecord($request, 'trainings', $id);
    }

    public function storeSession(Request $request): JsonResponse
    {
        return $this->storeRecord($request, 'training_sessions');
    }

    public function updateSession(Request $request, string $id): JsonResponse
    {
        return $this->updateRecord($request, 'training_sessions', $id);
    }

    public function storeAttendance(Request $request): JsonResponse
    {
        return $this->storeRecord($request, 'attendances');
    }

    public function updateAttendance(Request $request, string $id): JsonResponse
    {
        return $this->updateRecord($request, 'attendances', $id);
    }

    /** POST /public/v1/{trainings|training_sessions|attendances} — alta con las reglas de CAP; devuelve el registro y su versión. */
    private function storeRecord(Request $request, string $kind): JsonResponse
    {
        [$table, $fields] = self::WRITES[$kind];

        return $this->authenticated($request, $kind, fn (object $c) => $this->idempotent($request, $c, function () use ($request, $c, $kind, $table, $fields) {
            $resource = Registry::resource(self::WRITES[$kind][2] ?? 'CAP', $table);
            $row = $this->asClient($c, fn () => app(RecordsService::class)->create($resource, $this->recordValues($request, $kind, $fields)));

            return [201, ['data' => $this->recordOut($kind, $resource, $row['id'])]];
        }), 'write');
    }

    /** PATCH /public/v1/{trainings|training_sessions|attendances}/{id} — cambio parcial; con If-Match, 409 si cambió entretanto. */
    private function updateRecord(Request $request, string $kind, string $id): JsonResponse
    {
        [$table, $fields] = self::WRITES[$kind];
        $res = $this->authenticated($request, $kind, fn (object $c) => $this->idempotent($request, $c, function () use ($request, $c, $kind, $id, $table, $fields) {
            if (! Str::isUuid($id)) {
                throw ApiProblem::notFound('El registro no existe.');
            }
            $resource = Registry::resource(self::WRITES[$kind][2] ?? 'CAP', $table);
            $this->asClient($c, fn () => app(RecordsService::class)->update($resource, $id,
                $this->recordValues($request, $kind, array_diff($fields, ['session_id', 'training_id', 'worker_id', 'contractor_worker_id'])),
                RecordsService::ifMatch($request->header('If-Match'))));

            return [200, ['data' => $this->recordOut($kind, $resource, $id)]];
        }), 'write');
        $v = $res->getData(true)['data']['row_version'] ?? null;

        return $v ? $res->header('ETag', '"'.$v.'"') : $res;
    }

    /**
     * Campos aceptados. En asistencias, el trabajador también se puede indicar por su documento (document_type, DNI por defecto,
     * y document_number), la misma clave de coincidencia de la carga de trabajadores (docs/09 §8).
     */
    private function recordValues(Request $request, string $kind, array $fields): array
    {
        $values = array_intersect_key($request->all(), array_flip($fields));
        if ($kind === 'attendances' && empty($values['worker_id']) && ($doc = trim((string) $request->input('document_number'))) !== '') {
            $type = strtoupper((string) $request->input('document_type', 'DNI'));
            $w = DB::selectOne("select id from workers where document_number_hash = decode(?, 'hex') and deleted_at is null", [WorkerRules::documentHash($type, $doc)]);
            if (! $w) {
                $msg = 'No hay un trabajador con ese documento en la empresa.';
                throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => ['document_number' => [$msg]]]);
            }
            $values['worker_id'] = $w->id;
        }

        return $values;
    }

    private function recordOut(string $kind, array $resource, string $id): array
    {
        $row = (array) DB::selectOne(self::RESOURCES[$kind][0].' and id = ?', [$id]);

        return $row + ['row_version' => RecordsService::rowVersion($resource, $id)];
    }

    /**
     * RN-API-06: misma Idempotency-Key y mismo cuerpo → la respuesta original sin volver a escribir; misma llave con otro
     * cuerpo → 409. Sin llave, la escritura se hace normal.
     */
    private function idempotent(Request $request, object $c, callable $write): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        if ($key !== '' && mb_strlen($key) > 100) {
            throw ApiProblem::badRequest('Idempotency-Key admite hasta 100 caracteres.');
        }
        $hash = hash('sha256', $request->method().' '.$request->path().' '.json_encode($request->all()));
        if ($key !== '') {
            $prev = DB::selectOne('select request_hash, response_status, response_body from api_idempotency_keys where api_client_id = ? and idempotency_key = ?', [$c->id, $key]);
            if ($prev) {
                if ($prev->request_hash !== $hash) {
                    throw new ApiProblem(409, 'conflict', 'Llave repetida', 'Esa Idempotency-Key ya se usó con otros datos.');
                }

                return response()->json(json_decode($prev->response_body, true), (int) $prev->response_status)->header('Idempotent-Replay', 'true');
            }
        }
        [$status, $body] = $write();
        if ($key !== '') {
            DB::insert('insert into api_idempotency_keys (company_id, api_client_id, idempotency_key, request_hash, response_status, response_body) values (?, ?, ?, ?, ?, ?::jsonb)',
                [$c->company_id, $c->id, $key, $hash, $status, json_encode($body, JSON_UNESCAPED_UNICODE)]);
        }

        return response()->json($body, $status);
    }

    /**
     * La escritura corre con las mismas reglas que la ficha, a nombre de la persona que creó el cliente de la API (queda en la
     * bitácora con el cliente que la hizo).
     */
    private function asClient(object $c, callable $fn): array
    {
        $user = $c->created_by ? User::find($c->created_by) : null;
        $m = $user ? DB::selectOne("select m.id, coalesce(r.base_role_code, r.code) as role from memberships m join roles r on r.id = m.role_id
                                     where m.user_id = ? and m.company_id = ? and m.status = 'active' and m.deleted_at is null limit 1", [$user->id, $c->company_id]) : null;
        if (! $user || ! $m) {
            throw ApiProblem::forbidden('La persona que creó este cliente de la API ya no está activa en la empresa: crea un cliente nuevo.');
        }
        $co = DB::selectOne('select legal_name, ruc from companies where id = ?', [$c->company_id]);
        auth()->setUser($user);
        app()->instance(CompanyContext::class, new CompanyContext($c->company_id, $m->id, $m->role, $co->legal_name, trim((string) $co->ruc)));

        return $fn();
    }

    private function usage(object $c, string $resource, bool $denied): void
    {
        DB::insert("insert into api_usage (company_id, api_client_id, day, resource, calls, denied) values (?, ?, (now() at time zone 'America/Lima')::date, ?, ?, ?)
                    on conflict (api_client_id, day, resource) do update set calls = api_usage.calls + excluded.calls, denied = api_usage.denied + excluded.denied, updated_at = now()",
            [$c->company_id, $c->id, $resource, $denied ? 0 : 1, $denied ? 1 : 0]);
    }
}
