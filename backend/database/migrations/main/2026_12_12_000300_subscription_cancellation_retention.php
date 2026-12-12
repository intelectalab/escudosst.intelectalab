<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * docs/06 §20 y docs/03 §8: cancelación de la suscripción y retención. Las fichas dicen «periodo de retención
 * (parámetro)» sin dar el valor, así que quedan «por definir» y por confirmar (los cambia el Dueño en Parámetros legales):
 *  - subscription_cancelled_retention_days: días de solo lectura y exportación de una empresa cancelada; marca
 *    companies.data_retention_until. Sin valor, la empresa cancelada queda en solo lectura sin fecha de fin.
 *  - subscription_inactive_retention_days: días que una empresa en solo lectura (pago no registrado) o con la prueba
 *    terminada se conserva antes de pasar a «cancelada» (read_only/trial_expired → cancelled: fin de retención). Sin
 *    valor no pasa sola.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            ['subscription_cancelled_retention_days', 'Días que una empresa cancelada queda en solo lectura y exportación antes del borrado (docs/03 §8, docs/10 §9). Sin valor queda en solo lectura sin fecha de fin'],
            ['subscription_inactive_retention_days', 'Días que una empresa en solo lectura por falta de pago o con la prueba terminada se conserva antes de pasar a cancelada (docs/06 §20). Sin valor no pasa sola'],
        ] as [$key, $desc]) {
            DB::connection('platform')->insert(
                "insert into legal_parameters (company_id, key, value, value_type, unit, description, legal_reference, source, valid_from, to_confirm)
                 select null, ?, 'por_definir', 'integer', 'días', ?, 'docs/06 §20 · docs/10 §9', 'M-SUS', date '2026-01-01', true
                  where not exists (select 1 from legal_parameters where company_id is null and key = ? and deleted_at is null)",
                [$key, $desc, $key]);
        }
    }

    public function down(): void
    {
        DB::connection('platform')->delete("delete from legal_parameters where company_id is null and key in ('subscription_cancelled_retention_days', 'subscription_inactive_retention_days')");
    }
};
