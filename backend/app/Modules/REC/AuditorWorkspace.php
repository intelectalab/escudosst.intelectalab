<?php

namespace App\Modules\REC;

use App\Core\Auth\Permissions;
use App\Core\Auth\Scope;
use App\Core\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/** Lo que el inicio del auditor externo muestra: su acceso, su avance por tipo de registro, lo que pidió y sus notas. */
final class AuditorWorkspace
{
    /** Tablas cuyo avance se cuenta: las de su periodo que se abren una por una. */
    private const TABLES = [['CAP', 'trainings', 'Capacitaciones'], ['INS', 'inspections', 'Inspecciones'], ['ACC', 'sst_events', 'Accidentes e incidentes'],
        ['INV', 'investigations', 'Investigaciones'], ['AUI', 'audits', 'Auditorías'], ['DOC', 'documents', 'Documentos']];

    public static function home(string $user): array
    {
        $ctx = app(CompanyContext::class);
        $m = DB::selectOne("select (expires_at at time zone 'America/Lima')::date as until, audit_period_from as pf, audit_period_to as pt from memberships where id = ?", [$ctx->membershipId]);

        return [
            'access' => ['until' => $m?->until, 'from' => $m?->pf, 'to' => $m?->pt],
            'progress' => self::progress($user),
            'requests' => self::requests($user),
            'contact' => DB::selectOne("select u.full_name from memberships ms join roles r on r.id = ms.role_id join users u on u.id = ms.user_id
                                          where ms.company_id = ? and ms.status = 'active' and ms.deleted_at is null and coalesce(r.base_role_code, r.code) = 'sst_manager' order by ms.created_at limit 1", [$ctx->companyId])?->full_name,
            'notes' => (int) DB::selectOne('select count(*) as n from auditor_notes where user_id = ? and deleted_at is null', [$user])->n,
        ];
    }

    /** Primero lo que dejó a medias, luego lo que no empezó y al final lo terminado; lo que no tiene registros no aparece. */
    private static function progress(string $user): array
    {
        $on = array_column(DB::select("select module_code from feature_flags where mode in ('enabled', 'read_only') and deleted_at is null"), 'module_code');
        $perms = Permissions::effective();
        $out = [];
        foreach (self::TABLES as [$module, $table, $name]) {
            if (! in_array($module, $on, true) || ! in_array(strtolower($module).".{$table}.read", $perms, true) || ! Scope::moduleAllowed($module)) {
                continue;
            }
            $r = DB::selectOne("select count(*) as total, count(v.record_id) as seen from \"{$table}\" r left join audit_record_views v on v.record_id = r.id and v.table_name = '{$table}' and v.user_id = ?
                                 where r.deleted_at is null".Scope::andTable($table, 'r'), [$user]);
            if ((int) $r->total > 0) {
                $out[] = ['module' => $module, 'table' => $table, 'name' => $name, 'seen' => (int) $r->seen, 'total' => (int) $r->total];
            }
        }
        $rank = fn ($x) => $x['seen'] >= $x['total'] ? 2 : ($x['seen'] > 0 ? 0 : 1);
        usort($out, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function requests(?string $user = null): array
    {
        return array_map(fn ($r) => ['id' => $r->id, 'text' => $r->body, 'on' => $r->on, 'by' => $r->by_name, 'status' => $r->status, 'reply' => $r->reply, 'file' => $r->file_name, 'answered_by' => $r->answered_name],
            DB::select("select q.id, q.body, q.status, q.reply, (q.created_at at time zone 'America/Lima')::date as on, u.full_name as by_name, a.full_name as answered_name, f.original_name as file_name
                          from audit_document_requests q join users u on u.id = q.requested_by left join users a on a.id = q.answered_by left join files f on f.id = q.file_id
                         where q.deleted_at is null and (?::uuid is null or q.requested_by = ?::uuid) order by (q.status = 'pending') desc, q.created_at desc limit 50", [$user, $user]));
    }

    /** Abrir un registro cuenta como revisado. Nunca impide verlo. */
    public static function viewed(string $table, string $id): void
    {
        $ctx = app(CompanyContext::class);
        if ($ctx->roleCode !== 'external_auditor' || ! in_array($table, array_column(self::TABLES, 1), true)) {
            return;
        }
        DB::insert('insert into audit_record_views (company_id, user_id, table_name, record_id) values (?, ?, ?, ?) on conflict do nothing', [$ctx->companyId, (string) auth()->id(), $table, $id]);
    }
}
