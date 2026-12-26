<?php

use App\Core\Auth\FeatureFlags;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Planes de 2026 (docs/03 §7 y §8, DA-62): Riesgos ergonómicos y psicosociales (PSI) pasa a Profesional; Acreditación de contratistas
 * (CTR), Ingreso por QR (ING) y API dejan el plan Corporativo y se contratan como complemento con cualquier plan.
 * Ninguna empresa pierde lo que ya usaba: las que hoy tienen Corporativo reciben los tres complementos.
 */
return new class extends Migration
{
    private const ADDONS = [
        ['CTR', 'Acreditación de contratistas', 'Documentos, vigencias y aprobación, con lectura asistida de documentos'],
        ['ING', 'Ingreso de terceros por QR', 'Habilitado o no habilitado en portería'],
        ['API', 'API e integraciones', 'Planillas, ERP y aulas virtuales: el trabajador, el puesto y el área entran por API y no se digitan dos veces'],
    ];

    public function up(): void
    {
        $db = DB::connection('platform');
        $db->transaction(function () use ($db) {
            // Quién tenía los módulos por el plan Corporativo, antes de moverlos.
            $moved = array_map(fn ($r) => trim($r->module_code), $db->select(
                "select pm.module_code from plan_modules pm join plans p on p.id = pm.plan_id where p.code = 'C' and pm.module_code in ('CTR', 'ING', 'API')"));

            foreach (self::ADDONS as [$code, $name, $solves]) {
                $db->update("update modules set plan_code = '+', is_addon = true, phase = 3, solves = ? where code = ?", [$solves, $code]);
                $db->insert('insert into addons (code, name, description, module_code, is_per_sector, available_in_v1, price_reference)
                             select ?, ?, ?, ?, false, true, null where not exists (select 1 from addons where code = ?)', [$code, $name, $solves, $code, $code]);
            }
            $db->update("update modules set phase = 3 where code in ('HOM', 'VTA')");
            $db->update("update modules set plan_code = 'P', phase = 2, solves = 'Evaluaciones, encuestas y monitoreo periódico de factores psicosociales con reporte al Comité SST' where code = 'PSI'");

            foreach ($moved as $code) {
                $db->insert(
                    "insert into subscription_addons (account_id, subscription_id, addon_id, company_id, status)
                     select s.account_id, s.id, a.id, s.company_id, 'active'
                       from subscriptions s join plans p on p.id = s.plan_id and p.code = 'C' join addons a on a.code = ?
                      where s.deleted_at is null and s.status not in ('cancelled', 'trial_expired')
                        and not exists (select 1 from subscription_addons x where x.subscription_id = s.id and x.addon_id = a.id and x.status = 'active' and x.deleted_at is null)", [$code]);
            }
            $db->delete("delete from plan_modules where module_code in ('CTR', 'ING', 'API')");

            $db->insert("insert into plan_modules (plan_id, module_code, inclusion) select p.id, 'PSI', 'native' from plans p where p.code = 'P'
                          and not exists (select 1 from plan_modules x where x.plan_id = p.id and x.module_code = 'PSI')");
            // Si PSI ya estaba en Esencial (lo decidió el Dueño de la plataforma), Profesional y Corporativo lo heredan.
            $db->update("update plan_modules pm set inclusion = case when p.code = 'P' and not exists (select 1 from plan_modules e join plans pe on pe.id = e.plan_id
                              where pe.code = 'E' and e.module_code = 'PSI') then 'native' else 'inherited' end
                          from plans p where p.id = pm.plan_id and pm.module_code = 'PSI' and p.code in ('P', 'C')");

            foreach ($db->select("select distinct company_id from subscriptions where company_id is not null and deleted_at is null and status not in ('cancelled', 'trial_expired')") as $c) {
                $db->select('select refresh_feature_flags(?)', [$c->company_id]);
                try {
                    FeatureFlags::forget($c->company_id);
                } catch (Throwable) {
                    // Sin caché disponible durante la migración: se renueva sola al vencer o con la actualización.
                }
            }
        });
    }

    public function down(): void
    {
        // Sin vuelta automática: las suscripciones ya se facturan con los complementos.
    }
};
