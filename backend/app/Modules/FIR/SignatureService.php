<?php

namespace App\Modules\FIR;

use App\Core\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Servicio de firma reutilizable por otros módulos (M-FIR).
 *
 * Huella del registro (RN-FIR-02): por defecto todas sus columnas (SignatureController::hashRow). Para los registros cuyo
 * estado cambia después de firmados sin alterar lo firmado (p. ej. una versión documental aprobada que luego queda
 * obsoleta), la huella cubre solo su contenido inmutable: así la firma sigue «Íntegra» cuando cambia el estado.
 */
class SignatureService
{
    /** Tabla => columnas de contenido inmutable que cubre la huella. */
    public const CONTENT_COLUMNS = [
        'document_versions' => ['id', 'company_id', 'document_id', 'version_number', 'version_label', 'file_id', 'content_html', 'change_summary'],
        // Informe de investigación: lo que firma el equipo (no su estado, que avanza a aprobada o cerrada).
        // Versión de un registro obligatorio: sus datos congelados (huella data_hash), no su estado (pasa a firmado o reemplazado).
        'register_exports' => ['id', 'company_id', 'register_type', 'period_from', 'period_to', 'site_id', 'format_version', 'data_hash', 'rows_count'],
        // Programa de capacitación: lo que firma el supervisor (su contenido, no su estado, que pasa a aprobado).
        'training_programs' => ['id', 'company_id', 'year', 'title', 'annual_program_id', 'notes'],
        // PASST: sin comité, lo firma el supervisor al aprobar (su contenido, no su estado).
        'annual_programs' => ['id', 'company_id', 'year', 'annual_plan_id', 'title', 'version_number'],
        // Inspección: lo firmado es su resultado (no su estado, que pasa a firmada y luego a cerrada).
        'inspections' => ['id', 'company_id', 'code', 'template_id', 'site_id', 'area_id', 'scheduled_on', 'completed_at', 'score_pct', 'inspector_user_id'],
        // PETAR: lo firmado al cerrar es el trabajo y su cierre (no su estado, que pasa a cerrado).
        'work_permits' => ['id', 'company_id', 'code', 'permit_type_id', 'work_description', 'valid_from', 'valid_until', 'closure_notes', 'area_left_safe'],
        // Paso de aprobación del PETAR: lo firmado es la decisión del paso (no la fecha de actualización).
        'permit_approvals' => ['id', 'company_id', 'work_permit_id', 'step_order', 'approver_role', 'approver_user_id', 'decision', 'comments'],
        // Política SST: lo que firma gerencia al aprobar (no su estado, que pasa a vigente y luego a obsoleta).
        'sst_policies' => ['id', 'company_id', 'version_number', 'title', 'content_html', 'file_id', 'principles_checklist'],
        'investigations' => ['id', 'company_id', 'event_id', 'code', 'method', 'started_on', 'summary', 'immediate_causes', 'basic_causes', 'conclusions', 'lessons_learned'],
    ];

    /**
     * RN-FIR-01: condición SQL de firma válida para la fila de «signatures» con ese alias: no es una fila de anulación ni fue
     * anulada. Toda consulta que cuente o muestre firmas como hechas la usa.
     */
    public static function valid(string $alias = 's'): string
    {
        return "({$alias}.method <> 'void' and not exists (select 1 from signatures sv where sv.voids_signature_id = {$alias}.id and sv.company_id = {$alias}.company_id))";
    }

    /** Anulación de una firma (RN-FIR-01): motivo, quién y cuándo; null si la firma sigue vigente. */
    public static function voidOf(string $signatureId): ?array
    {
        $v = DB::selectOne('select v.id, v.void_reason, v.signed_at, v.signer_name, v.signer_user_id from signatures v where v.voids_signature_id = ?', [$signatureId]);

        return $v ? ['void_id' => $v->id, 'reason' => $v->void_reason, 'voided_at' => $v->signed_at, 'voided_by_name' => $v->signer_name, 'voided_by' => $v->signer_user_id] : null;
    }

    /** Alcance de la huella para una tabla: 'content' (solo contenido inmutable) o 'row' (todo el registro). */
    public static function scope(string $table): string
    {
        return isset(self::CONTENT_COLUMNS[$table]) ? 'content' : 'row';
    }

    /** Huella SHA-256 (hex) del registro según el alcance indicado. */
    /**
     * Dónde y con qué equipo se firmó (ficha FIR: geo_lat, geo_lng, device_id). La ubicación es opcional (si el celular la
     * comparte) y se descarta si no es válida; el equipo solo se guarda si es un celular activo de quien firma.
     *
     * @return array{0: ?float, 1: ?float, 2: ?string}
     */
    public static function place(Request $request, ?string $userId): array
    {
        $lat = $request->input('geo_lat');
        $lng = $request->input('geo_lng');
        $ok = is_numeric($lat) && is_numeric($lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
        $device = (string) $request->input('device_id', '');
        $deviceId = null;
        if ($userId && Str::isUuid($device)) {
            $deviceId = DB::selectOne("select id from devices where id = ? and user_id = ? and status = 'active' and deleted_at is null", [$device, $userId])?->id;
        }

        return [$ok ? round((float) $lat, 6) : null, $ok ? round((float) $lng, 6) : null, $deviceId];
    }

    public static function hash(string $table, object $row, ?string $scope = null): string
    {
        $scope ??= self::scope($table);
        if ($scope !== 'content' || ! isset(self::CONTENT_COLUMNS[$table])) {
            return SignatureController::hashRow($row);
        }
        $data = array_intersect_key((array) $row, array_flip(self::CONTENT_COLUMNS[$table]));
        ksort($data);

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Firma en el acto, del usuario autenticado, ya identificado (p. ej. confirmó su contraseña para aprobar):
     * deja la solicitud cumplida y la evidencia en «signatures». Devuelve [request_id, signature_id].
     *
     * @return array{0: string, 1: string}
     */
    public static function signNow(string $table, string $id, string $module, string $role, string $userId, string $method = 'pin'): array
    {
        $company = app(CompanyContext::class)->companyId;
        $row = DB::selectOne("select * from \"{$table}\" where id = ?", [$id]);
        $scope = self::scope($table);
        $hash = self::hash($table, $row, $scope);
        $order = (int) DB::selectOne('select coalesce(max(sequence_order), 0) + 1 as n from signature_requests where subject_type = ? and subject_id = ? and deleted_at is null', [$table, $id])->n;
        $reqId = DB::selectOne(
            "insert into signature_requests (company_id, subject_type, subject_id, subject_module, document_hash, signer_user_id, role_in_document, sequence_order,
                status, requested_by, signed_at, created_by, updated_by)
             values (?, ?, ?, ?, decode(?, 'hex'), ?, ?, ?, 'signed', ?, now(), ?, ?) returning id",
            [$company, $table, $id, $module, $hash, $userId, $role, $order, $userId, $userId, $userId]
        )->id;
        $name = DB::selectOne('select full_name from users where id = ?', [$userId])->full_name;
        $req = request();
        $evidence = ['request_id' => $reqId, 'method' => $method, 'signed_by_user_id' => $userId, 'signer' => $name, 'subject' => "{$table}/{$id}",
            'document_hash' => $hash, 'hash_scope' => $scope, 'role' => $role, 'ip' => $req->ip(), 'user_agent' => mb_substr((string) $req->userAgent(), 0, 300),
            'at' => now()->toIso8601String()];
        $sigId = DB::selectOne(
            "insert into signatures (company_id, signature_request_id, subject_type, subject_id, signer_user_id, signer_name, method, document_hash, evidence_hash,
                evidence, ip, user_agent, signed_at, created_by)
             values (?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), ?::jsonb, ?::inet, ?, now(), ?) returning id",
            [$company, $reqId, $table, $id, $userId, $name, $method, $hash, hash('sha256', json_encode($evidence)), json_encode($evidence, JSON_UNESCAPED_UNICODE),
                $req->ip(), mb_substr((string) $req->userAgent(), 0, 300), $userId]
        )->id;
        SignatureImages::stamp($sigId, $company, $userId, null);

        return [$reqId, $sigId];
    }
}
