<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pendientes de código, grupo 4: la asistencia acreditada desde el aula guarda su origen, la matrícula y los minutos activos
 * (RN-AUL-18, RN-CAP-04) y el requisito de la matriz por cargo tiene estados borrador → vigente → retirado (M-CAP §9).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter table training_attendances add column if not exists source text not null default 'session',
                       add column if not exists course_enrollment_id uuid references course_enrollments(id),
                       add column if not exists active_minutes integer");
        DB::statement('alter table training_attendances drop constraint if exists training_attendances_source_check');
        DB::statement("alter table training_attendances add constraint training_attendances_source_check check (source in ('session', 'aula', 'import'))");
        DB::statement("alter table position_training_requirements add column if not exists status text not null default 'active'");
        DB::statement('alter table position_training_requirements drop constraint if exists position_training_requirements_status_check');
        DB::statement("alter table position_training_requirements add constraint position_training_requirements_status_check check (status in ('draft', 'active', 'retired'))");
        $this->eachCompany("update training_attendances t set source = 'aula', course_enrollment_id = e.id, active_minutes = round(coalesce(e.active_seconds_total, 0) / 60.0)
                              from course_enrollments e where t.idempotency_key = 'aul-enrollment:' || e.id::text and t.source = 'session'");
        $this->eachCompany("update position_training_requirements set status = 'retired' where not is_active and status = 'active'");
    }

    public function down(): void
    {
        DB::statement('alter table position_training_requirements drop column if exists status');
        DB::statement('alter table training_attendances drop column if exists source, drop column if exists course_enrollment_id, drop column if exists active_minutes');
    }

    private function eachCompany(string $sql): void
    {
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            DB::connection('pgsql')->transaction(function () use ($c, $sql) {
                DB::connection('pgsql')->select("select set_config('app.company_id', ?, true)", [$c->id]);
                DB::connection('pgsql')->update($sql);
            });
        }
    }
};
