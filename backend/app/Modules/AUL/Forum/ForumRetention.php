<?php

namespace App\Modules\AUL\Forum;

use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * P-126: al pasar los meses fijados desde que un foro se archivó, quita el texto y los adjuntos de sus mensajes y el título de sus
 * temas. Quedan las fechas y las cantidades. Rige el valor de la empresa y, si no tiene, el general; sin ninguno no se quita nada.
 */
final class ForumRetention
{
    public const MARK = '[texto retirado al vencer el plazo de conservación]';

    public function __construct(private AccountsService $accounts) {}

    /** @return array{companies: int, posts: int} */
    public function run(): array
    {
        $out = ['companies' => 0, 'posts' => 0];
        foreach (DB::connection('platform')->select("select id from companies where deleted_at is null and status = 'active'") as $c) {
            try {
                $n = $this->accounts->withCompany($c->id, fn (ConnectionInterface $db) => self::forCompany($db, $c->id));
                $out['companies'] += $n > 0 ? 1 : 0;
                $out['posts'] += $n;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    public static function months(ConnectionInterface $db, string $company): ?int
    {
        // La fila propia manda; sin ella, la general. «por_definir» no es un número: no se quita nada.
        $v = $db->selectOne("select value from legal_parameters where key = 'aul.forum_retention_months' and (company_id = ? or company_id is null) and valid_from <= current_date
                and (valid_to is null or valid_to >= current_date) and deleted_at is null order by company_id nulls last, valid_from desc limit 1", [$company])?->value;

        return is_numeric($v) && (int) $v >= 1 ? (int) $v : null;
    }

    public static function forCompany(ConnectionInterface $db, string $company): int
    {
        $months = self::months($db, $company);
        if ($months === null) {
            return 0;
        }
        $forums = array_column($db->select("select id from course_forums where company_id = ? and status = 'archived' and coalesce(archived_at, updated_at) < now() - make_interval(months => ?)
                and exists (select 1 from forum_posts p where p.forum_id = course_forums.id and p.anonymized_at is null)", [$company, $months]), 'id');
        if (! $forums) {
            return 0;
        }
        $ids = '{'.implode(',', $forums).'}';

        return $db->transaction(function () use ($db, $company, $ids, $forums, $months) {
            $db->update("update files set status = 'deleted', deleted_at = now() where company_id = ? and deleted_at is null and id in (select attachment_file_id from forum_posts where company_id = ? and forum_id = any(?::uuid[]) and attachment_file_id is not null)", [$company, $company, $ids]);
            $db->update("update notifications set body = ? where company_id = ? and event_code like 'aul.forum%' and subject_id in (select id from forum_threads where company_id = ? and forum_id = any(?::uuid[]))", [self::MARK, $company, $company, $ids]);
            $db->update("update forum_threads set title = 'Tema ' || thread_number where company_id = ? and forum_id = any(?::uuid[])", [$company, $ids]);
            $n = $db->update('update forum_posts set body = ?, original_body = case when original_body is null then null else ? end, attachment_file_id = null, anonymized_at = now()
                               where company_id = ? and forum_id = any(?::uuid[]) and anonymized_at is null', [self::MARK, self::MARK, $company, $ids]);
            $db->insert("insert into audit_logs (company_id, actor_type, action, module_code, entity_type, changes) values (?, 'system', 'aul.forum_retention', 'AUL', 'course_forums', ?::jsonb)",
                [$company, json_encode(['forums' => count($forums), 'posts' => $n, 'months' => $months])]);

            return $n;
        });
    }
}
