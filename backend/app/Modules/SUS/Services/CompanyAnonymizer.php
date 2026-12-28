<?php

namespace App\Modules\SUS\Services;

use App\Core\Contracts\FileStorage;
use App\Core\Support\FieldCipher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fin de la conservación de una empresa cancelada (decisión del 15/12/2026: «anonimizar y conservar»; docs/04 §6 y
 * docs/10 §9). Borra los datos personales de la empresa y conserva los registros:
 *  - trabajadores, trabajadores de contratistas y participantes externos: nombre, documento, contacto, foto y dirección;
 *  - contactos de contratistas, personas externas de eventos, destinatarios de enlaces y compradores de licencias;
 *  - usuarios que solo estaban en esta empresa (quedan desactivados, sin correo real ni clave) y membresías revocadas;
 *  - archivos sin plazo legal vigente: se borra el objeto guardado y el archivo queda «deleted».
 * NO toca (docs/10 §9): tablas inalterables (firmas, aceptaciones, bitácora, accesos, Libro de Reclamaciones, pagos y
 * comprobantes), archivos con files.retention_until vigente ni la base médica: siguen bloqueados hasta su propio plazo legal.
 */
final class CompanyAnonymizer
{
    public function __construct(private readonly AccountsService $accounts) {}

    /** @return array<string, int> filas por tabla (con $dryRun solo cuenta, sin cambiar nada) */
    public function run(string $companyId, bool $dryRun = false): array
    {
        $anon = FieldCipher::encrypt('ANONIMIZADO');
        $steps = [
            'workers' => ["company_id = ? and (first_name <> 'Trabajador' or document_last4 is not null or personal_email is not null or phone_e164 is not null)",
                "first_name = 'Trabajador', paternal_last_name = 'anonimizado', maternal_last_name = null, document_type = 'OTHER', document_number = ?,
                 document_number_hash = decode(md5('anon-worker-' || id::text), 'hex'), document_last4 = null, birth_on = null, phone_e164 = null,
                 personal_email = null, address = null, emergency_contact_name = null, emergency_contact_phone = null, photo_file_id = null, whatsapp_opt_in = false", [$anon]],
            'contractor_workers' => ["company_id = ? and (first_name <> 'Trabajador' or document_last4 is not null or phone_e164 is not null)",
                "first_name = 'Trabajador', paternal_last_name = 'anonimizado', maternal_last_name = null, document_type = 'OTHER', document_number = ?,
                 document_number_hash = decode(md5('anon-cw-' || id::text), 'hex'), document_last4 = null, phone_e164 = null, photo_file_id = null, access_enabled = false", [$anon]],
            'external_learners' => ['company_id = ? and anonymized_at is null',
                "first_name = 'Participante', last_name = 'anonimizado', document_type = 'OTHER', document_number = ?,
                 document_number_hash = decode(md5('anon-xl-' || id::text), 'hex'), document_last4 = null, email = 'anonimizado+' || id::text || '@escudosst.invalid',
                 phone_e164 = null, marketing_consent = false, anonymized_at = now()", [$anon]],
            'contractors' => ['company_id = ? and (contact_name is not null or contact_email is not null or contact_phone is not null)',
                'contact_name = null, contact_email = null, contact_phone = null', []],
            'event_people' => ['company_id = ? and external_person_name is not null', "external_person_name = 'Persona anonimizada'", []],
            // Lo escrito en la ficha del MTPE (documento, domicilio y teléfono de personas) se vacía.
            'event_sat_sheets' => ['company_id = ? and deleted_at is null', 'data_enc = ?, deleted_at = now()', [FieldCipher::encrypt('{}')]],
            'dossier_share_links' => ['company_id = ? and (recipient_name is not null or recipient_email is not null)', 'recipient_name = null, recipient_email = null', []],
            'course_licenses' => ['company_id = ? and buyer_contact_email is not null', 'buyer_contact_email = null', []],
        ];

        return $this->accounts->withCompany($companyId, function (ConnectionInterface $db) use ($companyId, $steps, $dryRun) {
            $out = [];
            foreach ($steps as $table => [$where, $set, $bind]) {
                $out[$table] = $dryRun
                    ? (int) $db->selectOne("select count(*) as n from {$table} where {$where}", [$companyId])->n
                    : $db->update("update {$table} set {$set} where {$where}", [...$bind, $companyId]);
            }

            // Usuarios: membresías de la empresa revocadas; quien no tiene otra empresa ni es del equipo de la plataforma queda anónimo.
            $users = array_column($db->select('select distinct user_id from memberships where company_id = ?', [$companyId]), 'user_id');
            // Las membresías de otras empresas no se ven desde aquí: app_my_memberships() las lista para cada usuario.
            $prevUser = $db->selectOne("select current_setting('app.user_id', true) as v")->v ?? '';
            $alone = [];
            try {
                foreach ($users as $u) {
                    $db->select("select set_config('app.user_id', ?, true)", [$u]);
                    if (! $db->selectOne('select 1 as ok from app_my_memberships() where company_id <> ? limit 1', [$companyId])) {
                        $alone[] = $u;
                    }
                }
            } finally {
                $db->select("select set_config('app.user_id', ?, true)", [$prevUser]);
            }
            if ($alone) {
                $alone = array_column(DB::connection('platform')->select("select id from users where id = any(?::uuid[]) and not is_platform_staff and email not like 'anonimizado+%'",
                    ['{'.implode(',', $alone).'}']), 'id');
            }
            $out['memberships'] = $dryRun
                ? (int) $db->selectOne("select count(*) as n from memberships where company_id = ? and status <> 'revoked'", [$companyId])->n
                : $db->update("update memberships set status = 'revoked' where company_id = ? and status <> 'revoked'", [$companyId]);
            $out['users'] = count($alone);
            if (! $dryRun && $alone) {
                $ids = '{'.implode(',', $alone).'}';
                DB::connection('platform')->update(
                    "update users set email = 'anonimizado+' || id::text || '@escudosst.invalid', full_name = 'Usuario anonimizado', phone_e164 = null,
                            password_hash = null, document_type = null, document_number = null, document_number_hash = null, mfa_enabled = false,
                            mfa_secret = null, mfa_recovery_codes = null, status = 'disabled' where id = any(?::uuid[])", [$ids]);
                $db->delete('delete from personal_access_tokens where tokenable_id = any(?::uuid[])', [$ids]);
            }

            // Archivos sin plazo legal vigente (los registros obligatorios con retention_until futuro se conservan bloqueados).
            $files = $db->select("select id, bucket, object_key from files where company_id = ? and status <> 'deleted' and not is_medical
                                    and (retention_until is null or retention_until < current_date)", [$companyId]);
            $out['files'] = count($files);
            if (! $dryRun) {
                foreach ($files as $f) {
                    try {
                        app(FileStorage::class)->delete($f->bucket, $f->object_key);
                    } catch (\Throwable $e) {
                        Log::warning('No se pudo borrar un archivo al anonimizar la empresa', ['file' => $f->id, 'error' => $e->getMessage()]);
                    }
                }
                if ($files) {
                    $db->update("update files set status = 'deleted', original_name = null where id = any(?::uuid[])", ['{'.implode(',', array_column($files, 'id')).'}']);
                }
                DB::connection('platform')->update('update companies set anonymized_at = now(), phone = null, email = null, legal_rep_name = null, legal_rep_document = null where id = ?', [$companyId]);
            }

            return $out;
        });
    }
}
