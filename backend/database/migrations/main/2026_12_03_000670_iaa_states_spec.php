<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-IAA §9, estados como dice la ficha:
 *  - ai_requests: queued → completed / failed / rejected_sensitive. «blocked» pasa a rejected_sensitive.
 *    Se conserva «running»: la cola (AiRequestJob) marca la solicitud en ejecución antes de llamar al proveedor.
 *  - ai_suggestions: pending → accepted / edited_accepted / discarded. partially_accepted pasa a edited_accepted,
 *    rejected pasa a discarded. «expired» se retira: ningún proceso lo asigna; si hubiera filas vencidas
 *    pasan a discarded con la fecha de vencimiento y el usuario que pidió la sugerencia como revisor.
 * Las tablas tienen FORCE RLS: el dueño solo puede migrar los datos quitándolo un momento dentro de la transacción.
 * Se corre con el rol dueño: php artisan migrate --database=pgsql_owner
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::transaction(function () {
            DB::statement('alter table ai_requests drop constraint if exists ai_requests_status_check');
            DB::statement('alter table ai_requests no force row level security');
            DB::statement("update ai_requests set status = 'rejected_sensitive' where status = 'blocked'");
            DB::statement('alter table ai_requests force row level security');
            DB::statement("alter table ai_requests add constraint ai_requests_status_check check (status in ('queued', 'running', 'completed', 'failed', 'rejected_sensitive'))");

            DB::statement('alter table ai_suggestions drop constraint if exists ai_suggestions_status_check');
            DB::statement('alter table ai_suggestions drop constraint if exists ck_ai_suggestions_1');
            DB::statement('alter table ai_suggestions no force row level security');
            DB::statement('alter table ai_requests no force row level security');
            DB::statement("update ai_suggestions set status = 'edited_accepted' where status = 'partially_accepted'");
            DB::statement("update ai_suggestions set status = 'discarded' where status = 'rejected'");
            DB::statement("update ai_suggestions s set status = 'discarded',
                    reviewed_at = coalesce(s.reviewed_at, s.expires_at, now()),
                    reviewed_by = coalesce(s.reviewed_by, (select r.user_id from ai_requests r where r.id = s.ai_request_id))
                where s.status = 'expired'");
            DB::statement('alter table ai_requests force row level security');
            DB::statement('alter table ai_suggestions force row level security');
            DB::statement("alter table ai_suggestions add constraint ai_suggestions_status_check check (status in ('pending', 'accepted', 'edited_accepted', 'discarded'))");
            DB::statement("alter table ai_suggestions add constraint ck_ai_suggestions_1 check (status = 'pending' or (reviewed_by is not null and reviewed_at is not null))");
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            DB::statement('alter table ai_requests drop constraint if exists ai_requests_status_check');
            DB::statement("alter table ai_requests add constraint ai_requests_status_check check (status in ('queued', 'running', 'completed', 'failed', 'blocked', 'rejected_sensitive'))");

            DB::statement('alter table ai_suggestions drop constraint if exists ai_suggestions_status_check');
            DB::statement('alter table ai_suggestions drop constraint if exists ck_ai_suggestions_1');
            DB::statement('alter table ai_suggestions no force row level security');
            DB::statement("update ai_suggestions set status = 'partially_accepted' where status = 'edited_accepted'");
            DB::statement("update ai_suggestions set status = 'rejected' where status = 'discarded'");
            DB::statement('alter table ai_suggestions force row level security');
            DB::statement("alter table ai_suggestions add constraint ai_suggestions_status_check check (status in ('pending', 'accepted', 'partially_accepted', 'rejected', 'expired'))");
            DB::statement("alter table ai_suggestions add constraint ck_ai_suggestions_1 check (status in ('pending','expired') or (reviewed_by is not null and reviewed_at is not null))");
        });
    }
};
