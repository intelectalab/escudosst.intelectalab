<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decisión 22/12 (ATS): el trabajador de un contratista también firma el ATS con la firma asistida (documento y trazo; quien
 * asiste queda como testigo). No es un trabajador de la empresa (workers) ni un usuario, así que la firma y su solicitud lo
 * guardan en su propia columna, que referencia contractor_workers.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['signature_requests', 'signatures'] as $t) {
            DB::statement("alter table {$t} add column if not exists signer_contractor_worker_id uuid");
            DB::statement("alter table {$t} drop constraint if exists fk_{$t}_signer_contractor_worker_id");
            DB::statement("alter table {$t} add constraint fk_{$t}_signer_contractor_worker_id foreign key (company_id, signer_contractor_worker_id) references contractor_workers (company_id, id)");
            DB::statement("create index if not exists idx_{$t}_fk_signer_contractor_worker_id on {$t} (company_id, signer_contractor_worker_id)");
            DB::statement("alter table {$t} drop constraint if exists ck_{$t}_1");
            DB::statement("alter table {$t} add constraint ck_{$t}_1 check (signer_user_id is not null or signer_worker_id is not null or signer_contractor_worker_id is not null)");
            DB::statement("comment on column {$t}.signer_contractor_worker_id is 'firmante que es trabajador de un contratista (firma asistida)'");
        }
    }

    public function down(): void
    {
        foreach (['signature_requests', 'signatures'] as $t) {
            DB::statement("alter table {$t} drop constraint if exists ck_{$t}_1");
            DB::statement("alter table {$t} drop column if exists signer_contractor_worker_id");
            DB::statement("alter table {$t} add constraint ck_{$t}_1 check (signer_user_id is not null or signer_worker_id is not null)");
        }
    }
};
