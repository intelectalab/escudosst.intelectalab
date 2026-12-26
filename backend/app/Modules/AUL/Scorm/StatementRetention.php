<?php

namespace App\Modules\AUL\Scorm;

use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * RN-AUL-53: borra las declaraciones xAPI al pasar los meses fijados desde que se cerró la matrícula (P-118; sin valor no se borra nada) y las
 * del trabajador cuya solicitud de cancelación de datos se atendió. La constancia y la nota de la capacitación no dependen de ellas.
 * Son inalterables: solo esta tarea, con el rol dueño de las tablas y la empresa fijada, puede quitarlas.
 */
final class StatementRetention
{
    public function __construct(private AccountsService $accounts) {}

    /** @return array{companies: int, statements: int} */
    public function run(): array
    {
        $out = ['companies' => 0, 'statements' => 0];
        foreach (DB::connection('platform')->select('select id from companies where deleted_at is null') as $c) {
            try {
                $n = $this->forCompany($c->id);
                $out['companies'] += $n > 0 ? 1 : 0;
                $out['statements'] += $n;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    public function forCompany(string $company): int
    {
        [$months, $ids] = $this->accounts->withCompany($company, function (ConnectionInterface $db) use ($company) {
            $v = $db->selectOne("select value from legal_parameters where key = 'aul.xapi_statement_retention_months' and (company_id = ? or company_id is null) and valid_from <= current_date
                    and (valid_to is null or valid_to >= current_date) and deleted_at is null order by company_id nulls last, valid_from desc limit 1", [$company])?->value;
            $months = is_numeric($v) && (int) $v >= 1 ? (int) $v : null;

            return [$months, array_column($db->select(
                "select distinct s.id from xapi_statements s join course_enrollments e on e.id = s.enrollment_id
                  where s.company_id = ? and ((?::int is not null and coalesce(e.completed_at, case when e.status in ('cancelled', 'expired', 'failed') then e.updated_at end, e.access_until) < now() - make_interval(months => ?::int))
                     or exists (select 1 from arco_requests a where a.worker_id = e.worker_id and a.request_type = 'cancellation' and a.status = 'resolved' and a.deleted_at is null and s.created_at <= a.resolved_at))
                  limit 20000", [$company, $months, $months]), 'id')];
        });
        if (! $ids) {
            return 0;
        }
        $owner = DB::connection('pgsql_owner');
        $n = $owner->transaction(function () use ($owner, $company, $ids) {
            $owner->select("select set_config('app.company_id', ?, true), set_config('app.retention_purge', 'xapi_statements', true)", [$company]);

            return $owner->delete('delete from xapi_statements where company_id = ?::uuid and id = any(?::uuid[])', [$company, '{'.implode(',', $ids).'}']);
        });
        $this->accounts->withCompany($company, fn (ConnectionInterface $db) => $db->insert(
            "insert into audit_logs (company_id, actor_type, action, module_code, entity_type, changes) values (?, 'system', 'aul.xapi_retention', 'AUL', 'xapi_statements', ?::jsonb)", [$company, json_encode(['statements' => $n, 'months' => $months])]));

        return $n;
    }
}
