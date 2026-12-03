<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-IAA §9: ai_requests «queued → completed / failed / rejected_sensitive». La solicitud con datos de salud se rechaza
 * (RN-IAA-03) y queda registrada como rejected_sensitive, sin guardar el texto.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('alter table ai_requests drop constraint if exists ai_requests_status_check');
        DB::statement("alter table ai_requests add constraint ai_requests_status_check check (status in ('queued', 'running', 'completed', 'failed', 'blocked', 'rejected_sensitive'))");
    }

    public function down(): void
    {
        DB::statement("update ai_requests set status = 'blocked' where status = 'rejected_sensitive'");
        DB::statement('alter table ai_requests drop constraint if exists ai_requests_status_check');
        DB::statement("alter table ai_requests add constraint ai_requests_status_check check (status in ('queued', 'running', 'completed', 'failed', 'blocked'))");
    }
};
