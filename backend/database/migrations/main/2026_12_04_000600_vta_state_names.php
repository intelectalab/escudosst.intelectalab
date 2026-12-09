<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de estado como en la ficha M-VTA §9:
 *  - orders «draft → pending_payment → paid → fulfilled; pending_payment → expired / cancelled / failed; failed → pending_payment;
 *    paid / fulfilled → partially_refunded → refunded»: pending pasa a pending_payment y voided (anulado a mano antes del pago)
 *    a cancelled; los pagados con todo entregado (matrícula o cupos de cada línea) pasan a fulfilled.
 *  - payment_transactions «created → pending → succeeded / failed; succeeded → refunded / partially_refunded»: cancelled
 *    (la pasarela canceló el cargo) pasa a failed. La tabla es inalterable: el disparador se apaga solo para migrar.
 *  - course_offers «draft → published ↔ paused → closed»: archived pasa a closed.
 *  - course_licenses «active → exhausted / expired; active → refunded»: voided (reembolso total) pasa a refunded.
 *  - license_assignments «assigned → started → completed; assigned → released»: consumed pasa a started y revoked a released
 *    (también el índice único parcial y la regla de motivo de liberación).
 *  - sales_documents «pending → sent → accepted / rejected → voided»: un solo estado. status (draft / issued / voided) y
 *    sunat_status (pending / sent / accepted / observed / rejected / voided / not_sent) se unen en status; observed
 *    (aceptado con observaciones) queda como accepted con la observación en sunat_description y not_sent como pending.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private function swap(string $table, string $constraint, array $values, array $renames, ?callable $extra = null, array $drop = []): void
    {
        DB::transaction(function () use ($table, $constraint, $values, $renames, $extra, $drop) {
            foreach (array_unique([...$drop, $constraint, "{$table}_status_check"]) as $c) {
                DB::statement("alter table {$table} drop constraint if exists {$c}");
            }
            DB::statement("alter table {$table} no force row level security");
            foreach ($renames as $from => $to) {
                DB::statement("update {$table} set status = ? where status = ?", [$to, $from]);
            }
            if ($extra) {
                $extra();
            }
            DB::statement("alter table {$table} force row level security");
            DB::statement("alter table {$table} add constraint {$constraint} check (status in ('".implode("', '", $values)."'))");
        });
    }

    public function up(): void
    {
        $this->swap('orders', 'ck_orders_status', ['draft', 'pending_payment', 'paid', 'fulfilled', 'expired', 'cancelled', 'failed', 'partially_refunded', 'refunded'],
            ['pending' => 'pending_payment', 'voided' => 'cancelled'], function () {
                // Las líneas y las matrículas también tienen FORCE RLS: se leen sin él solo dentro de esta transacción.
                DB::statement('alter table order_items no force row level security');
                DB::statement('alter table course_enrollments no force row level security');
                DB::statement("update orders o set status = 'fulfilled' where o.status = 'paid' and exists (select 1 from order_items i where i.order_id = o.id and i.deleted_at is null)
                                 and not exists (select 1 from order_items i where i.order_id = o.id and i.deleted_at is null
                                                   and ((i.item_type = 'license' and i.course_license_id is null)
                                                     or (i.item_type <> 'license' and not exists (select 1 from course_enrollments e where e.order_item_id = i.id and e.deleted_at is null))))");
                DB::statement('alter table order_items force row level security');
                DB::statement('alter table course_enrollments force row level security');
                DB::statement("alter table orders alter column status set default 'pending_payment'");
                DB::statement("alter table orders add constraint ck_orders_8 check (status not in ('paid', 'fulfilled') or paid_at is not null)");
                DB::statement("alter table orders add constraint ck_orders_9 check (status <> 'cancelled' or void_reason is not null)");
            }, ['ck_orders_8', 'ck_orders_9']);

        $this->swap('payment_transactions', 'payment_transactions_status_check', ['created', 'pending', 'succeeded', 'failed', 'refunded', 'partially_refunded'], [],
            function () {
                DB::statement('alter table payment_transactions disable trigger trg_payment_transactions_immutable');
                DB::statement("update payment_transactions set status = 'failed' where status = 'cancelled'");
                DB::statement('alter table payment_transactions enable trigger trg_payment_transactions_immutable');
            });

        $this->swap('course_offers', 'course_offers_status_check', ['draft', 'published', 'paused', 'closed'], ['archived' => 'closed']);
        $this->swap('course_licenses', 'course_licenses_status_check', ['active', 'exhausted', 'expired', 'refunded'], ['voided' => 'refunded']);

        $this->swap('license_assignments', 'license_assignments_status_check', ['assigned', 'started', 'completed', 'released'], ['consumed' => 'started', 'revoked' => 'released'],
            function () {
                DB::statement("alter table license_assignments add constraint ck_license_assignments_1 check (status <> 'released' or (revoked_at is not null and revoke_reason is not null))");
                DB::statement('drop index if exists uq_license_assignments_1');
                DB::statement("create unique index uq_license_assignments_1 on license_assignments (company_id, course_license_id, external_learner_id) where (status <> 'released') and deleted_at is null");
            }, ['ck_license_assignments_1']);

        $this->swap('sales_documents', 'sales_documents_status_check', ['pending', 'sent', 'accepted', 'rejected', 'voided'], [], function () {
            // En una base nueva (schema_main.sql) sunat_status ya no existe: solo se unen los estados si sigue ahí.
            if (DB::selectOne("select 1 as ok from information_schema.columns where table_schema = 'public' and table_name = 'sales_documents' and column_name = 'sunat_status'")) {
                DB::statement("update sales_documents set status = case
                                   when status = 'voided' or sunat_status = 'voided' then 'voided'
                                   when sunat_status in ('accepted', 'observed') or status = 'issued' then 'accepted'
                                   when sunat_status = 'rejected' then 'rejected'
                                   when sunat_status = 'sent' then 'sent'
                                   else 'pending' end");
            }
            DB::statement("alter table sales_documents alter column status set default 'pending'");
            DB::statement('alter table sales_documents drop column if exists sunat_status');
            DB::statement("comment on column sales_documents.status is '[VTA] Estado del comprobante (M-VTA §9): pending → sent → accepted / rejected → voided; según la respuesta del proveedor o lo que registra la empresa con el proveedor manual'");
        });
    }

    public function down(): void
    {
        $this->swap('orders', 'ck_orders_status', ['pending', 'paid', 'failed', 'voided', 'expired', 'partially_refunded', 'refunded'],
            ['pending_payment' => 'pending', 'draft' => 'pending', 'cancelled' => 'voided', 'fulfilled' => 'paid'], function () {
                DB::statement("alter table orders alter column status set default 'pending'");
                DB::statement("alter table orders add constraint ck_orders_8 check (status <> 'paid' or paid_at is not null)");
                DB::statement("alter table orders add constraint ck_orders_9 check (status <> 'voided' or void_reason is not null)");
            }, ['ck_orders_8', 'ck_orders_9']);

        $this->swap('payment_transactions', 'payment_transactions_status_check', ['pending', 'succeeded', 'failed', 'refunded', 'cancelled'], [], function () {
            DB::statement('alter table payment_transactions disable trigger trg_payment_transactions_immutable');
            DB::statement("update payment_transactions set status = case status when 'created' then 'pending' when 'partially_refunded' then 'refunded' else status end
                            where status in ('created', 'partially_refunded')");
            DB::statement('alter table payment_transactions enable trigger trg_payment_transactions_immutable');
        });

        $this->swap('course_offers', 'course_offers_status_check', ['draft', 'published', 'paused', 'archived'], ['closed' => 'archived']);
        $this->swap('course_licenses', 'course_licenses_status_check', ['active', 'exhausted', 'expired', 'voided'], ['refunded' => 'voided']);

        $this->swap('license_assignments', 'license_assignments_status_check', ['assigned', 'consumed', 'revoked'], ['started' => 'consumed', 'completed' => 'consumed', 'released' => 'revoked'],
            function () {
                DB::statement("alter table license_assignments add constraint ck_license_assignments_1 check (status <> 'revoked' or (revoked_at is not null and revoke_reason is not null))");
                DB::statement('drop index if exists uq_license_assignments_1');
                DB::statement("create unique index uq_license_assignments_1 on license_assignments (company_id, course_license_id, external_learner_id) where (status <> 'revoked') and deleted_at is null");
            }, ['ck_license_assignments_1']);

        $this->swap('sales_documents', 'sales_documents_status_check', ['draft', 'issued', 'voided'], [], function () {
            DB::statement("alter table sales_documents add column if not exists sunat_status text not null default 'pending'");
            DB::statement("update sales_documents set sunat_status = status, status = case status when 'accepted' then 'issued' when 'voided' then 'voided' else 'draft' end");
            DB::statement("alter table sales_documents add constraint sales_documents_sunat_status_check check (sunat_status in ('pending', 'sent', 'accepted', 'observed', 'rejected', 'voided', 'not_sent'))");
            DB::statement("alter table sales_documents alter column status set default 'draft'");
        });
    }
};
