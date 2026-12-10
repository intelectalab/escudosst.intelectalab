<?php

namespace App\Modules\WEB\Services;

use App\Core\Support\LegalParams;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Conservación de los contactos de la web (docs/10 §9, M-WEB):
 *  - «Leads sin conversión (marketing_leads y sus cálculos, autodiagnósticos y solicitudes de partner)»: al pasar
 *    retain_until o, si no tiene, la última actividad + web.lead_retention_months, se anonimizan (correo, nombre,
 *    teléfono, RUC) y se conservan los conteos agregados.
 *  - «Informes PDF del autodiagnóstico»: se borra el archivo del almacenamiento al anonimizar el lead (queda la fila de
 *    site_assets sin datos personales: nombre genérico y tamaño, para los conteos).
 * Los convertidos en cliente y los socios aprobados se conservan (pasan a los datos de la cuenta).
 * Las inscripciones a webinars no guardan datos personales propios (están en el lead) y quedan para los conteos.
 * Queda en la bitácora cuántos se anonimizaron, nunca el contenido.
 */
final class LeadRetention
{
    public function __construct(private AccountsService $accounts) {}

    /** @return array<string, int> */
    public function run(): array
    {
        $db = DB::connection('platform');
        $months = (int) LegalParams::number('web.lead_retention_months', 24);
        $out = ['leads' => 0, 'partner_applications' => 0, 'calculations' => 0, 'assessments' => 0, 'report_files' => 0];
        $files = [];

        $db->transaction(function () use ($db, $months, &$out, &$files) {
            $ids = array_column($db->select(
                "select l.id from marketing_leads l
                  where l.deleted_at is null and l.status <> 'converted'
                    and coalesce(l.retain_until, (coalesce(l.last_activity_at, l.created_at) + make_interval(months => ?))::date) < current_date
                    and not exists (select 1 from partner_applications p where p.lead_id = l.id and p.status = 'approved' and p.deleted_at is null)
                  for update of l", [$months]), 'id');
            if ($ids === []) {
                return;
            }
            $in = '{'.implode(',', $ids).'}';

            $out['partner_applications'] = $db->update(
                "update partner_applications set company_name = null, ruc = null, website = null, message = null, notes = null, ip_hash = null,
                        deleted_at = coalesce(deleted_at, now()), updated_at = now()
                  where lead_id = any(?::uuid[]) and status <> 'approved'", [$in]);
            $out['calculations'] = $db->update('update fine_calculations set ip_hash = null, updated_at = now() where lead_id = any(?::uuid[]) and ip_hash is not null', [$in]);

            $files = $db->select(
                'select a.id, a.disk, a.path from assessment_submissions s join site_assets a on a.id = s.report_file_id where s.lead_id = any(?::uuid[])', [$in]);
            $out['assessments'] = $db->update(
                'update assessment_submissions set report_file_id = null, ip_hash = null, updated_at = now() where lead_id = any(?::uuid[]) and (report_file_id is not null or ip_hash is not null)', [$in]);

            $out['leads'] = $db->update(
                "update marketing_leads set email = 'borrado-' || replace(id::text, '-', '') || '@anonimo.invalid', full_name = null, company_name = null, ruc = null, phone = null,
                        notes = null, ip_hash = null, utm_source = null, utm_medium = null, utm_campaign = null, marketing_consent = false, marketing_consent_at = null,
                        deleted_at = now(), updated_at = now()
                  where id = any(?::uuid[])", [$in]);
        });

        // Los archivos se borran después de confirmar la base: si la transacción se revierte, el PDF sigue donde estaba.
        foreach ($files as $f) {
            try {
                if (Storage::disk($f->disk)->delete($f->path)) {
                    $out['report_files']++;
                }
            } catch (Throwable) {
                // Si el almacenamiento no responde, el registro ya no apunta al archivo; se reintenta a mano desde la bitácora.
            }
        }

        if ($out['leads'] > 0) {
            $this->accounts->audit(null, 'lead_retention_anonymized', 'marketing_leads', null, $out + ['retention_months' => $months]);
        }

        return $out;
    }
}
