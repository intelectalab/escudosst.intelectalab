<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-TRB §9: la carga masiva de trabajadores puede terminar «completada con errores». M-API ip_allowlist: las IP permitidas del
 * cliente se guardan como texto (IP o rango CIDR) para editarlas desde el formulario; se validan al guardar y al llamar.
 */
return new class extends Migration
{
    private function check(array $values): void
    {
        DB::statement('alter table bulk_imports drop constraint if exists bulk_imports_status_check');
        DB::statement("alter table bulk_imports add constraint bulk_imports_status_check check (status in ('".implode("', '", $values)."'))");
    }

    public function up(): void
    {
        $this->check(['uploaded', 'validating', 'validated', 'validated_with_errors', 'importing', 'completed', 'completed_with_errors', 'failed']);
        DB::statement('alter table api_clients alter column allowed_ips type text[] using allowed_ips::text[]');
    }

    public function down(): void
    {
        DB::statement('alter table api_clients alter column allowed_ips type inet[] using allowed_ips::inet[]');
        DB::statement("update bulk_imports set status = 'completed' where status = 'completed_with_errors'");
        $this->check(['uploaded', 'validating', 'validated', 'validated_with_errors', 'importing', 'completed', 'failed']);
    }
};
