<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Revisión de las evidencias del diagnóstico: el sistema comprueba el tipo y el peso del archivo, no si es el correcto. Una
 * persona marca cada archivo como conforme u observado; cambiar el archivo lo vuelve a dejar por revisar.
 */
return new class extends Migration
{
    // Las columnas tienen que estar confirmadas antes de actualizar por la conexión de la aplicación.
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter table baseline_items add column if not exists evidence_status text check (evidence_status in ('pending', 'accepted', 'observed'))");
        DB::statement('alter table baseline_items add column if not exists evidence_review_notes text');
        DB::statement('alter table baseline_items add column if not exists evidence_reviewed_by uuid');
        DB::statement('alter table baseline_items add column if not exists evidence_reviewed_at timestamptz');
        DB::statement('alter table baseline_items drop constraint if exists fk_baseline_items_evidence_reviewed_by');
        DB::statement('alter table baseline_items add constraint fk_baseline_items_evidence_reviewed_by foreign key (evidence_reviewed_by) references users (id)');
        DB::statement("comment on column baseline_items.evidence_status is 'revisión humana del archivo de evidencia: por revisar, conforme u observada'");
        // Las filas están aisladas por empresa (RLS): se recorre cada una.
        foreach (DB::connection('platform')->select('select id from companies') as $c) {
            DB::connection('pgsql')->transaction(function () use ($c) {
                DB::connection('pgsql')->select("select set_config('app.company_id', ?, true)", [$c->id]);
                DB::connection('pgsql')->update("update baseline_items i set evidence_status = 'pending' from baseline_assessments a
                                                  where a.id = i.assessment_id and i.evidence_file_id is not null and i.evidence_status is null and a.status not in ('approved', 'archived')");
            });
        }
    }

    public function down(): void
    {
        DB::statement('alter table baseline_items drop column if exists evidence_status, drop column if exists evidence_review_notes, drop column if exists evidence_reviewed_by, drop column if exists evidence_reviewed_at');
    }
};
