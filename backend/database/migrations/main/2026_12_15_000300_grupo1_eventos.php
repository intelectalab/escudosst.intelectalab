<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 1 (eventos):
 * - M-ACC §9: estado «actions_in_progress» del evento (aprobada la investigación, siguen sus acciones).
 * - M-ACC §10: responsable de cada notificación obligatoria (recibe el aviso de «por vencer» y «vencida»).
 * - M-ACR SCR-ACR-02: historial de ampliaciones de plazo (antes solo quedaba el último motivo).
 * - M-ACT SCR-ACT-04 y §9: reporte asignado a un responsable (estado «assigned»).
 * - M-INS RN-INS-03: la inspección queda marcada como crítica cuando un ítem crítico no cumple.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    /** Sin transacción envolvente: la estructura la cambia el rol dueño y los datos la conexión de la aplicación (su política RLS), empresa por empresa. */
    public $withinTransaction = false;

    private function eachCompany(string $sql): void
    {
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            $app = DB::connection('pgsql');
            $app->transaction(function () use ($app, $c, $sql) {
                $app->select("select set_config('app.company_id', ?, true)", [$c->id]);
                $app->update($sql);
            });
        }
    }

    public function up(): void
    {
        DB::statement('alter table sst_events drop constraint if exists sst_events_status_check');
        DB::statement("alter table sst_events add constraint sst_events_status_check
                       check (status = any (array['reported', 'registered', 'notified', 'under_investigation', 'actions_in_progress', 'closed', 'discarded']))");
        $this->eachCompany("update sst_events e set status = 'actions_in_progress' where status = 'under_investigation'
                         and exists (select 1 from investigations i where i.event_id = e.id and i.status = 'approved' and i.deleted_at is null)");

        DB::statement('alter table event_notifications add column if not exists responsible_user_id uuid references users(id)');
        DB::statement('alter table corrective_actions add column if not exists extension_history text');

        DB::statement('alter table substandard_reports add column if not exists assigned_to_user_id uuid references users(id)');
        DB::statement('alter table substandard_reports drop constraint if exists substandard_reports_status_check');
        DB::statement("alter table substandard_reports add constraint substandard_reports_status_check
                       check (status = any (array['received', 'triaged', 'assigned', 'rejected', 'action_assigned', 'escalated', 'closed']))");

        DB::statement('alter table inspections add column if not exists is_critical boolean not null default false');
        $this->eachCompany('update inspections i set is_critical = true where exists (select 1 from inspection_answers x where x.inspection_id = i.id
                         and x.deleted_at is null and x.is_critical and x.is_compliant = false)');
    }

    public function down(): void
    {
        $this->eachCompany("update sst_events set status = 'under_investigation' where status = 'actions_in_progress'");
        DB::statement('alter table sst_events drop constraint if exists sst_events_status_check');
        DB::statement("alter table sst_events add constraint sst_events_status_check
                       check (status = any (array['reported', 'registered', 'notified', 'under_investigation', 'closed', 'discarded']))");
        $this->eachCompany("update substandard_reports set status = 'triaged' where status = 'assigned'");
        DB::statement('alter table substandard_reports drop constraint if exists substandard_reports_status_check');
        DB::statement("alter table substandard_reports add constraint substandard_reports_status_check
                       check (status = any (array['received', 'triaged', 'rejected', 'action_assigned', 'escalated', 'closed']))");
        DB::statement('alter table substandard_reports drop column if exists assigned_to_user_id');
        DB::statement('alter table event_notifications drop column if exists responsible_user_id');
        DB::statement('alter table corrective_actions drop column if exists extension_history');
        DB::statement('alter table inspections drop column if exists is_critical');
    }
};
