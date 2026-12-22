<?php

namespace App\Core\Support;

use App\Core\Contracts\FileStorage;
use App\Modules\SUS\Services\AccountsService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Conservación y borrado de los archivos de los registros obligatorios (docs/04 §6, docs/10 §9, RN-DOC-08).
 *
 * 1. Calcula files.retention_until de cada archivo de una versión de documento que llegó a publicarse: desde que la
 *    versión dejó de valer (obsoleta o fin de vigencia; la vigente, desde hoy) más los años del plazo de su categoría
 *    (document_categories.retention_param_key; sin clave, records_retention_other_years). Es la misma cuenta que impide
 *    borrar un documento publicado. La fecha solo se alarga, nunca se acorta. Con esa fecha, la anonimización de una
 *    empresa cancelada conserva los registros obligatorios (CompanyAnonymizer).
 * 2. Borra el archivo (el objeto en el almacenamiento) y marca files.status = 'deleted' cuando la fecha pasó, solo si el
 *    plazo que la fijó está confirmado (legal_parameters.to_confirm = false): con un plazo «a confirmar» se conserva y se
 *    cuenta como pendiente. Nunca toca archivos médicos (viven en la base médica).
 * Cada empresa queda con una línea en su bitácora (conteos, nunca el contenido ni los nombres).
 */
final class FileRetention
{
    private const DEFAULT_KEY = 'records_retention_other_years';

    public function __construct(private AccountsService $accounts) {}

    /** @return array{companies:int, dated:int, deleted:int, waiting_confirmation:int, errors:int} */
    public function run(bool $dryRun = false, ?string $onlyCompany = null): array
    {
        $total = ['companies' => 0, 'dated' => 0, 'deleted' => 0, 'waiting_confirmation' => 0, 'errors' => 0];
        $companies = DB::connection('platform')->select('select id from companies where ?::uuid is null or id = ?::uuid order by id', [$onlyCompany, $onlyCompany]);
        foreach ($companies as $c) {
            $r = $this->accounts->withCompany($c->id, fn (ConnectionInterface $db) => $this->company($db, $c->id, $dryRun));
            $total['companies']++;
            foreach (['dated', 'deleted', 'waiting_confirmation', 'errors'] as $k) {
                $total[$k] += $r[$k];
            }
        }

        return $total;
    }

    /** @return array{dated:int, deleted:int, waiting_confirmation:int, errors:int} */
    private function company(ConnectionInterface $db, string $companyId, bool $dryRun): array
    {
        $out = ['dated' => 0, 'deleted' => 0, 'waiting_confirmation' => 0, 'errors' => 0];

        // Plazos que usan las categorías de esta empresa, con su valor vigente (el propio de la empresa o el global).
        $keys = array_unique(array_merge([self::DEFAULT_KEY], array_column($db->select(
            'select distinct retention_param_key as k from document_categories where retention_param_key is not null and deleted_at is null'), 'k')));
        $params = [];
        foreach ($keys as $key) {
            $p = $db->selectOne(
                'select value, to_confirm from legal_parameters where key = ? and (company_id is null or company_id = ?) and valid_from <= current_date
                    and (valid_to is null or valid_to >= current_date) and deleted_at is null order by company_id nulls last, valid_from desc limit 1',
                [$key, $companyId]);
            // Sin valor numérico no se calcula nada para ese plazo (no se inventa un número).
            if ($p && is_numeric($p->value) && (int) $p->value > 0) {
                $params[$key] = ['years' => (int) $p->value, 'confirmed' => ! $p->to_confirm];
            }
        }
        if (! $params) {
            return $out;
        }
        $years = json_encode(array_map(fn ($k, $p) => ['key' => $k, 'years' => $p['years']], array_keys($params), $params));

        // Archivo → plazos que le corresponden y fecha hasta la que se conserva (la mayor si el archivo está en varias versiones).
        // Se borra solo si TODOS sus plazos están confirmados (no solo el de mayor nombre).
        $source = "select v.file_id, string_agg(distinct p.key, ',') as keys,
                          max((coalesce(v.obsoleted_at::date, v.effective_until, current_date) + make_interval(years => p.years))::date) as until
                     from document_versions v
                     join documents d on d.id = v.document_id
                     left join document_categories c on c.id = d.category_id
                     join json_to_recordset(?::json) as p(key text, years int) on p.key = coalesce(c.retention_param_key, '".self::DEFAULT_KEY."')
                    where v.file_id is not null and v.deleted_at is null and v.status not in ('draft', 'in_review', 'rejected')
                    group by v.file_id";

        if (! $dryRun) {
            $out['dated'] = $db->update(
                "update files f set retention_until = s.until from ({$source}) s
                  where f.id = s.file_id and f.status <> 'deleted' and not f.is_medical and (f.retention_until is null or f.retention_until < s.until)",
                [$years]);
        }

        $due = $db->select(
            "select f.id, f.bucket, f.object_key, s.keys from files f join ({$source}) s on s.file_id = f.id
              where f.retention_until < current_date and f.status <> 'deleted' and not f.is_medical",
            [$years]);
        $ok = [];
        foreach ($due as $f) {
            if (array_filter(explode(',', (string) $f->keys), fn ($k) => ! ($params[$k]['confirmed'] ?? false)) !== []) {
                $out['waiting_confirmation']++;

                continue;
            }
            if ($dryRun) {
                $out['deleted']++;

                continue;
            }
            try {
                app(FileStorage::class)->delete($f->bucket, $f->object_key);
                $ok[] = $f->id;
            } catch (\Throwable $e) {
                $out['errors']++;
                Log::warning('No se pudo borrar un archivo vencido', ['file' => $f->id, 'error' => $e->getMessage()]);
            }
        }
        if ($ok) {
            $out['deleted'] = $db->update("update files set status = 'deleted', original_name = null, updated_at = now() where id = any(?::uuid[])",
                ['{'.implode(',', $ok).'}']);
        }

        if (! $dryRun && ($out['dated'] || $out['deleted'] || $out['errors'])) {
            $db->insert(
                "insert into audit_logs (company_id, actor_type, action, module_code, entity_type, changes)
                 values (?, 'system', 'files_retention', 'DOC', 'files', ?::jsonb)",
                [$companyId, json_encode($out, JSON_UNESCAPED_UNICODE)]);
        }

        return $out;
    }
}
