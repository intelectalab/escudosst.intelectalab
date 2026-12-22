<?php

namespace App\Modules\FIR;

use App\Core\Auth\Permissions;
use App\Core\Auth\RoleHint;
use App\Core\Auth\Scope;
use App\Core\Http\ApiProblem;
use App\Core\Support\LegalParams;
use App\Core\Tenancy\CompanyContext;
use App\Http\Controllers\Controller;
use App\Modules\NOT\FichaEvents;
use App\Modules\REC\Registry;
use App\Modules\REC\Rules\WorkerRules;
use App\Modules\SUS\Services\AccountsService;
use App\Modules\TRB\WorkerAppAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Firma electrónica de registros (M-FIR, Ley 27269 y su reglamento: firma electrónica simple con evidencia).
 *  GET  /fir/subject/{table}/{id}          firmas pedidas y hechas de un registro
 *  POST /fir/requests                      pedir una firma {subject_table, subject_id, signer_user_id | signer_worker_id, role_in_document, expires_days?}
 *  POST /fir/requests/{id}/sign            firmar: el usuario confirma con su contraseña; a un trabajador sin usuario lo firma «asistido en persona»
 *                                          quien tiene permiso, con su presencia declarada {password} | {assisted: true}
 *  POST /fir/requests/{id}/decline         rechazar {reason}
 *  POST /fir/signatures/{id}/void          anular una firma errónea {reason} (fila de anulación vinculada, RN-FIR-01)
 *
 * Al pedir la firma se guarda la huella (SHA-256) del registro; al firmar se vuelve a calcular: si el registro cambió,
 * la firma no procede. Cada firma deja su evidencia (quién, cómo, cuándo, IP, navegador, huellas) en «signatures».
 */
class SignatureController extends Controller
{
    /** Anular una firma: no hay permiso propio en el catálogo; lo hace quien gestiona (edita) las solicitudes de firma. */
    public const VOID_PERMISSION = 'fir.signature_requests.update';

    /** RN-FIR-08: orden de los métodos, de menor a mayor exigencia. */
    public const RANK = ['stroke' => 1, 'assisted_in_person' => 2, 'pin' => 3, 'otp' => 4];

    private const ROLES = ['attendee', 'responsible', 'approver', 'reviewer', 'worker', 'witness', 'committee_member', 'doctor'];

    public function subject(string $table, string $id): JsonResponse
    {
        $this->subjectRow($table, $id);

        $rows = DB::select(
            "select r.id, r.role_in_document, r.status, r.signer_user_id, r.signer_worker_id, r.expires_at, r.signed_at, r.declined_reason,
                    coalesce(u.full_name, w.full_name, s.signer_name) as signer_name, s.method, s.signer_name as signed_by_name, s.id as signature_id,
                    exists (select 1 from signature_strokes k where k.signature_id = s.id) as has_image,
                    v.void_reason, v.signed_at as voided_at, v.signer_name as voided_by_name
               from signature_requests r left join users u on u.id = r.signer_user_id left join workers w on w.id = r.signer_worker_id
               left join signatures s on s.signature_request_id = r.id and s.method <> 'void'
               left join signatures v on v.voids_signature_id = s.id
              where r.subject_type = ? and r.subject_id = ? and r.deleted_at is null order by r.sequence_order, r.created_at",
            [$table, $id]
        );
        $canVoid = in_array(self::VOID_PERMISSION, Permissions::effective(), true);

        return response()->json(['data' => array_map(fn ($r) => (array) $r + ['can_void' => $canVoid && $r->signature_id && ! $r->voided_at], $rows)]);
    }

    /**
     * POST /fir/signatures/{id}/void {reason} — RN-FIR-01: anula una firma errónea con una fila de anulación vinculada y su motivo;
     * la firma original no se toca. §9: la solicitud firmada pasa a «voided». Como la solicitud deja de estar firmada, el registro
     * deja de tener todas sus firmas completas y se puede corregir y volver a pedir la firma (RN-FIR-03).
     */
    public function void(Request $request, string $id, AccountsService $accounts): JsonResponse
    {
        $this->can(self::VOID_PERMISSION);
        $d = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Indica el motivo de la anulación.',
            'reason.min' => 'El motivo de la anulación debe tener al menos 10 caracteres.',
            'reason.max' => 'El motivo de la anulación no puede pasar de 500 caracteres.',
        ]);
        $reason = trim($d['reason']);
        if (mb_strlen($reason) < 10) {
            $this->fail('reason', 'El motivo de la anulación debe tener al menos 10 caracteres.');
        }
        $s = Str::isUuid($id) ? DB::selectOne('select * from signatures where id = ?', [$id]) : null;
        if (! $s) {
            throw ApiProblem::notFound('La firma no existe o es de otra empresa.');
        }
        $this->subjectRow($s->subject_type, $s->subject_id);
        if ($s->method === 'void') {
            throw new ApiProblem(409, 'conflict', 'No se anula una anulación', 'Esta fila es la anulación de otra firma: no se puede anular.');
        }
        if (DB::selectOne('select 1 as ok from signatures where voids_signature_id = ?', [$s->id])) {
            throw new ApiProblem(409, 'conflict', 'Firma ya anulada', 'Esta firma ya fue anulada.');
        }
        $uid = (string) auth()->id();
        $name = DB::selectOne('select full_name from users where id = ?', [$uid])->full_name;
        $hash = bin2hex(self::bytes($s->document_hash));
        $evidence = ['voids_signature_id' => $s->id, 'reason' => $reason, 'voided_by_user_id' => $uid, 'voided_by' => $name, 'subject' => "{$s->subject_type}/{$s->subject_id}",
            'document_hash' => $hash, 'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 300), 'at' => now()->toIso8601String()];
        try {
            $voidId = DB::transaction(function () use ($s, $uid, $name, $hash, $evidence, $reason, $request) {
                $voidId = DB::selectOne(
                    "insert into signatures (company_id, subject_type, subject_id, signer_user_id, signer_name, method, document_hash, evidence_hash, evidence,
                        ip, user_agent, signed_at, created_by, voids_signature_id, void_reason)
                     values (?, ?, ?, ?, ?, 'void', decode(?, 'hex'), decode(?, 'hex'), ?::jsonb, ?::inet, ?, now(), ?, ?, ?) returning id",
                    [$s->company_id, $s->subject_type, $s->subject_id, $uid, $name, $hash, hash('sha256', json_encode($evidence)), json_encode($evidence, JSON_UNESCAPED_UNICODE),
                        $request->ip(), mb_substr((string) $request->userAgent(), 0, 300), $uid, $s->id, $reason]
                )->id;
                if ($s->signature_request_id) {
                    DB::update("update signature_requests set status = 'voided', updated_by = ? where id = ? and status = 'signed'", [$uid, $s->signature_request_id]);
                }

                return $voidId;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiProblem(409, 'conflict', 'Firma ya anulada', 'Esta firma ya fue anulada.');
        }
        $accounts->audit($uid, 'signature_voided', $s->subject_type, $s->subject_id, ['signature' => $s->id, 'void' => $voidId, 'request' => $s->signature_request_id], $reason);

        return response()->json(['data' => ['signature_id' => $s->id, 'void_id' => $voidId, 'status' => 'voided', 'reason' => $reason, 'voided_by_name' => $name]]);
    }

    public function request(Request $request, AccountsService $accounts): JsonResponse
    {
        $this->can('fir.signature_requests.create');
        $d = $request->validate([
            'subject_table' => ['required', 'string', 'max:60'],
            'subject_id' => ['required', 'uuid'],
            'signer_user_id' => ['nullable', 'uuid', 'required_without:signer_worker_id'],
            'signer_worker_id' => ['nullable', 'uuid', 'required_without:signer_user_id'],
            'role_in_document' => ['required', 'in:'.implode(',', self::ROLES)],
            'expires_days' => ['nullable', 'integer', 'min:1', 'max:60'],
        ], ['*.required_without' => 'Elige a quién se le pide la firma.', 'role_in_document.in' => 'Elige en calidad de qué firma.']);
        [$res, $row] = $this->subjectRow($d['subject_table'], $d['subject_id']);
        // Alcance por sede/área: solo se piden firmas de registros del alcance (docs/05 §2).
        Scope::assertRecord($d['subject_table'], $d['subject_id']);
        $company = app(CompanyContext::class)->companyId;
        if (! empty($d['signer_user_id']) && ! DB::selectOne("select 1 as ok from memberships where user_id = ? and company_id = ? and status = 'active' and deleted_at is null", [$d['signer_user_id'], $company])) {
            $this->fail('signer_user_id', 'Esa persona no es usuaria de la empresa.');
        }
        if (! empty($d['signer_worker_id']) && ! DB::selectOne("select 1 as ok from workers where id = ? and deleted_at is null and status <> 'terminated'", [$d['signer_worker_id']])) {
            $this->fail('signer_worker_id', 'El trabajador no existe o ya no labora en la empresa.');
        }
        $order = (int) DB::selectOne('select coalesce(max(sequence_order), 0) + 1 as n from signature_requests where subject_type = ? and subject_id = ? and deleted_at is null',
            [$d['subject_table'], $d['subject_id']])->n;
        $id = DB::selectOne(
            "insert into signature_requests (company_id, subject_type, subject_id, subject_module, document_hash, signer_user_id, signer_worker_id, role_in_document,
                sequence_order, status, expires_at, requested_by, created_by, updated_by)
             values (?, ?, ?, ?, decode(?, 'hex'), ?, ?, ?, ?, 'pending', case when ?::int is null then null else now() + make_interval(days => ?::int) end, ?, ?, ?) returning id",
            [$company, $d['subject_table'], $d['subject_id'], $res['module'], SignatureService::hash($d['subject_table'], $row), $d['signer_user_id'] ?? null, $d['signer_worker_id'] ?? null,
                $d['role_in_document'], $order, $d['expires_days'] ?? null, $d['expires_days'] ?? null, (string) auth()->id(), (string) auth()->id(), (string) auth()->id()]
        )->id;
        $accounts->audit((string) auth()->id(), 'signature_requested', $d['subject_table'], $d['subject_id'], ['request' => $id]);
        FichaEvents::signatureRequested($id);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    public function sign(Request $request, string $id, AccountsService $accounts): JsonResponse
    {
        $r = $this->pending($id);
        $uid = (string) auth()->id();
        if ($r->signer_user_id) {
            if ((string) $r->signer_user_id !== $uid) {
                throw ApiProblem::forbidden('Esta firma se pidió a otra persona.');
            }
            // RN-FIR-08 / flujo §7.3: firma con código de un solo uso (OTP) enviado al correo, o con la contraseña.
            if ($request->filled('otp')) {
                $otpChannel = Otp::check("fir-otp:{$r->id}:{$uid}", (string) $request->input('otp'));
                $method = 'otp';
            } else {
                $password = (string) $request->input('password');
                if ($password === '' || ! Hash::check($password, (string) $request->user()->getAuthPassword())) {
                    $this->fail('password', 'Confirma tu contraseña para firmar.');
                }
                $method = 'pin';
            }
            $name = DB::selectOne('select full_name from users where id = ?', [$uid])->full_name;
            $doc = null;
        } else {
            // RN-FIR-05: firma asistida: el trabajador se identifica él mismo (DNI + PIN, o su trazo en la pantalla) y quien asiste
            // queda como testigo.
            $this->can('fir.signature_requests.create');
            if (! $request->boolean('assisted')) {
                $this->fail('assisted', 'Confirma que el trabajador está presente y está de acuerdo con firmar.');
            }
            $method = 'assisted_in_person';
            $w = DB::selectOne('select id, full_name, document_last4, document_number_hash, pin_hash from workers where id = ?', [$r->signer_worker_id]);
            $name = $w->full_name;
            $doc = $w->document_last4 ? '****'.$w->document_last4 : null;
            if ($request->filled('pin')) {
                $dni = preg_replace('/\D/', '', (string) $request->input('dni'));
                if (! $dni || ! hash_equals(bin2hex(self::bytes($w->document_number_hash)), WorkerRules::documentHash('DNI', $dni))) {
                    $this->fail('dni', 'El DNI no corresponde al trabajador que firma.');
                }
                if (! WorkerAppAccess::checkPin($w->id, $w->pin_hash, (string) $request->input('pin'))) {
                    WorkerAppAccess::assertNotLocked($w->id);
                    $this->fail('pin', 'El PIN no es correcto.');
                }
                $identity = 'dni_pin';
            } elseif ($request->filled('image')) {
                $identity = 'stroke';
            } else {
                $this->fail('pin', 'El trabajador debe identificarse con su DNI y PIN o firmar con su trazo en la pantalla.');
            }
        }
        // RN-FIR-08: método mínimo por tipo de registro (configurable).
        self::assertMinMethod($r->subject_type, $method);
        // RN-FIR-07: firma capturada sin conexión: vale si al sincronizar no excede offline_signature_max_age.
        $offline = $request->input('offline_captured_at');
        if ($offline) {
            $ts = strtotime((string) $offline);
            $maxH = (int) LegalParams::number('offline_signature_max_age', 72);
            if (! $ts || $ts > time() + 300) {
                $this->fail('offline_captured_at', 'La hora de captura de la firma no es válida.');
            }
            if ($ts < time() - $maxH * 3600) {
                throw new ApiProblem(409, 'conflict', 'Firma sin conexión vencida', "La firma se capturó hace más de {$maxH} horas sin sincronizar: vuelve a firmar.");
            }
        }
        [, $row] = $this->subjectRow($r->subject_type, $r->subject_id);
        $current = SignatureService::hash($r->subject_type, $row);
        if (! hash_equals(bin2hex(self::bytes($r->document_hash)), $current)) {
            throw new ApiProblem(409, 'conflict', 'El registro cambió', 'El registro cambió después de pedir la firma: vuelve a pedirla para firmar la versión actual.');
        }
        $evidence = ['request_id' => $r->id, 'method' => $method, 'signed_by_user_id' => $uid, 'signer' => $name, 'subject' => "{$r->subject_type}/{$r->subject_id}",
            'document_hash' => $current, 'hash_scope' => SignatureService::scope($r->subject_type), 'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 300), 'at' => now()->toIso8601String()]
            + ($method === 'assisted_in_person' ? ['identity' => $identity, 'witness_user_id' => $uid] : [])
            + ($offline ? ['offline_captured_at' => date(DATE_ATOM, strtotime((string) $offline))] : [])
            + (isset($otpChannel) ? ['otp_channel' => $otpChannel] : []);
        [$lat, $lng, $device] = SignatureService::place($request, $uid);
        $evidence += ($lat !== null ? ['geo' => [$lat, $lng]] : []) + ($device ? ['device_id' => $device] : []);
        // Revisión de seguridad (dos firmas, o firma y rechazo, a la vez): la solicitud se bloquea y se revisa dentro de la
        // transacción; la segunda petición ve que ya no está pendiente y recibe 409. Si algo falla, no queda una firma suelta.
        $otpUsed = $otpChannel ?? null;
        DB::transaction(function () use ($r, $name, $doc, $method, $current, $evidence, $request, $offline, $lat, $lng, $device, $uid, $otpUsed) {
            if (DB::selectOne('select status from signature_requests where id = ? for update', [$r->id])?->status !== 'pending') {
                throw new ApiProblem(409, 'conflict', 'Firma cerrada', 'La solicitud de firma ya no está pendiente.');
            }
            $sigId = DB::selectOne(
                "insert into signatures (company_id, signature_request_id, subject_type, subject_id, signer_user_id, signer_worker_id, signer_name, signer_document_masked, method,
                    document_hash, evidence_hash, evidence, ip, user_agent, signed_at, client_created_at, geo_lat, geo_lng, device_id, created_by, otp_channel)
                 values (?, ?, ?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), ?::jsonb, ?::inet, ?, now(), ?, ?, ?, ?, ?, ?) returning id",
                [$r->company_id, $r->id, $r->subject_type, $r->subject_id, $r->signer_user_id, $r->signer_worker_id, $name, $doc, $method, $current,
                    hash('sha256', json_encode($evidence)), json_encode($evidence, JSON_UNESCAPED_UNICODE), $request->ip(), mb_substr((string) $request->userAgent(), 0, 300),
                    $offline ? date(DATE_ATOM, strtotime((string) $offline)) : null, $lat, $lng, $device, $uid, $otpUsed]
            )->id;
            // Imagen de la firma en el documento: la guardada del usuario, o la que el trabajador dibujó en la pantalla.
            SignatureImages::stamp($sigId, $r->company_id, $r->signer_user_id ? $uid : null, $request->input('image') ?: null);
            DB::update("update signature_requests set status = 'signed', signed_at = now(), updated_by = ? where id = ? and status = 'pending'", [$uid, $r->id]);
        });
        FichaEvents::signed($r->id);
        $accounts->audit($uid, 'signature_signed', $r->subject_type, $r->subject_id, ['request' => $r->id, 'method' => $method]);

        return response()->json(['data' => ['status' => 'signed', 'method' => $method]]);
    }

    /**
     * POST /fir/requests/{id}/otp — envía un código de 6 dígitos al correo de quien firma (vale fir_otp_minutes, 10 min).
     * Se guarda solo su huella; 5 intentos como máximo; se puede pedir otro cada minuto.
     */
    public function otp(string $id): JsonResponse
    {
        $r = $this->pending($id);
        $uid = (string) auth()->id();
        if ((string) $r->signer_user_id !== $uid) {
            throw ApiProblem::forbidden('El código se envía solo a la persona a quien se pidió la firma.');
        }

        return response()->json(['data' => Otp::send("fir-otp:{$r->id}:{$uid}", $uid, 'firmar')]);
    }

    public function decline(Request $request, string $id, AccountsService $accounts): JsonResponse
    {
        $r = $this->pending($id);
        if ((string) $r->signer_user_id !== (string) auth()->id()) {
            throw ApiProblem::forbidden('Solo la persona a quien se pidió la firma puede rechazarla.');
        }
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            $this->fail('reason', 'Indica por qué rechazas la firma.');
        }
        // Revisión de seguridad: solo se rechaza si sigue pendiente (no pisa una firma hecha al mismo tiempo).
        if (DB::update("update signature_requests set status = 'declined', declined_reason = ?, updated_by = ? where id = ? and status = 'pending'", [$reason, (string) auth()->id(), $r->id]) === 0) {
            throw new ApiProblem(409, 'conflict', 'Firma cerrada', 'La solicitud de firma ya no está pendiente.');
        }
        $accounts->audit((string) auth()->id(), 'signature_declined', $r->subject_type, $r->subject_id, ['request' => $r->id]);

        return response()->json(['data' => ['status' => 'declined']]);
    }

    /** RN-FIR-08: método mínimo configurado para el tipo de registro (fir_min_method_by_type), o null si no hay. */
    public static function minMethod(string $table): ?string
    {
        $min = (json_decode(LegalParams::text('fir_min_method_by_type', '{}'), true) ?: [])[$table] ?? null;

        return is_string($min) && isset(self::RANK[$min]) ? $min : null;
    }

    /** ¿El método alcanza el mínimo del tipo de registro? */
    public static function allows(string $table, string $method): bool
    {
        $min = self::minMethod($table);

        return ! $min || (self::RANK[$method] ?? 0) >= self::RANK[$min];
    }

    /** RN-FIR-08: 422 si el método no alcanza el mínimo del tipo de registro. */
    public static function assertMinMethod(string $table, string $method): void
    {
        if (! self::allows($table, $method)) {
            $min = self::minMethod($table);
            $labels = ['stroke' => 'trazo', 'assisted_in_person' => 'firma asistida', 'pin' => 'contraseña o PIN', 'otp' => 'código OTP'];
            throw new ApiProblem(422, 'validation_failed', 'Método de firma insuficiente', 'Este registro exige firmar con '.($labels[$min] ?? $min).'.', ['errors' => ['method' => ['Método de firma insuficiente.']]]);
        }
    }

    /** Huella del registro: sus columnas (sin fechas de actualización ni versión), ordenadas. */
    public static function hashRow(object $row): string
    {
        $data = (array) $row;
        unset($data['updated_at'], $data['updated_by'], $data['version']);
        ksort($data);

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private function pending(string $id): object
    {
        $r = Str::isUuid($id) ? DB::selectOne('select * from signature_requests where id = ? and deleted_at is null', [$id]) : null;
        if (! $r) {
            throw ApiProblem::notFound('La solicitud de firma no existe o es de otra empresa.');
        }
        if ($r->status !== 'pending') {
            throw new ApiProblem(409, 'conflict', 'Firma cerrada', 'La solicitud de firma ya no está pendiente.');
        }
        if ($r->expires_at && strtotime($r->expires_at) < time()) {
            DB::update("update signature_requests set status = 'expired' where id = ?", [$r->id]);
            throw new ApiProblem(409, 'conflict', 'Firma vencida', 'La solicitud de firma venció: pídela de nuevo.');
        }

        return $r;
    }

    /** @return array{0: array, 1: object} recurso del catálogo y fila del registro (se exige poder verlo). */
    private function subjectRow(string $table, string $id): array
    {
        $res = Registry::data()['resources'][$table] ?? null;
        if (! $res || ! Str::isUuid($id)) {
            throw ApiProblem::notFound('Ese registro no admite firmas.');
        }
        if (! in_array(strtolower($res['module']).".{$table}.read", Permissions::effective(), true)) {
            throw ApiProblem::forbidden('Tu rol no puede ver ese registro.');
        }
        $row = DB::selectOne("select * from \"{$table}\" where id = ?".(Registry::softDelete($table) ? ' and deleted_at is null' : ''), [$id]);
        if (! $row) {
            throw ApiProblem::notFound('El registro no existe o es de otra empresa.');
        }

        return [$res + ['table' => $table], $row];
    }

    private function can(string $p): void
    {
        if (! in_array($p, Permissions::effective(), true)) {
            RoleHint::remember($p);
            throw ApiProblem::forbidden('Tu rol no puede hacer esto con las firmas.');
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw new ApiProblem(422, 'validation_failed', 'Revisa los datos', $msg, ['errors' => [$field => [$msg]]]);
    }

    /** El driver de Postgres puede devolver bytea como recurso o como texto «\x…». */
    private static function bytes(mixed $v): string
    {
        if (is_resource($v)) {
            $v = stream_get_contents($v);
        }
        $v = (string) $v;

        return str_starts_with($v, '\\x') ? (string) hex2bin(substr($v, 2)) : $v;
    }
}
