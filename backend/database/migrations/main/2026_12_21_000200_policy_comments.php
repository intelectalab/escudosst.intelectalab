<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M-POL (Punto 2): comentarios y observaciones del Comité SST sobre la Política SST en revisión,
 * más el permiso pol.sst_policies.comment asignado al Comité SST, Jefe SST, Gerencia, Consultor y Admin de cuenta.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists policy_comments (
                id uuid not null default uuidv7() primary key,
                company_id uuid not null references companies (id),
                sst_policy_id uuid not null,
                author_user_id uuid not null references users (id),
                author_role_code text,
                body text not null,
                created_at timestamptz not null default now(),
                deleted_at timestamptz,
                constraint fk_policy_comments_policy foreign key (company_id, sst_policy_id) references sst_policies (company_id, id)
            )
        SQL);
        DB::statement('create index if not exists idx_policy_comments_policy on policy_comments (company_id, sst_policy_id, created_at) where deleted_at is null');
        DB::statement("comment on table policy_comments is '[POL] Comentarios y observaciones del Comité SST sobre una versión de la política SST'");
        DB::statement('alter table policy_comments enable row level security');
        DB::statement('alter table policy_comments force row level security');
        DB::statement('drop policy if exists rls_policy_comments_company on policy_comments');
        DB::statement("create policy rls_policy_comments_company on policy_comments to escudo_app using (company_id = nullif(current_setting('app.company_id', true), '')::uuid) with check (company_id = nullif(current_setting('app.company_id', true), '')::uuid)");
        DB::statement('grant select, insert, update on policy_comments to escudo_app');

        DB::statement('alter table permissions drop constraint if exists permissions_action_check');
        DB::statement(<<<'SQL'
            alter table permissions add constraint permissions_action_check check (
                action in ('read', 'create', 'update', 'delete', 'approve', 'sign', 'export', 'close', 'vote', 'verify',
                           'generate', 'share', 'sync', 'read_sensitive', 'publish', 'revoke', 'import', 'respond',
                           'track', 'assign', 'send', 'confirm', 'manage', 'suspend', 'comment')
            )
        SQL);

        DB::statement(<<<'SQL'
            insert into permissions (code, module_code, resource, action, is_sensitive, is_special, description)
            values ('pol.sst_policies.comment', 'POL', 'sst_policies', 'comment', false, true, 'Comentar · sst_policies (Política y objetivos SST)')
            on conflict (code) do update set description = excluded.description, is_special = true
        SQL);

        DB::connection('platform')->statement(<<<'SQL'
            insert into role_permissions (account_id, role_id, permission_id)
            select null, r.id, p.id
              from roles r
              join permissions p on p.code = 'pol.sst_policies.comment'
             where r.account_id is null
               and r.code in ('committee_member', 'sst_manager', 'account_admin', 'management', 'consultant')
            on conflict do nothing
        SQL);
    }

    public function down(): void
    {
        DB::connection('platform')->statement("delete from role_permissions where permission_id in (select id from permissions where code = 'pol.sst_policies.comment')");
        DB::statement("delete from permissions where code = 'pol.sst_policies.comment'");
        DB::statement('drop table if exists policy_comments');
    }
};
