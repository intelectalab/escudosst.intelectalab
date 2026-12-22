<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decisión 22/12 (DOC): el cargo de un documento registrado por otra persona (no por el propio trabajador desde su app) solo se
 * acepta con la hoja firmada escaneada como adjunto. Aquí se agrega la columna del archivo; lo exige DocsFieldRules::ack.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table document_acknowledgements add column if not exists evidence_file_id uuid');
        DB::statement('alter table document_acknowledgements drop constraint if exists fk_document_acknowledgements_evidence_file_id');
        DB::statement('alter table document_acknowledgements add constraint fk_document_acknowledgements_evidence_file_id foreign key (company_id, evidence_file_id) references files (company_id, id)');
        DB::statement('create index if not exists idx_document_acknowledgements_fk_evidence_file_id on document_acknowledgements (company_id, evidence_file_id)');
        DB::statement("comment on column document_acknowledgements.evidence_file_id is 'hoja del cargo firmada por el trabajador, escaneada (obligatoria si el cargo lo registra otra persona)'");
    }

    public function down(): void
    {
        DB::statement('alter table document_acknowledgements drop column if exists evidence_file_id');
    }
};
